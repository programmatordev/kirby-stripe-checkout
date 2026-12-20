<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Closure;
use InvalidArgumentException;
use Kirby\Session\Session;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Kirby\SessionWriteLock;
use Throwable;

/**
 * Stores only the plugin's cart input payload in an ordinary Kirby session.
 *
 * @internal
 */
final class KirbySessionCartStore implements CartStoreInterface
{
    public const KEY = 'programmatordev.stripe-checkout.cart';

    private const SCHEMA_VERSION = 1;

    private const INVALID_PAYLOAD_MESSAGE = 'Invalid cart payload.';

    /** @var Closure(string): void */
    private readonly Closure $diagnostic;

    /**
     * @param Closure(): string $newId The configured Kirby UUID generator.
     * @param (Closure(string): void)|null $diagnostic Receives safe codes, never payloads.
     */
    public function __construct(
        private readonly Session $session,
        private readonly Closure $newId,
        ?Closure $diagnostic = null,
    ) {
        $this->diagnostic = $diagnostic ?? static function (string $code): void {
            error_log('[Stripe Checkout] ' . $code);
        };
    }

    public function read(): CartSnapshot
    {
        // A read can initialize or repair the payload, so it also needs the session lock.
        return SessionWriteLock::run($this->session, $this->current(...));
    }

    public function mutate(Closure $mutation): CartSnapshot
    {
        return SessionWriteLock::run($this->session, function () use ($mutation): CartSnapshot {
            // Initialization or repair can persist even if the mutation rejects the proposed change.
            $current = $this->current();
            $next = $mutation($current);

            // A product resolver can change this cart within the same locked session.
            // Preserve that change and return the latest cart through the usual conflict response.
            $payload = $this->session->data()->get(self::KEY);

            if (is_array($payload) === false || ($payload['revision'] ?? null) !== $current->revision()) {
                throw new CartMutationException(CartErrorCode::REVISION_CONFLICT, $this->current());
            }

            if ($next !== $current) {
                $this->session->data()->set(self::KEY, $this->encode($next));
            }

            return $next;
        });
    }

    private function current(): CartSnapshot
    {
        $payload = $this->session->data()->get(self::KEY);

        if ($payload !== null) {
            try {
                return $this->decode($payload);
            } catch (Throwable) {
                // A diagnostic must neither reveal the damaged data nor prevent recovery.
                try {
                    ($this->diagnostic)(CartErrorCode::SESSION_RESET);
                } catch (Throwable) {
                }
            }
        }

        $now = time();
        $empty = new CartSnapshot(($this->newId)(), bin2hex(random_bytes(16)), [], $now, $now);
        $this->session->data()->set(self::KEY, $this->encode($empty));

        return $empty;
    }

    // Validate stored selections without resolving products:
    // a deleted product or provider outage must not be mistaken for corruption and erase the cart.
    private function decode(mixed $payload): CartSnapshot
    {
        if (is_array($payload) === false) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        if (array_diff(array_keys($payload), ['schema', 'id', 'revision', 'createdAt', 'updatedAt', 'shippingCountry', 'entries']) !== []) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        // Unsupported versions use current()'s cart-only recovery; stored carts are not migrated.
        if (($payload['schema'] ?? null) !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        if (
            is_string($payload['id'] ?? null) === false
            || is_string($payload['revision'] ?? null) === false
        ) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        if (
            is_int($payload['createdAt'] ?? null) === false
            || is_int($payload['updatedAt'] ?? null) === false
        ) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        // Null records an unselected country; a missing key is incompatible with the stored schema.
        if (
            array_key_exists('shippingCountry', $payload) === false
            || ($payload['shippingCountry'] !== null && is_string($payload['shippingCountry']) === false)
        ) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        if (
            is_array($payload['entries'] ?? null) === false
            || array_is_list($payload['entries']) === false
            || count($payload['entries']) > ProductRequestNormalizer::MAX_ENTRIES
        ) {
            throw new InvalidArgumentException(self::INVALID_PAYLOAD_MESSAGE);
        }

        $entries = [];

        foreach ($payload['entries'] as $entry) {
            if (
                is_array($entry) === false
                || array_diff(array_keys($entry), ['id', 'request']) !== []
                || is_string($entry['id'] ?? null) === false
            ) {
                throw new InvalidArgumentException('Invalid cart entry.');
            }

            // The shared parser rejects a missing request; only its optional quantity/options members may use defaults.
            $entries[] = new CartEntry($entry['id'], ProductRequestData::parse($entry['request'] ?? null));
        }

        // Shape checks belong to decoding; the snapshot enforces value and collection invariants.
        return new CartSnapshot(
            $payload['id'],
            $payload['revision'],
            $entries,
            $payload['createdAt'],
            $payload['updatedAt'],
            $payload['shippingCountry'],
        );
    }

    /** @return array<string, mixed> */
    private function encode(CartSnapshot $snapshot): array
    {
        return [
            'schema' => self::SCHEMA_VERSION,
            'id' => $snapshot->id(),
            'revision' => $snapshot->revision(),
            'createdAt' => $snapshot->createdAt(),
            'updatedAt' => $snapshot->updatedAt(),
            'shippingCountry' => $snapshot->shippingCountry(),
            'entries' => array_map(static fn(CartEntry $entry): array => [
                'id' => $entry->id(),
                'request' => ProductRequestData::toArray($entry->request()),
            ], $snapshot->entries()),
        ];
    }
}
