<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;

/** @internal Determines when housekeeping can reconcile or delete an Order and when manual deletion is allowed. */
final readonly class RetentionPolicy
{
    private const MANUAL_DELETION_SAFETY_DAYS = 1;

    public function __construct(private Settings $settings) {}

    /** @param array<string, mixed> $data Validated, freshly loaded canonical facts. */
    public function sessionIdForRecovery(array $data, DateTimeImmutable $now): ?string
    {
        if (in_array($data['checkoutStatus'], [CheckoutStatus::Complete->value, CheckoutStatus::Expired->value], true)) {
            return null;
        }

        if ($this->incompleteRetentionElapsed($data, $now) === false) {
            return null;
        }

        if (isset($data['stripeCheckoutSessionId'])) {
            return OrderData::string($data['stripeCheckoutSessionId']);
        }

        // A verified webhook can record the Session before its reconciliation succeeds.
        /** @var list<array<string, mixed>> $events */
        $events = $data['events'] ?? [];

        return StripeEventLedger::checkoutSessionId($events);
    }

    /** @param array<string, mixed> $data Validated, freshly loaded canonical facts. */
    public function isEligible(array $data, DateTimeImmutable $now): bool
    {
        /** @var list<array<string, mixed>> $events */
        $events = $data['events'] ?? [];

        // A Session refresh can confirm expiry while a webhook still has work to finish.
        // Keep the Order available for redelivery of that event.
        if (StripeEventLedger::hasUnresolvedEvents($events)) {
            return false;
        }

        // Checkout only exposes a redirect URL or client secret after the Session association is saved.
        if (in_array($data['checkoutStatus'], [CheckoutStatus::Creating->value, CheckoutStatus::CreationUncertain->value], true)) {
            return $this->incompleteRetentionElapsed($data, $now);
        }

        if (self::isTerminalUnpaid($data) === false) {
            return false;
        }

        if ($data['checkoutStatus'] !== CheckoutStatus::Complete->value) {
            return $this->incompleteRetentionElapsed($data, $now);
        }

        if ($this->settings->cleanupUnpaidOrders() === false) {
            return false;
        }

        // A delayed payment can fail after Checkout completes.
        // Start retention only once both facts are terminal, not while payment was still pending.
        $terminalAt = max(OrderData::string($data['checkoutCompletedAt']), OrderData::string($data['paymentFailedAt']));

        return self::oldEnough($terminalAt, $this->settings->unpaidOrderRetentionDays(), $now);
    }

    /** @param array<string, mixed> $data Validated, freshly loaded canonical facts. */
    public static function isManuallyEligible(array $data, DateTimeImmutable $now): bool
    {
        if (self::isTerminalUnpaid($data) === false) {
            return false;
        }

        // A retained browser attempt can still refer to this Order for 24 hours.
        // Deleting it sooner could make the same accepted attempt recreate the discarded Order identity.
        return self::oldEnough($data['createdAt'], self::MANUAL_DELETION_SAFETY_DAYS, $now);
    }

    /** @param array<string, mixed> $data Validated, freshly loaded canonical facts. */
    public static function isTerminalUnpaid(array $data): bool
    {
        if (in_array($data['paymentStatus'], [PaymentStatus::Unpaid->value, PaymentStatus::Failed->value], true) === false) {
            return false;
        }

        return match ($data['checkoutStatus']) {
            CheckoutStatus::CreationFailed->value => isset($data['stripeCheckoutSessionId']) === false,
            CheckoutStatus::Expired->value => true,
            CheckoutStatus::Complete->value => $data['paymentStatus'] === PaymentStatus::Failed->value,
            default => false,
        };
    }

    /** @param array<string, mixed> $data */
    private function incompleteRetentionElapsed(array $data, DateTimeImmutable $now): bool
    {
        // The one-day minimum covers the retry window and the Session deadline fixed at Order creation.
        return $this->settings->cleanupIncompleteOrders()
            && self::oldEnough($data['createdAt'], $this->settings->incompleteOrderRetentionDays(), $now);
    }

    private static function oldEnough(mixed $timestamp, int $days, DateTimeImmutable $now): bool
    {
        // Compare whole elapsed UTC days; timezone/DST changes must not shorten a retention period, and large configured periods must not overflow.
        $age = $now->getTimestamp() - OrderData::date($timestamp)->getTimestamp();

        return $age >= 0 && intdiv($age, 86400) >= $days;
    }
}
