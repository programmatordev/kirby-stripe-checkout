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
            $attempts = $this->makeRoom($this->current($issuedAt->getTimestamp()));
            $attempt = $this->newAttempt($context, $initiatingUrl, $issuedAt);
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
        return SessionWriteLock::run($this->session, function () use ($token, $context, $checkedAt): BrowserAttempt {
            $attempts = $this->current($checkedAt->getTimestamp());
            return $this->requireAttempt($attempts, $token, $context);
        });
    }

    public function bind(
        CheckoutSubmissionInput $input,
        BrowserAttemptContext $context,
        DateTimeImmutable $boundAt,
        AttemptBinding $binding,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use ($input, $context, $boundAt, $binding): BrowserAttempt {
            $attempts = $this->current($boundAt->getTimestamp());
            $attempt = $this->requireAttempt($attempts, $input->attemptToken(), $context);

            $boundAttempt = $attempt->bind($binding, $input, $boundAt->getTimestamp());

            if ($boundAttempt !== $attempt) {
                $attempts[$boundAttempt->token()->hash()] = $boundAttempt->toArray();
                $this->write($attempts);
            }

            return $boundAttempt;
        });
    }

    public function loadDirect(
        CheckoutSubmissionInput $input,
        BrowserAttemptContext $context,
        DateTimeImmutable $checkedAt,
    ): BrowserAttempt {
        return SessionWriteLock::run($this->session, function () use ($input, $context, $checkedAt): BrowserAttempt {
            $attempts = $this->current($checkedAt->getTimestamp());
            $token = $input->attemptToken();
            $original = $this->requireAttempt($attempts, $token, $context);
            $directChanges = $this->directChanges($attempts, $token);

            // Only edits accepted through this form can be recovered here.
            // Identical choices on another form represent an independent purchase.
            if ($directChanges === []) {
                return $original;
            }

            $directFingerprint = $input->directSelection()->fingerprint();
            return $this->findDirectChange($attempts, $directChanges, $directFingerprint, $context) ?? $original;
        });
    }

    public function bindDirectChange(
        CheckoutSubmissionInput $input,
        BrowserAttemptContext $context,
        DateTimeImmutable $boundAt,
        AttemptBinding $binding,
    ): BrowserAttempt {
        $directFingerprint = $input->directSelection()->fingerprint();

        return SessionWriteLock::run($this->session, function () use ($input, $context, $boundAt, $binding, $directFingerprint): BrowserAttempt {
            $attempts = $this->current($boundAt->getTimestamp());
            $token = $input->attemptToken();
            $original = $this->requireAttempt($attempts, $token, $context);
            $directChanges = $this->directChanges($attempts, $token);

            // A duplicate may have accepted the same edit while this request was resolving products.
            $attempt = $this->findDirectChange($attempts, $directChanges, $directFingerprint, $context);

            if ($attempt !== null) {
                return $attempt->bind($binding, $input->forAttempt($attempt), $boundAt->getTimestamp());
            }

            $attempts = $this->makeRoom($attempts);
            $attempt = $this->newAttempt($context, $original->initiatingUrl(), $boundAt);
            $boundAttempt = $attempt->bind($binding, $input->forAttempt($attempt), $boundAt->getTimestamp());

            // A lost response leaves the browser with the original form token.
            // Save the edit's token and binding together so a repeat can recover the same Order.
            $directChanges[$directFingerprint] = $boundAttempt->token()->value();
            $attempts[$token->hash()]['directChanges'] = $directChanges;
            $attempts[$boundAttempt->token()->hash()] = $boundAttempt->toArray();
            $this->write($attempts);

            return $boundAttempt;
        });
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

    private function newAttempt(BrowserAttemptContext $context, string $initiatingUrl, DateTimeImmutable $issuedAt): BrowserAttempt
    {
        return new BrowserAttempt(
            token: AttemptToken::generate(),
            context: $context,
            initiatingUrl: $initiatingUrl,
            issuedAt: $issuedAt->getTimestamp(),
        );
    }

    /**
     * @param array<string, array<string, mixed>> $attempts
     * @param array<array-key, mixed> $directChanges
     */
    private function findDirectChange(
        array $attempts,
        array $directChanges,
        string $directFingerprint,
        BrowserAttemptContext $context,
    ): ?BrowserAttempt {
        if (array_key_exists($directFingerprint, $directChanges) === false) {
            return null;
        }

        $changedToken = $directChanges[$directFingerprint];

        if (is_string($changedToken) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return $this->requireAttempt($attempts, new AttemptToken($changedToken), $context);
    }

    /**
     * @param array<string, array<string, mixed>> $attempts
     * @return array<array-key, mixed>
     */
    private function directChanges(array $attempts, AttemptToken $token): array
    {
        $directChanges = $attempts[$token->hash()]['directChanges'] ?? [];

        if (is_array($directChanges) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return $directChanges;
    }

    /** @param array<string, array<string, mixed>> $attempts */
    private function requireAttempt(array $attempts, AttemptToken $token, BrowserAttemptContext $context): BrowserAttempt
    {
        $attempt = BrowserAttempt::fromArray($token, $attempts[$token->hash()] ?? null);
        $attempt->context()->assertMatches($context);
        return $attempt;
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
