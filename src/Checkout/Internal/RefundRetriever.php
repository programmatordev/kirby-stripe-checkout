<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use ProgrammatorDev\StripeCheckout\Stripe\Refund\RefundGatewayInterface;
use Stripe\Charge;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\Refund;

/** @internal Establishes parent ownership and normalizes complete current refund facts; never writes orders. */
final class RefundRetriever
{
    public function __construct(private readonly RefundGatewayInterface $refundGateway) {}

    public function correlate(Event $stripeEvent, CredentialMode $credentialMode): ?RefundCorrelation
    {
        $eventEnvelope = ReconciliationEvent::refundEnvelope($stripeEvent, $credentialMode);
        $data = $this->refundGateway->retrieve($eventEnvelope->resourceId);

        if (($data['object'] ?? null) !== Refund::OBJECT_NAME || ($data['id'] ?? null) !== $eventEnvelope->resourceId) {
            throw new OrderDataException();
        }

        $chargeId = $data['charge'] ?? null;
        $paymentIntentId = $data['payment_intent'] ?? null;
        // Stripe resolves lookup IDs. Validate the returned identities and parent backlinks before trusting their facts.
        $charge = $chargeId === null ? null : $this->refundGateway->retrieveCharge(OrderData::string($chargeId));

        if ($paymentIntentId === null) {
            $paymentIntentId = $charge['payment_intent'] ?? null;
        }

        $paymentIntentId = OrderData::string($paymentIntentId);
        $paymentIntent = $this->refundGateway->retrievePaymentIntent($paymentIntentId);

        if (($paymentIntent['object'] ?? null) !== PaymentIntent::OBJECT_NAME || ($paymentIntent['id'] ?? null) !== $paymentIntentId) {
            throw new OrderDataException();
        }

        $metadata = OrderData::map($paymentIntent['metadata'] ?? []);

        // Refund metadata is independent. Dashboard refunds are owned through the current PaymentIntent, not copied Charge metadata.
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

        if ($charge !== null) {
            $this->validateCharge(
                charge: $charge,
                chargeId: OrderData::string($chargeId),
                paymentIntentId: $paymentIntentId,
                currency: $currency,
                liveMode: $liveMode,
            );
        }

        $refundSnapshot = RefundSnapshot::fromStripe($data, $paymentIntentId);

        if ($refundSnapshot->amount()->getCurrency()->getCurrencyCode() !== $currency) {
            throw new OrderDataException();
        }

        return new RefundCorrelation(
            orderPageUuid: $orderPageUuid,
            refundSnapshot: $refundSnapshot,
            reconciliationEvent: ReconciliationEvent::fromFinancialSnapshot($stripeEvent, $refundSnapshot, $credentialMode),
        );
    }

    /** Null correlation reads current facts without requiring a triggering Refund. */
    public function retrieve(?RefundCorrelation $refundCorrelation, CheckoutSessionObservation $checkoutSessionObservation): RefundCollection
    {
        $paymentIntentId = $checkoutSessionObservation->payment()->stripePaymentIntentId() ?? throw new OrderDataException();

        if ($refundCorrelation !== null && $refundCorrelation->refundSnapshot->stripePaymentIntentId() !== $paymentIntentId) {
            throw new OrderDataException();
        }

        $paymentAmount = $checkoutSessionObservation->payment()->amount() ?? throw new OrderDataException();
        $currency = $paymentAmount->getCurrency()->getCurrencyCode();
        $validatedChargeIds = [];
        $refunds = [];
        $found = false;

        if ($checkoutSessionObservation->payment()->stripeChargeId() !== null) {
            // The complete Checkout read already proved the latest Charge's parent, currency and mode.
            $validatedChargeIds[$checkoutSessionObservation->payment()->stripeChargeId()] = true;
        }

        if ($refundCorrelation?->refundSnapshot->stripeChargeId() !== null) {
            // Initial correlation already proved this Charge's parent; sibling refunds can reuse that proof within this operation.
            $validatedChargeIds[$refundCorrelation->refundSnapshot->stripeChargeId()] = true;
        }

        foreach ($this->refundGateway->allForPaymentIntent($paymentIntentId) as $data) {
            $chargeId = $data['charge'] ?? null;
            $refundPaymentIntentId = $data['payment_intent'] ?? null;

            if ($chargeId !== null) {
                $chargeId = OrderData::string($chargeId);

                if (isset($validatedChargeIds[$chargeId]) === false) {
                    $this->validateCharge(
                        charge: $this->refundGateway->retrieveCharge($chargeId),
                        chargeId: $chargeId,
                        paymentIntentId: $paymentIntentId,
                        currency: $currency,
                        liveMode: $checkoutSessionObservation->liveMode(),
                    );
                    $validatedChargeIds[$chargeId] = true;
                }

                $refundPaymentIntentId ??= $paymentIntentId;
            }

            if ($refundPaymentIntentId !== $paymentIntentId) {
                throw new OrderDataException();
            }

            $refundSnapshot = RefundSnapshot::fromStripe($data, $paymentIntentId);

            if ($refundCorrelation !== null && $refundSnapshot->stripeRefundId() === $refundCorrelation->refundSnapshot->stripeRefundId()) {
                // Status/reason can change between reads; immutable purchase identities cannot.
                if (
                    $refundSnapshot->stripeChargeId() !== $refundCorrelation->refundSnapshot->stripeChargeId()
                    || $refundSnapshot->amount()->isEqualTo($refundCorrelation->refundSnapshot->amount()) === false
                ) {
                    throw new OrderDataException();
                }

                $found = true;
            }

            $refunds[] = $refundSnapshot;
        }

        if ($refundCorrelation !== null && $found === false) {
            throw new OrderDataException();
        }

        return RefundCollection::fromSnapshots(
            refunds: $refunds,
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

        // A refund can refer to an earlier Charge, so verify its parent rather than requiring the latest Charge.
        // https://docs.stripe.com/api/refunds/object#refund_object-charge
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
