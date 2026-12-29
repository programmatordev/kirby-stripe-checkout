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
        BrowserAttemptContext $browserAttemptContext,
        string $initiatingUrl,
        DateTimeImmutable $issuedAt,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use ($browserAttemptContext, $initiatingUrl, $issuedAt): BrowserAttempt {
            $attempts = $this->makeRoom($this->current($issuedAt->getTimestamp()));
            $browserAttempt = new BrowserAttempt(
                attemptToken: AttemptToken::generate(),
                browserAttemptContext: $browserAttemptContext,
                initiatingUrl: $initiatingUrl,
                issuedAt: $issuedAt->getTimestamp(),
            );
            $attempts[$browserAttempt->token()->hash()] = $browserAttempt->toArray();
            $this->write($attempts);

            return $browserAttempt;
        });
    }

    public function loadByToken(
        AttemptToken $attemptToken,
        BrowserAttemptContext $browserAttemptContext,
        DateTimeImmutable $checkedAt,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use (
            $attemptToken,
            $browserAttemptContext,
            $checkedAt,
        ): BrowserAttempt {
            $attempts = $this->current($checkedAt->getTimestamp());
            return $this->requireAttempt($attempts, $attemptToken, $browserAttemptContext);
        });
    }

    public function bindAttempt(
        CheckoutSubmissionInput $checkoutSubmissionInput,
        BrowserAttemptContext $browserAttemptContext,
        DateTimeImmutable $boundAt,
        AttemptBinding $attemptBinding,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use (
            $checkoutSubmissionInput,
            $browserAttemptContext,
            $boundAt,
            $attemptBinding,
        ): BrowserAttempt {
            $attempts = $this->current($boundAt->getTimestamp());
            $browserAttempt = $this->requireAttempt($attempts, $checkoutSubmissionInput->attemptToken(), $browserAttemptContext);
            $boundAttempt = $browserAttempt->bind($attemptBinding, $checkoutSubmissionInput, $boundAt->getTimestamp());

            if ($boundAttempt !== $browserAttempt) {
                $attempts[$boundAttempt->token()->hash()] = $boundAttempt->toArray();
                $this->write($attempts);
            }

            return $boundAttempt;
        });
    }

    public static function retainedUntil(BrowserAttempt $browserAttempt): int
    {
        return ($browserAttempt->boundAt() ?? $browserAttempt->issuedAt()) + self::RETENTION_SECONDS;
    }

    public function orderPersisted(AttemptToken $attemptToken, DateTimeImmutable $checkedAt): bool
    {
        return SessionWriteLock::run($this->session, function () use ($attemptToken, $checkedAt): bool {
            $attempts = $this->current($checkedAt->getTimestamp());
            return BrowserAttempt::fromArray($attempts[$attemptToken->hash()] ?? null, $attemptToken)->orderPersisted();
        });
    }

    public function markOrderPersisted(AttemptToken $attemptToken, AttemptBinding $attemptBinding, DateTimeImmutable $now): void
    {
        SessionWriteLock::run($this->session, function () use ($attemptToken, $attemptBinding, $now): void {
            $attempts = $this->current($now->getTimestamp());
            $hash = $attemptToken->hash();
            $browserAttempt = BrowserAttempt::fromArray($attempts[$hash] ?? null, $attemptToken);
            $attemptBinding->assertMatches(AttemptBinding::fromBrowserAttempt($browserAttempt));

            // Recording persistence must never restart the browser retention period.
            $attempts[$hash]['orderPersisted'] = true;
            $this->write($attempts);
        });
    }

    /**
     * Deferred clearing checks every Order for this Cart revision because any one of them can complete it.
     * Recovery always uses the submitted token to identify a single Order.
     *
     * @return list<string>
     */
    public function acceptedOrderPageUuidsForCart(
        CartSnapshot $cartSnapshot,
        DateTimeImmutable $checkedAt,
    ): array {
        return SessionWriteLock::run($this->session, function () use ($cartSnapshot, $checkedAt): array {
            $pageUuids = [];

            foreach ($this->current($checkedAt->getTimestamp()) as $data) {
                $pageUuid = $data['pageUuid'] ?? null;

                if (is_string($pageUuid) === false) {
                    continue;
                }

                try {
                    $browserAttemptContext = BrowserAttempt::boundContextFromArray($pageUuid, $data);
                } catch (Throwable) {
                    continue;
                }

                if ($browserAttemptContext->checkoutSource() !== CheckoutSource::Cart) {
                    continue;
                }

                if ($browserAttemptContext->cartId() !== $cartSnapshot->id()) {
                    continue;
                }

                if ($browserAttemptContext->cartRevision() !== $cartSnapshot->revision()) {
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
            $data = $this->current($checkedAt->getTimestamp())[$tokenHash] ?? null;
            $storedBindingFingerprint = $data['bindingFingerprint'] ?? null;

            if (is_string($storedBindingFingerprint) === false || hash_equals($bindingFingerprint, $storedBindingFingerprint) === false) {
                return null;
            }

            try {
                $browserAttemptContext = BrowserAttempt::boundContextFromArray($pageUuid, $data);
            } catch (Throwable) {
                return null;
            }

            return $browserAttemptContext->matchesActor($userUuid, $guestReference) ? $browserAttemptContext : null;
        });
    }

    public function findAcceptedAttemptForOrder(
        string $pageUuid,
        BrowserAttemptContext $browserAttemptContext,
        DateTimeImmutable $checkedAt,
    ): ?BrowserAttempt {
        try {
            OrderData::uuid($pageUuid);
        } catch (Throwable) {
            return null;
        }

        return SessionWriteLock::run($this->session, function () use ($pageUuid, $browserAttemptContext, $checkedAt): ?BrowserAttempt {
            foreach ($this->current($checkedAt->getTimestamp()) as $hash => $data) {
                if (($data['pageUuid'] ?? null) !== $pageUuid) {
                    continue;
                }

                try {
                    $browserAttempt = BrowserAttempt::fromArray($data);
                    $browserAttempt->context()->assertMatches($browserAttemptContext);
                } catch (Throwable) {
                    return null;
                }

                if (hash_equals($hash, $browserAttempt->token()->hash()) === false) {
                    return null;
                }

                return $browserAttempt;
            }

            return null;
        });
    }

    /**
     * Retire the oldest unused form without evicting an accepted purchase.
     *
     * @param array<string, array<string, mixed>> $attempts
     * @return array<string, array<string, mixed>>
     */
    private function makeRoom(array $attempts): array
    {
        if (count($attempts) < self::MAX_ATTEMPTS) {
            return $attempts;
        }

        foreach ($attempts as $hash => $data) {
            if (($data['boundAt'] ?? null) === null) {
                unset($attempts[$hash]);
                return $attempts;
            }
        }

        throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED);
    }

    /** @param array<string, array<string, mixed>> $attempts */
    private function requireAttempt(
        array $attempts,
        AttemptToken $attemptToken,
        BrowserAttemptContext $browserAttemptContext,
    ): BrowserAttempt {
        $browserAttempt = BrowserAttempt::fromArray($attempts[$attemptToken->hash()] ?? null, $attemptToken);
        $browserAttempt->context()->assertMatches($browserAttemptContext);
        return $browserAttempt;
    }

    /** @return array<string, array<string, mixed>> */
    private function current(int $checkedAt): array
    {
        $payload = $this->session->data()->get(self::KEY);

        if ($payload === null) {
            return [];
        }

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

            // Pruning only drops entries. Equal counts mean every stored attempt is unchanged.
            if (count($attempts) === count($payload['attempts'])) {
                return $attempts;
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
