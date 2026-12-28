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
final class CheckoutFormResultStore
{
    public const KEY = 'programmatordev.stripe-checkout.form-results';

    private const SCHEMA_VERSION = 1;

    private const MAX_RESULTS = 100;

    private const REFERENCE_PATTERN = '/\A[a-f0-9]{64}\z/D';

    public function __construct(private readonly Session $session) {}

    public function save(
        CheckoutError $error,
        CheckoutRecovery $checkoutRecovery,
        DateTimeImmutable $savedAt,
    ): string {
        return SessionWriteLock::run($this->session, function () use ($error, $checkoutRecovery, $savedAt): string {
            $results = $this->current($savedAt->getTimestamp());
            $browserAttempt = $checkoutRecovery->browserAttempt;

            // Repeated failures update one result without exposing the attempt token in the URL.
            $reference = hash('sha256', 'stripe-checkout.form-result:' . $browserAttempt->token()->value());
            $retryInput = $checkoutRecovery->retryInput($results[$reference]->retryInput ?? null);
            // Replacing a result at capacity must not evict another form.
            unset($results[$reference]);

            if (count($results) >= self::MAX_RESULTS) {
                foreach ($results as $storedReference => $result) {
                    if ($result->decision === CheckoutRecoveryDecision::Fresh) {
                        unset($results[$storedReference]);
                        break;
                    }
                }
            }

            // Both Reuse and Stop protect an existing purchase, even when there are no Direct fields to restore.
            // Losing the result could make a later page render issue a competing attempt.
            if (count($results) >= self::MAX_RESULTS) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED);
            }

            $results[$reference] = new CheckoutFormResult(
                error: $error,
                context: CheckoutFormResultContext::fromAttempt($browserAttempt),
                decision: $checkoutRecovery->hostedFormDecision(),
                attemptToken: $browserAttempt->token(),
                retryInput: $retryInput,
                expiresAt: BrowserAttemptStore::retainedUntil($browserAttempt),
            );
            $this->write($results);

            return $reference;
        });
    }

    public function find(string $reference, DateTimeImmutable $checkedAt): ?CheckoutFormResult
    {
        // Reject unrelated query input before opening and rewriting session state.
        if (preg_match(self::REFERENCE_PATTERN, $reference) !== 1) {
            return null;
        }

        return SessionWriteLock::run($this->session, function () use ($reference, $checkedAt): ?CheckoutFormResult {
            $results = $this->current($checkedAt->getTimestamp());
            // Prune expired results on lookup while keeping the matching result available across page refreshes.
            $this->write($results);

            return $results[$reference] ?? null;
        });
    }

    /** @return array<string, CheckoutFormResult> */
    private function current(int $checkedAt): array
    {
        $payload = $this->session->data()->get(self::KEY);
        $results = [];

        if (is_array($payload) && ($payload['schema'] ?? null) === self::SCHEMA_VERSION && is_array($payload['results'] ?? null)) {
            foreach ($payload['results'] as $reference => $resultData) {
                if (
                    is_string($reference) === false
                    || preg_match(self::REFERENCE_PATTERN, $reference) !== 1
                    || is_array($resultData) === false
                ) {
                    continue;
                }

                try {
                    $result = CheckoutFormResult::fromArray($resultData);
                } catch (Throwable) {
                    continue;
                }

                if ($checkedAt >= $result->expiresAt) {
                    continue;
                }

                $results[$reference] = $result;
            }
        }

        return $results;
    }

    /** @param array<string, CheckoutFormResult> $results */
    private function write(array $results): void
    {
        $this->session->data()->set(self::KEY, [
            'schema' => self::SCHEMA_VERSION,
            'results' => array_map(static fn(CheckoutFormResult $result): array => $result->toArray(), $results),
        ]);
    }
}
