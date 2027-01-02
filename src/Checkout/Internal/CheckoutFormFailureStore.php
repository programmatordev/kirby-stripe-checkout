<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Session\Session;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Kirby\SessionWriteLock;
use Throwable;

/**
 * Bounded native-session state for returning one safe form error to its initiating page.
 *
 * @internal
 */
final class CheckoutFormFailureStore
{
    public const KEY = 'programmatordev.stripe-checkout.form-results';

    private const SCHEMA_VERSION = 1;

    private const MAX_FAILURES = 100;

    private const REFERENCE_PATTERN = '/\A[a-f0-9]{64}\z/D';

    public function __construct(private readonly Session $session) {}

    public function save(
        CheckoutError $checkoutError,
        CheckoutRecovery $checkoutRecovery,
        DateTimeImmutable $savedAt,
    ): string {
        return SessionWriteLock::run($this->session, function () use ($checkoutError, $checkoutRecovery, $savedAt): string {
            $checkoutFormFailures = $this->current($savedAt->getTimestamp());
            $browserAttempt = $checkoutRecovery->browserAttempt;

            // Repeated failures update the same entry without exposing the attempt token in the URL.
            // Keep the hash prefix stable so existing redirect links see the latest failure.
            $reference = hash('sha256', 'stripe-checkout.form-result:' . $browserAttempt->token()->value());
            $retryInput = $checkoutRecovery->retryInput($checkoutFormFailures[$reference]->retryInput ?? null);
            // Replacing a failure at capacity must not evict another form.
            unset($checkoutFormFailures[$reference]);

            if (count($checkoutFormFailures) >= self::MAX_FAILURES) {
                foreach ($checkoutFormFailures as $storedReference => $checkoutFormFailure) {
                    if ($checkoutFormFailure->decision === CheckoutRecoveryDecision::Fresh) {
                        unset($checkoutFormFailures[$storedReference]);
                        break;
                    }
                }
            }

            // Both Reuse and Stop protect an existing purchase, even when there are no Direct fields to restore.
            // Losing the failure could make a later page render issue a competing attempt.
            if (count($checkoutFormFailures) >= self::MAX_FAILURES) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED);
            }

            $checkoutFormFailures[$reference] = new CheckoutFormFailure(
                checkoutError: $checkoutError,
                checkoutFormFailureContext: CheckoutFormFailureContext::fromAttempt($browserAttempt),
                decision: $checkoutRecovery->hostedFormDecision(),
                attemptToken: $browserAttempt->token(),
                retryInput: $retryInput,
                expiresAt: BrowserAttemptStore::retainedUntil($browserAttempt),
            );
            $this->write($checkoutFormFailures);

            return $reference;
        });
    }

    public function find(string $reference, DateTimeImmutable $checkedAt): ?CheckoutFormFailure
    {
        // Reject unrelated query input before locking the session.
        if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {
            return null;
        }

        return SessionWriteLock::run($this->session, function () use ($reference, $checkedAt): ?CheckoutFormFailure {
            return $this->current($checkedAt->getTimestamp(), $reference)[$reference] ?? null;
        });
    }

    /** @return array<string, CheckoutFormFailure> */
    private function current(int $checkedAt, ?string $requestedReference = null): array
    {
        $payload = $this->session->get(self::KEY);

        if ($payload === null) {
            return [];
        }

        if (
            is_array($payload) === false
            || ($payload['schema'] ?? null) !== self::SCHEMA_VERSION
            || is_array($payload['results'] ?? null) === false
        ) {
            if ($requestedReference !== null) {
                $this->write([]);
            }

            return [];
        }

        $storedCount = count($payload['results']);
        $checkoutFormFailures = [];

        foreach ($payload['results'] as $reference => $failureData) {
            if (
                is_string($reference) === false
                || preg_match(self::REFERENCE_PATTERN, $reference) !== 1
                || is_array($failureData) === false
                || is_int($failureData['expiresAt'] ?? null) === false
                || $checkedAt >= $failureData['expiresAt']
            ) {
                unset($payload['results'][$reference]);
                continue;
            }

            // Only a save needs every recovery decision to protect retries at capacity.
            if ($requestedReference !== null && $requestedReference !== $reference) {
                continue;
            }

            try {
                $checkoutFormFailures[$reference] = CheckoutFormFailure::fromArray($failureData);
            } catch (Throwable) {
                unset($payload['results'][$reference]);
            }
        }

        // A lookup only removes entries. A save will replace the entire map.
        if ($requestedReference !== null && count($payload['results']) !== $storedCount) {
            $this->session->set(self::KEY, $payload);
        }

        return $checkoutFormFailures;
    }

    /** @param array<string, CheckoutFormFailure> $checkoutFormFailures */
    private function write(array $checkoutFormFailures): void
    {
        $this->session->set(self::KEY, [
            'schema' => self::SCHEMA_VERSION,
            'results' => array_map(
                static fn(CheckoutFormFailure $checkoutFormFailure): array => $checkoutFormFailure->toArray(),
                $checkoutFormFailures,
            ),
        ]);
    }
}
