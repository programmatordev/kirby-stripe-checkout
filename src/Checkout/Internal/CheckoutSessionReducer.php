<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\FinalLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundCollection;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use Stripe\Checkout\Session;
use Stripe\PaymentIntent;

/** @internal Monotonic checkout/payment reduction of one complete observation, never a provider Event's state. */
final class CheckoutSessionReducer
{
    /**
     * The store owns updatedAt after canonical normalization; $now timestamps newly observed lifecycle facts only.
     *
     * @param array<string, mixed> $data Fresh locked order content.
     * @return array<string, mixed> Canonical persistence projection, committed by the existing store.
     */
    public function reduce(array $data, CheckoutSessionObservation $checkoutSessionObservation, DateTimeImmutable $now): array
    {
        $checkoutStatus = CheckoutStatus::fromStripe($checkoutSessionObservation->status()) ?? throw new OrderDataException();
        $paymentStatus = $this->paymentStatus($checkoutSessionObservation, $checkoutStatus);
        $previousPaymentStatus = PaymentStatus::from(OrderData::string($data['paymentStatus']));
        $previousCheckoutStatus = CheckoutStatus::from(OrderData::string($data['checkoutStatus']));

        if (
            $previousCheckoutStatus === CheckoutStatus::Complete && $checkoutStatus !== CheckoutStatus::Complete
            || in_array($previousPaymentStatus, [PaymentStatus::Paid, PaymentStatus::NoPaymentRequired], true) && $paymentStatus !== $previousPaymentStatus
            || $previousPaymentStatus === PaymentStatus::Failed && $paymentStatus === PaymentStatus::Pending
        ) {
            // A stale/out-of-order trigger cannot erase a committed terminal observation or replace its capability snapshots.
            return $data;
        }

        if ($previousCheckoutStatus === CheckoutStatus::Expired && $checkoutStatus !== CheckoutStatus::Expired) {
            throw new OrderDataException();
        }

        $payment = Payment::fromSnapshot(
            snapshot: $checkoutSessionObservation->payment(),
            status: $paymentStatus,
            currency: OrderData::string($data['currency']),
        );
        $after = [
            ...$data,
            ...$checkoutSessionObservation->association()->toOrderData(),
            'checkoutStatus' => $checkoutStatus->value,
            'paymentStatus' => $paymentStatus->value,
            'stripePaymentIntentId' => $payment->stripePaymentIntentId(),
            'stripeChargeId' => $payment->stripeChargeId(),
            'stripeInvoiceId' => $checkoutSessionObservation->stripeInvoiceId(),
            'payment' => $payment->toArray(),
            'lineItems' => array_map(
                static fn(FinalLineItemSnapshot $finalLineItemSnapshot): array => $finalLineItemSnapshot->toArray(),
                $checkoutSessionObservation->lineItems(),
            ),
        ];
        $timestamp = OrderData::timestamp($now);
        $stateTimestamp = match ($checkoutStatus) {
            CheckoutStatus::Open => 'checkoutOpenedAt',
            CheckoutStatus::Complete => 'checkoutCompletedAt',
            CheckoutStatus::Expired => 'checkoutExpiredAt',
        };
        $after[$stateTimestamp] ??= $timestamp;

        if ($checkoutStatus === CheckoutStatus::Complete) {
            // Replace all capability fields in one projection, including authoritative absences.
            $after = [
                ...$after,
                ...$checkoutSessionObservation->snapshot()->toArray(),
                'subtotal' => (string) $checkoutSessionObservation->subtotal()->getAmount(),
                'total' => (string) $checkoutSessionObservation->total()->getAmount(),
            ];

            if (in_array($paymentStatus, [PaymentStatus::Paid, PaymentStatus::NoPaymentRequired], true)) {
                $after['paidAt'] ??= $timestamp;
            } elseif ($paymentStatus === PaymentStatus::Failed) {
                $after['paymentFailedAt'] ??= $timestamp;
            }
        }

        return $after;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<LifecycleNotification>
     */
    public function notifications(array $before, array $after, ?PaymentAction $nextAction = null): array
    {
        $lifecycleNotifications = [];

        if (isset($before['stripeCheckoutSessionId']) === false && isset($after['stripeCheckoutSessionId'])) {
            $lifecycleNotifications[] = new LifecycleNotification(LifecycleEventType::SessionCreated);
        }

        if ($before['paymentStatus'] !== $after['paymentStatus']) {
            $lifecycleEventType = match (PaymentStatus::from(OrderData::string($after['paymentStatus']))) {
                PaymentStatus::Pending => LifecycleEventType::PaymentPending,
                PaymentStatus::Paid, PaymentStatus::NoPaymentRequired => LifecycleEventType::PaymentSucceeded,
                PaymentStatus::Failed => LifecycleEventType::PaymentFailed,
                PaymentStatus::Unpaid => null,
            };

            if ($lifecycleEventType !== null) {
                $lifecycleNotifications[] = new LifecycleNotification($lifecycleEventType);
            }
        }

        /** @var list<array<string, mixed>> $deliveries */
        $deliveries = $before['lifecycleDeliveries'] ?? [];

        // Requires-action can precede Checkout completion; it is not a pending-payment transition.
        // Event IDs identify duplicates, not creation timestamps (which can tie or arrive out of order).
        // https://docs.stripe.com/webhooks#event-ordering
        if (
            $nextAction !== null
            && in_array($after['paymentStatus'], [PaymentStatus::Unpaid->value, PaymentStatus::Pending->value], true)
            && $after['checkoutStatus'] !== CheckoutStatus::Expired->value
            && HookDeliveryLedger::hasAction($deliveries, $nextAction) === false
        ) {
            $lifecycleNotifications[] = new LifecycleNotification(LifecycleEventType::PaymentRequiresAction, $nextAction);
        }

        if ($before['checkoutStatus'] !== $after['checkoutStatus'] && $after['checkoutStatus'] === CheckoutStatus::Expired->value) {
            $lifecycleNotifications[] = new LifecycleNotification(LifecycleEventType::CheckoutExpired);
        }

        return $lifecycleNotifications;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function reduceRefunds(array $data, RefundCollection $refundCollection, DateTimeImmutable $now): array
    {
        $payment = Payment::fromArray(OrderData::map($data['payment'] ?? null));
        $previous = isset($data['refunds']) ? RefundCollection::fromArray(
            OrderData::list($data['refunds']),
            $payment->stripePaymentIntentId() ?? throw new OrderDataException(),
            $payment->amount() ?? throw new OrderDataException(),
        ) : null;
        $refundCollection = $refundCollection->observed($previous, OrderData::date(max(OrderData::timestamp($now), $data['updatedAt'])));
        $items = $refundCollection->toArray();

        if ($items === ($data['refunds'] ?? [])) {
            return $data;
        }

        $total = $refundCollection->refundedTotal();

        $after = [
            ...$data,
            'refunds' => $items,
            'refundStatus' => $refundCollection->refundStatus()->value,
            'refundedTotal' => $total->isZero() ? '0' : (string) $total->getAmount(),
            'refundHasActive' => $refundCollection->refundHasActive(),
            'refundRequiresAction' => $refundCollection->refundRequiresAction(),
            'refundHasFailed' => $refundCollection->refundHasFailed(),
            'refundUpdatedAt' => max(OrderData::timestamp($now), $data['updatedAt']),
        ];

        // Empty collections have no observation timestamp in the canonical schema.
        if ($items === []) {
            unset($after['refundUpdatedAt']);
        }

        return $after;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function reduceDisputes(array $data, DisputeCollection $disputeCollection, DateTimeImmutable $now): array
    {
        $payment = Payment::fromArray(OrderData::map($data['payment'] ?? null));
        $previous = isset($data['disputes']) ? DisputeCollection::fromArray(
            OrderData::list($data['disputes']),
            $payment->stripePaymentIntentId() ?? throw new OrderDataException(),
            $payment->amount() ?? throw new OrderDataException(),
        ) : null;
        $disputeCollection = $disputeCollection->observed($previous, OrderData::date(max(OrderData::timestamp($now), $data['updatedAt'])));
        $items = $disputeCollection->toArray();

        if ($items === ($data['disputes'] ?? [])) {
            return $data;
        }

        $after = [
            ...$data,
            'disputes' => $items,
            'disputeStatus' => $disputeCollection->disputeStatus()->value,
            'disputeRequiresResponse' => $disputeCollection->disputeRequiresResponse(),
            'disputeHasLost' => $disputeCollection->disputeHasLost(),
            'disputeUpdatedAt' => max(OrderData::timestamp($now), $data['updatedAt']),
        ];

        if ($items === []) {
            unset($after['disputeUpdatedAt']);
        }

        return $after;
    }

    private function paymentStatus(CheckoutSessionObservation $checkoutSessionObservation, CheckoutStatus $checkoutStatus): PaymentStatus
    {
        if ($checkoutStatus !== CheckoutStatus::Complete) {
            return PaymentStatus::Unpaid;
        }

        // The Session is authoritative for paid/no-cost outcomes; a Charge may belong to an earlier failed attempt.
        // https://docs.stripe.com/payments/checkout/fulfill-orders
        return match ($checkoutSessionObservation->paymentStatus()) {
            Session::PAYMENT_STATUS_PAID => PaymentStatus::Paid,
            Session::PAYMENT_STATUS_NO_PAYMENT_REQUIRED => PaymentStatus::NoPaymentRequired,
            Session::PAYMENT_STATUS_UNPAID => in_array(
                $checkoutSessionObservation->payment()->paymentIntentStatus(),
                [PaymentIntent::STATUS_CANCELED, PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD],
                true,
            )
                ? PaymentStatus::Failed : PaymentStatus::Pending,
            default => throw new OrderDataException(),
        };
    }
}
