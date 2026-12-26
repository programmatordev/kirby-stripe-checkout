<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Session\Session;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Kirby\SessionWriteLock;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use Throwable;

/**
 * Native browser authorization, atomic first binding and tracking of saved Orders.
 *
 * @internal
 */
final class BrowserAttemptStore
{
    public const KEY = 'programmatordev.stripe-checkout.attempts';

    private const SCHEMA_VERSION = 1;

    private const MAX_ATTEMPTS = 100;

    private const RETENTION_SECONDS = 86400;

    public function __construct(private readonly Session $session) {}

    public function issue(
        BrowserAttemptContext $context,
        string $initiatingUrl,
        DateTimeImmutable $issuedAt,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use ($context, $initiatingUrl, $issuedAt): BrowserAttempt {
            $attempts = $this->current($issuedAt->getTimestamp());

            // Retire the oldest unused form when rendering many actions.
            // Never evict an accepted purchase merely to issue another action.
            if (count($attempts) >= self::MAX_ATTEMPTS) {
                foreach ($attempts as $hash => $data) {
                    if (($data['boundAt'] ?? null) === null) {
                        unset($attempts[$hash]);
                        break;
                    }
                }
            }

            if (count($attempts) >= self::MAX_ATTEMPTS) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED);
            }

            $attempt = new BrowserAttempt(
                token: AttemptToken::generate(),
                context: $context,
                initiatingUrl: $initiatingUrl,
                issuedAt: $issuedAt->getTimestamp(),
            );
            $attempts[$attempt->token()->hash()] = $attempt->toArray();
            $this->write($attempts);

            return $attempt;
        });
    }

    public function load(
        AttemptToken $token,
        BrowserAttemptContext $context,
        DateTimeImmutable $checkedAt,
    ): BrowserAttempt {
        return $this->access($token, $context, $checkedAt);
    }

    /** @param list<string> $nonBlockingOrderPageUuids */
    public function bind(
        AttemptToken $token,
        BrowserAttemptContext $context,
        AttemptBinding $binding,
        CheckoutSubmissionInput $acceptedInput,
        DateTimeImmutable $boundAt,
        array $nonBlockingOrderPageUuids = [],
    ): BrowserAttempt {
        return $this->access(
            token: $token,
            context: $context,
            checkedAt: $boundAt,
            binding: $binding,
            acceptedInput: $acceptedInput,
            nonBlockingOrderPageUuids: $nonBlockingOrderPageUuids,
        );
    }

    public static function retainedUntil(BrowserAttempt $attempt): int
    {
        return ($attempt->boundAt() ?? $attempt->issuedAt()) + self::RETENTION_SECONDS;
    }

    public function orderPersisted(AttemptToken $token, DateTimeImmutable $checkedAt): bool
    {
        return SessionWriteLock::run($this->session, function () use ($token, $checkedAt): bool {
            $attempts = $this->current($checkedAt->getTimestamp());
            return BrowserAttempt::fromArray($token, $attempts[$token->hash()] ?? null)->orderPersisted();
        });
    }

    public function markOrderPersisted(AttemptToken $token, AttemptBinding $binding, DateTimeImmutable $now): void
    {
        SessionWriteLock::run($this->session, function () use ($token, $binding, $now): void {
            $attempts = $this->current($now->getTimestamp());
            $hash = $token->hash();
            $attempt = BrowserAttempt::fromArray($token, $attempts[$hash] ?? null);
            $binding->assertMatches(AttemptBinding::fromBrowserAttempt($attempt));

            // Update only the winning action. Recovery must never restart its browser retention period.
            $attempts[$hash]['orderPersisted'] = true;
            $this->write($attempts);
        });
    }

    /** @return iterable<BrowserAttempt> */
    public function recoveryCandidates(BrowserAttempt $attempt, DateTimeImmutable $checkedAt): iterable
    {
        if ($attempt->boundAt() !== null) {
            return [$attempt];
        }

        if ($attempt->context()->checkoutSource() === CheckoutSource::Direct) {
            return [];
        }

        // Snapshot browser state under the lock and let the caller inspect Orders after release.
        $attempts = SessionWriteLock::run($this->session, fn(): array => $this->current($checkedAt->getTimestamp()));

        return $this->matchingCartAttempts($attempts, $attempt);
    }

    /** @return list<string> Accepted Order Page UUIDs bound to this exact Cart state. */
    public function acceptedOrderPageUuidsForCart(
        CartSnapshot $cart,
        DateTimeImmutable $checkedAt,
    ): array {
        return SessionWriteLock::run($this->session, function () use ($cart, $checkedAt): array {
            $pageUuids = [];

            foreach ($this->current($checkedAt->getTimestamp()) as $data) {
                $pageUuid = $data['pageUuid'] ?? null;

                if (is_string($pageUuid) === false) {
                    continue;
                }

                try {
                    $context = BrowserAttempt::boundContextFromArray($pageUuid, $data);
                } catch (Throwable) {
                    continue;
                }

                if ($context->checkoutSource() !== CheckoutSource::Cart) {
                    continue;
                }

                if ($context->cartId() !== $cart->id()) {
                    continue;
                }

                if ($context->cartRevision() !== $cart->revision()) {
                    continue;
                }

                $pageUuids[] = $pageUuid;
            }

            return $pageUuids;
        });
    }

    public function findBoundContextForOrder(
        string $pageUuid,
        string $tokenHash,
        string $bindingFingerprint,
        ?string $userUuid,
        ?string $guestReference,
        DateTimeImmutable $checkedAt,
    ): ?BrowserAttemptContext {
        try {
            OrderData::uuid($pageUuid);
        } catch (Throwable) {
            return null;
        }

        return SessionWriteLock::run($this->session, function () use ($pageUuid, $tokenHash, $bindingFingerprint, $userUuid, $guestReference, $checkedAt): ?BrowserAttemptContext {
            foreach ($this->current($checkedAt->getTimestamp()) as $hash => $data) {
                if (($data['pageUuid'] ?? null) !== $pageUuid) {
                    continue;
                }

                $storedBindingFingerprint = $data['bindingFingerprint'] ?? null;

                if (
                    hash_equals($tokenHash, $hash) === false
                    || is_string($storedBindingFingerprint) === false
                    || hash_equals($bindingFingerprint, $storedBindingFingerprint) === false
                ) {
                    return null;
                }

                try {
                    $context = BrowserAttempt::boundContextFromArray($pageUuid, $data);
                } catch (Throwable) {
                    return null;
                }

                return $context->matchesActor($userUuid, $guestReference) ? $context : null;
            }

            return null;
        });
    }

    public function findAcceptedAttemptForOrder(
        string $pageUuid,
        BrowserAttemptContext $context,
        DateTimeImmutable $checkedAt,
    ): ?BrowserAttempt {
        try {
            OrderData::uuid($pageUuid);
        } catch (Throwable) {
            return null;
        }

        return SessionWriteLock::run($this->session, function () use ($pageUuid, $context, $checkedAt): ?BrowserAttempt {
            foreach ($this->current($checkedAt->getTimestamp()) as $hash => $data) {
                if (($data['pageUuid'] ?? null) !== $pageUuid) {
                    continue;
                }

                try {
                    $acceptedInput = CheckoutSubmissionInput::fromSessionData($data['acceptedInput'] ?? null);
                    $attempt = BrowserAttempt::fromArray($acceptedInput->attemptToken(), $data);
                    $attempt->context()->assertMatches($context);
                } catch (Throwable) {
                    return null;
                }

                if (hash_equals($hash, $attempt->token()->hash()) === false) {
                    return null;
                }

                return $attempt;
            }

            return null;
        });
    }

    /** @param list<string> $nonBlockingOrderPageUuids */
    private function access(
        AttemptToken $token,
        BrowserAttemptContext $context,
        DateTimeImmutable $checkedAt,
        ?AttemptBinding $binding = null,
        ?CheckoutSubmissionInput $acceptedInput = null,
        array $nonBlockingOrderPageUuids = [],
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use ($token, $context, $checkedAt, $binding, $acceptedInput, $nonBlockingOrderPageUuids): BrowserAttempt {
            $attempts = $this->current($checkedAt->getTimestamp());
            $attempt = BrowserAttempt::fromArray($token, $attempts[$token->hash()] ?? null);
            $attempt->context()->assertMatches($context);

            if ($binding !== null) {
                if ($acceptedInput === null) {
                    throw new \LogicException('Binding a browser attempt requires accepted input.');
                }

                foreach ($this->matchingCartAttempts($attempts, $attempt, $nonBlockingOrderPageUuids) as $cartWinner) {
                    return $cartWinner->bind($binding, $acceptedInput, $checkedAt->getTimestamp());
                }

                $attempt = $attempt->bind($binding, $acceptedInput, $checkedAt->getTimestamp());
                $attempts[$token->hash()] = $attempt->toArray();
                $this->write($attempts);
            }

            return $attempt;
        });
    }

    /**
     * Recovery and the locked binding recheck must select the same Cart winner.
     *
     * @param array<string, array<string, mixed>> $attempts
     * @param list<string> $nonBlockingOrderPageUuids
     * @return iterable<BrowserAttempt>
     */
    private function matchingCartAttempts(
        array $attempts,
        BrowserAttempt $attempt,
        array $nonBlockingOrderPageUuids = [],
    ): iterable {
        $context = $attempt->context();

        // An accepted token stays with its own Order even if the Cart has older, closed attempts.
        if ($attempt->boundAt() !== null || $context->checkoutSource() !== CheckoutSource::Cart) {
            return;
        }

        foreach ($attempts as $hash => $data) {
            if (($data['boundAt'] ?? null) === null) {
                continue;
            }

            $pageUuid = $data['pageUuid'] ?? null;

            if (is_string($pageUuid) === false || in_array($pageUuid, $nonBlockingOrderPageUuids, true)) {
                continue;
            }

            try {
                BrowserAttempt::boundContextFromArray($pageUuid, $data)->assertMatches($context);
            } catch (Throwable) {
                continue;
            }

            $winnerInput = CheckoutSubmissionInput::fromSessionData($data['acceptedInput'] ?? null);
            $winner = BrowserAttempt::fromArray($winnerInput->attemptToken(), $data);

            if (hash_equals($hash, $winner->token()->hash()) === false) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
            }

            yield $winner;
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function current(int $checkedAt): array
    {
        $payload = $this->session->data()->get(self::KEY);
        $attempts = [];

        if (is_array($payload) && ($payload['schema'] ?? null) === self::SCHEMA_VERSION && is_array($payload['attempts'] ?? null)) {
            foreach ($payload['attempts'] as $hash => $data) {
                if (is_string($hash) === false || is_array($data) === false) {
                    continue;
                }

                $issuedAt = $data['issuedAt'] ?? null;
                $boundAt = $data['boundAt'] ?? null;

                if (is_int($issuedAt) === false || $issuedAt < 0) {
                    continue;
                }

                if ($boundAt !== null && (is_int($boundAt) === false || $boundAt < $issuedAt)) {
                    continue;
                }

                // Retain accepted action state from first binding rather than form rendering.
                // This browser retention is independent of the creator's retry deadline and native session expiry;
                // duplicates cannot renew it because the first binding time is immutable.
                // Another request may commit after this request captured checkedAt but before it acquired the lock.
                // A newer stored timestamp is not corruption and must not cause pruning.
                if ($checkedAt - ($boundAt ?? $issuedAt) >= self::RETENTION_SECONDS) {
                    continue;
                }

                /** @var array<string, mixed> $data */
                $attempts[$hash] = $data;
            }
        }

        // Pruning affects only this plugin key, including when lookup is rejected.
        $this->write($attempts);

        return $attempts;
    }

    /** @param array<string, array<string, mixed>> $attempts */
    private function write(array $attempts): void
    {
        $this->session->data()->set(self::KEY, [
            'schema' => self::SCHEMA_VERSION,
            'attempts' => $attempts,
        ]);
    }
}
