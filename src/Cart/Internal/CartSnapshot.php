<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;

/**
 * Immutable cart input state; presentation and session serialization are separate concerns.
 *
 * @internal
 */
final readonly class CartSnapshot
{
    private const INVALID_SNAPSHOT_MESSAGE = 'Invalid cart snapshot.';

    /** @var list<CartEntry> */
    private array $entries;
    private int $totalQuantity;

    /** @param array<array-key, CartEntry> $entries */
    public function __construct(
        private string $id,
        private string $revision,
        array $entries,
        private int $createdAt,
        private int $updatedAt,
        private ?string $shippingCountry = null,
    ) {
        ProductData::identifier($id);
        ProductData::identifier($revision);

        if (array_is_list($entries) === false || count($entries) > ProductRequestNormalizer::MAX_ENTRIES) {
            throw new InvalidArgumentException(self::INVALID_SNAPSHOT_MESSAGE);
        }

        if ($createdAt < 0 || $updatedAt < $createdAt) {
            throw new InvalidArgumentException(self::INVALID_SNAPSHOT_MESSAGE);
        }

        // Persisted cart state stays provider-independent.
        // Public input boundaries apply Stripe's narrower supported-country policy.
        if ($shippingCountry !== null && preg_match('/\A[A-Z]{2}\z/D', $shippingCountry) !== 1) {
            throw new InvalidArgumentException(self::INVALID_SNAPSHOT_MESSAGE);
        }

        $seen = [];
        $totalQuantity = 0;

        foreach ($entries as $entry) {
            foreach ($seen as $previous) {
                if ($entry->id() === $previous->id() || ProductRequestData::sameItem($entry->request(), $previous->request())) {
                    throw new InvalidArgumentException('Duplicate cart entry.');
                }
            }

            // Keep totalQuantity() representable even when no prices can resolve.
            $totalQuantity = $totalQuantity === 0
                ? $entry->request()->quantity()
                : ProductRequestData::addQuantities($totalQuantity, $entry->request()->quantity());
            $seen[] = $entry;
        }

        $this->entries = $entries;
        $this->totalQuantity = $totalQuantity;
    }

    public function id(): string
    {
        return $this->id;
    }

    public function revision(): string
    {
        return $this->revision;
    }

    /** @return list<CartEntry> */
    public function entries(): array
    {
        return $this->entries;
    }

    public function totalQuantity(): int
    {
        return $this->totalQuantity;
    }

    public function createdAt(): int
    {
        return $this->createdAt;
    }

    public function updatedAt(): int
    {
        return $this->updatedAt;
    }

    public function shippingCountry(): ?string
    {
        return $this->shippingCountry;
    }
}
