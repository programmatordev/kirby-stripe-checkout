<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ReconciliationEvent;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use Stripe\Event;

/** @internal Provider Event attempts/outcomes only; hook delivery identities and snapshots live elsewhere. */
final class StripeEventLedger
{
    // The stored schema must still recognize past Events after webhook subscriptions change.
    private const CHECKOUT_SESSION_TYPES = [
        Event::CHECKOUT_SESSION_COMPLETED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
        Event::CHECKOUT_SESSION_EXPIRED,
    ];
    private const DISPUTE_TYPES = [
        Event::CHARGE_DISPUTE_CREATED,
        Event::CHARGE_DISPUTE_UPDATED,
        Event::CHARGE_DISPUTE_CLOSED,
        Event::CHARGE_DISPUTE_FUNDS_WITHDRAWN,
        Event::CHARGE_DISPUTE_FUNDS_REINSTATED,
    ];
    private const FINANCIAL_TYPES = [Event::REFUND_CREATED, Event::REFUND_UPDATED, Event::REFUND_FAILED, ...self::DISPUTE_TYPES];
    private const TYPES = [...self::CHECKOUT_SESSION_TYPES, Event::PAYMENT_INTENT_REQUIRES_ACTION, ...self::FINANCIAL_TYPES];

    /** @param list<array<string, mixed>> $entries */
    public static function hasUnresolvedEvents(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry['status'] !== 'processed') {
                return true;
            }
        }

        return false;
    }

    /** @param list<array<string, mixed>> $entries */
    public static function checkoutSessionId(array $entries): ?string
    {
        $sessionId = null;

        foreach ($entries as $entry) {
            if (in_array($entry['type'], self::CHECKOUT_SESSION_TYPES, true) === false) {
                continue;
            }

            // Several events can identify one Session. Never guess between different Sessions.
            if ($sessionId !== null && $entry['resourceId'] !== $sessionId) {
                return null;
            }

            $sessionId = OrderData::string($entry['resourceId']);
        }

        return $sessionId;
    }

    /** @param list<array<string, mixed>> $entries */
    public static function isComplete(array $entries, ReconciliationEvent $reconciliationEvent): bool
    {
        foreach ($entries as $entry) {
            if ($entry['id'] === $reconciliationEvent->id) {
                self::assertSameEvent($entry, $reconciliationEvent);

                return $entry['status'] === 'processed';
            }
        }

        return false;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public static function attempted(array $entries, ReconciliationEvent $reconciliationEvent, DateTimeImmutable $now): array
    {
        foreach ($entries as $index => $entry) {
            if ($entry['id'] === $reconciliationEvent->id) {
                self::assertSameEvent($entry, $reconciliationEvent);

                if ($entry['status'] !== 'processed') {
                    $entries[$index]['attempts'] = OrderData::integer($entry['attempts']) + 1;
                    // Keep attempt time monotonic even if the local clock moves backward.
                    $entries[$index]['lastAttemptAt'] = max($entry['lastAttemptAt'], OrderData::timestamp($now));
                }

                return $entries;
            }
        }

        $entry = [
            'id' => $reconciliationEvent->id,
            'type' => $reconciliationEvent->type,
            'createdAt' => $reconciliationEvent->createdAt,
            'resourceId' => $reconciliationEvent->resourceId,
            'status' => 'pending',
            'attempts' => 1,
            'lastAttemptAt' => OrderData::timestamp($now),
            'errorCode' => null,
        ];

        if ($reconciliationEvent->stripePaymentIntentId !== null) {
            $entry['stripePaymentIntentId'] = $reconciliationEvent->stripePaymentIntentId;
            $entry['stripeChargeId'] = $reconciliationEvent->stripeChargeId;
        }

        $entries[] = $entry;

        return $entries;
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @return list<array<string, mixed>>
     */
    public static function outcome(array $entries, ReconciliationEvent $reconciliationEvent, ?string $errorCode = null): array
    {
        foreach ($entries as $index => $entry) {
            if ($entry['id'] === $reconciliationEvent->id) {
                self::assertSameEvent($entry, $reconciliationEvent);

                // A concurrent successful processor wins over a late failure from another attempt.
                if ($entry['status'] !== 'processed') {
                    $entries[$index]['status'] = $errorCode === null ? 'processed' : 'failed';
                    $entries[$index]['errorCode'] = $errorCode;
                }

                return $entries;
            }
        }

        throw new OrderDataException();
    }

    /** @return list<array<string, mixed>> */
    public static function normalize(mixed $value): array
    {
        $entries = [];
        $ids = [];
        $keys = ['id', 'type', 'createdAt', 'resourceId', 'status', 'attempts', 'lastAttemptAt', 'errorCode'];

        foreach (OrderData::list($value) as $entry) {
            $entry = OrderData::map($entry);
            $isFinancial = in_array($entry['type'] ?? null, self::FINANCIAL_TYPES, true);
            $entryKeys = $isFinancial ? [...$keys, 'stripePaymentIntentId', 'stripeChargeId'] : $keys;
            OrderData::validateAllowedKeys($entry, $entryKeys);
            OrderData::validateRequiredKeys($entry, $entryKeys);
            $id = OrderData::string($entry['id']);
            $type = OrderData::string($entry['type']);
            $resourceId = OrderData::string($entry['resourceId']);

            if ($id === '' || $resourceId === '') {
                throw new OrderDataException();
            }

            if ($isFinancial) {
                if (OrderData::string($entry['stripePaymentIntentId']) === '') {
                    throw new OrderDataException();
                }

                if ($entry['stripeChargeId'] !== null && OrderData::string($entry['stripeChargeId']) === '') {
                    throw new OrderDataException();
                }
            }

            if (in_array($type, self::DISPUTE_TYPES, true) && $entry['stripeChargeId'] === null) {
                throw new OrderDataException();
            }

            if (isset($ids[$id])) {
                throw new OrderDataException();
            }

            if (in_array($type, self::TYPES, true) === false) {
                throw new OrderDataException();
            }

            if (OrderData::integer($entry['createdAt']) < 0) {
                throw new OrderDataException();
            }

            self::validateProcessingOutcome($entry);
            $ids[$id] = true;
            $entries[] = $entry;
        }

        return $entries;
    }

    /** @param array<string, mixed> $entry */
    private static function validateProcessingOutcome(array $entry): void
    {
        // An Event enters this ledger only when an attempt is recorded, so pending entries also require attempt history.
        if (OrderData::integer($entry['attempts']) < 1) {
            throw new OrderDataException();
        }

        if (in_array($entry['status'], ['pending', 'processed', 'failed'], true) === false) {
            throw new OrderDataException();
        }

        if (($entry['status'] === 'failed') !== ($entry['errorCode'] !== null)) {
            throw new OrderDataException();
        }

        $errors = [CheckoutErrorCode::SESSION_INCOMPATIBLE, CheckoutErrorCode::SESSION_REJECTED, CheckoutErrorCode::SESSION_UNAVAILABLE, CheckoutErrorCode::SESSION_UNCERTAIN, CheckoutErrorCode::RECONCILIATION_CONFLICT];

        if ($entry['errorCode'] !== null && in_array($entry['errorCode'], $errors, true) === false) {
            throw new OrderDataException();
        }

        OrderData::date($entry['lastAttemptAt']);
    }

    /**
     * @param list<array<string, mixed>> $before
     * @param list<array<string, mixed>> $after
     */
    public static function validateTransition(array $before, array $after): void
    {
        $identityKeys = array_flip(['id', 'type', 'createdAt', 'resourceId', 'stripePaymentIntentId', 'stripeChargeId']);

        foreach ($before as $index => $entry) {
            $updated = $after[$index] ?? throw new OrderDataException();
            $identity = array_intersect_key($entry, $identityKeys);
            $updatedIdentity = array_intersect_key($updated, $identityKeys);

            if ($identity !== $updatedIdentity) {
                throw new OrderDataException();
            }

            if ($updated['attempts'] < $entry['attempts']) {
                throw new OrderDataException();
            }

            if ($updated['lastAttemptAt'] < $entry['lastAttemptAt']) {
                throw new OrderDataException();
            }

            // Once processed, the entire entry is final, including its attempt history.
            if ($entry['status'] === 'processed' && $updated !== $entry) {
                throw new OrderDataException();
            }
        }
    }

    /** @param array<string, mixed> $entry */
    private static function assertSameEvent(array $entry, ReconciliationEvent $reconciliationEvent): void
    {
        // A reused Event ID must not hide a different resource or financial parent behind duplicate suppression.
        if (($entry['stripePaymentIntentId'] ?? null) !== $reconciliationEvent->stripePaymentIntentId || ($entry['stripeChargeId'] ?? null) !== $reconciliationEvent->stripeChargeId) {
            throw new OrderDataException();
        }

        if ($entry['type'] !== $reconciliationEvent->type || $entry['createdAt'] !== $reconciliationEvent->createdAt || $entry['resourceId'] !== $reconciliationEvent->resourceId) {
            throw new OrderDataException();
        }
    }
}
