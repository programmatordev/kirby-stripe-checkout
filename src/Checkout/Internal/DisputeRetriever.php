<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use ProgrammatorDev\StripeCheckout\Stripe\Dispute\DisputeGatewayInterface;
use Stripe\Charge;
use Stripe\Dispute;
use Stripe\Event;
use Stripe\PaymentIntent;

/** @internal Establishes parent ownership and normalizes complete current dispute facts; never writes orders. */
final class DisputeRetriever
{
    public function __construct(private readonly DisputeGatewayInterface $disputeGateway) {}

    public function correlate(Event $stripeEvent, CredentialMode $credentialMode): ?DisputeCorrelation
    {
        $eventEnvelope = ReconciliationEvent::disputeEnvelope($stripeEvent, $credentialMode);
        $data = $this->disputeGateway->retrieve($eventEnvelope->resourceId);

        if (($data['object'] ?? null) !== Dispute::OBJECT_NAME || ($data['id'] ?? null) !== $eventEnvelope->resourceId) {
            throw new OrderDataException();
        }

        $chargeId = OrderData::nonEmptyString($data['charge'] ?? null);
        $paymentIntentId = $data['payment_intent'] ?? null;
        // Stripe resolves lookup IDs. Validate the returned identities and parent backlinks before trusting their facts.
        $charge = $this->disputeGateway->retrieveCharge($chargeId);

        if ($paymentIntentId === null) {
            $paymentIntentId = $charge['payment_intent'] ?? null;
        }

        $paymentIntentId = OrderData::string($paymentIntentId);
        $paymentIntent = $this->disputeGateway->retrievePaymentIntent($paymentIntentId);

        if (($paymentIntent['object'] ?? null) !== PaymentIntent::OBJECT_NAME || ($paymentIntent['id'] ?? null) !== $paymentIntentId) {
            throw new OrderDataException();
        }

        $metadata = OrderData::map($paymentIntent['metadata'] ?? []);

        // Dispute metadata cannot establish order ownership; use the current PaymentIntent rather than copied Charge metadata.
        // https://docs.stripe.com/metadata#copy-metadata-to-another-object
        if (($metadata[PluginMetadata::OWNER_KEY] ?? null) !== PluginMetadata::NAME) {
            return null;
        }

        $orderPageUuid = OrderData::uuid(OrderData::text($metadata[PluginMetadata::ORDER_KEY] ?? null));
        $currency = strtoupper(OrderData::string($paymentIntent['currency'] ?? null));
        $liveMode = OrderData::boolean($paymentIntent['livemode'] ?? null);

        if ($liveMode !== ($credentialMode === CredentialMode::Live)) {
            throw new OrderDataException();
        }

        $this->validateCharge(
            charge: $charge,
            chargeId: $chargeId,
            paymentIntentId: $paymentIntentId,
            currency: $currency,
            liveMode: $liveMode,
        );

        if (OrderData::boolean($data['livemode'] ?? null) !== $liveMode) {
            throw new OrderDataException();
        }

        $disputeSnapshot = DisputeSnapshot::fromStripe($data, $paymentIntentId);

        if ($disputeSnapshot->amount()->getCurrency()->getCurrencyCode() !== $currency) {
            throw new OrderDataException();
        }

        return new DisputeCorrelation(
            orderPageUuid: $orderPageUuid,
            disputeSnapshot: $disputeSnapshot,
            reconciliationEvent: ReconciliationEvent::fromFinancialSnapshot($stripeEvent, $disputeSnapshot, $credentialMode),
        );
    }

    /** Null correlation reads current facts without requiring a triggering Dispute. */
    public function retrieve(?DisputeCorrelation $disputeCorrelation, CheckoutSessionObservation $checkoutSessionObservation): DisputeCollection
    {
        $paymentIntentId = $checkoutSessionObservation->payment()->stripePaymentIntentId() ?? throw new OrderDataException();

        if ($disputeCorrelation !== null && $disputeCorrelation->disputeSnapshot->stripePaymentIntentId() !== $paymentIntentId) {
            throw new OrderDataException();
        }

        $paymentAmount = $checkoutSessionObservation->payment()->amount() ?? throw new OrderDataException();
        $currency = $paymentAmount->getCurrency()->getCurrencyCode();
        $validatedChargeIds = [];
        $disputes = [];
        $found = false;

        if ($checkoutSessionObservation->payment()->stripeChargeId() !== null) {
            // The complete Checkout read already proved the latest Charge's parent, currency and mode.
            $validatedChargeIds[$checkoutSessionObservation->payment()->stripeChargeId()] = true;
        }

        if ($disputeCorrelation !== null) {
            // Reuse the triggering Charge's proven parent within this operation.
            $validatedChargeIds[$disputeCorrelation->disputeSnapshot->stripeChargeId()] = true;
        }

        foreach ($this->disputeGateway->allForPaymentIntent($paymentIntentId) as $data) {
            $chargeId = OrderData::nonEmptyString($data['charge'] ?? null);
            $disputePaymentIntentId = $data['payment_intent'] ?? null;

            if (isset($validatedChargeIds[$chargeId]) === false) {
                $this->validateCharge(
                    charge: $this->disputeGateway->retrieveCharge($chargeId),
                    chargeId: $chargeId,
                    paymentIntentId: $paymentIntentId,
                    currency: $currency,
                    liveMode: $checkoutSessionObservation->liveMode(),
                );
                $validatedChargeIds[$chargeId] = true;
            }

            $disputePaymentIntentId ??= $paymentIntentId;

            if (OrderData::boolean($data['livemode'] ?? null) !== $checkoutSessionObservation->liveMode()) {
                throw new OrderDataException();
            }

            if ($disputePaymentIntentId !== $paymentIntentId) {
                throw new OrderDataException();
            }

            $disputeSnapshot = DisputeSnapshot::fromStripe($data, $paymentIntentId);

            if ($disputeCorrelation !== null && $disputeSnapshot->stripeDisputeId() === $disputeCorrelation->disputeSnapshot->stripeDisputeId()) {
                // Current status, amount and evidence can change between reads; stable parent identity cannot.
                if ($disputeSnapshot->stripeChargeId() !== $disputeCorrelation->disputeSnapshot->stripeChargeId()) {
                    throw new OrderDataException();
                }

                $found = true;
            }

            $disputes[] = $disputeSnapshot;
        }

        if ($disputeCorrelation !== null && $found === false) {
            throw new OrderDataException();
        }

        return DisputeCollection::fromSnapshots(
            disputes: $disputes,
            paymentIntentId: $paymentIntentId,
            paymentAmount: $paymentAmount,
        );
    }

    /** @param array<string, mixed> $charge */
    private function validateCharge(array $charge, string $chargeId, string $paymentIntentId, string $currency, bool $liveMode): void
    {
        if (($charge['object'] ?? null) !== Charge::OBJECT_NAME || ($charge['id'] ?? null) !== $chargeId) {
            throw new OrderDataException();
        }

        // Verify the disputed Charge's parent rather than requiring the latest Charge.
        // https://docs.stripe.com/api/disputes/object#dispute_object-charge
        if (($charge['payment_intent'] ?? null) !== $paymentIntentId) {
            throw new OrderDataException();
        }

        if (strtoupper(OrderData::string($charge['currency'] ?? null)) !== $currency) {
            throw new OrderDataException();
        }

        if (($charge['livemode'] ?? null) !== $liveMode) {
            throw new OrderDataException();
        }
    }
}
