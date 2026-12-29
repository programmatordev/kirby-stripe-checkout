<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\StripeShippingCountryRegistry;

/**
 * Applies cart mutations against current state inside the store's atomic operation.
 * Removal, shipping-country changes, and clearing deliberately skip product resolution
 * so an unavailable product or provider cannot block those state changes.
 *
 * @internal
 */
final class CartMutator
{
    /** @var Closure(): string */
    private readonly Closure $newRevision;
    /** @var Closure(): int */
    private readonly Closure $clock;

    /**
     * @param Closure(): string $newId Supplied by the Kirby composition layer.
     * @param (Closure(): string)|null $newRevision
     * @param (Closure(): int)|null $clock
     */
    public function __construct(
        private readonly CartStoreInterface $cartStore,
        private readonly Closure $newId,
        ?Closure $newRevision = null,
        ?Closure $clock = null,
    ) {
        $this->newRevision = $newRevision ?? static fn(): string => bin2hex(random_bytes(16));
        $this->clock = $clock ?? time(...);
    }

    public function add(ProductRequest $productRequest, ProductRequestNormalizer $productRequestNormalizer): CartSnapshot
    {
        // Add is relative to the latest quantity, so it needs no caller revision.
        return $this->cartStore->mutate(function (CartSnapshot $current) use ($productRequest, $productRequestNormalizer): CartSnapshot {
            // Resolve aliases before comparing so page IDs and UUIDs can merge into the same line when they identify the same product/options.
            $product = $productRequestNormalizer->resolveProduct($productRequest->reference());
            $productRequest = $productRequestNormalizer->canonicalRequest($product, $productRequest);
            $entries = $current->entries();

            foreach ($entries as $index => $cartEntry) {
                if (ProductRequestData::sameItem($cartEntry->request(), $productRequest)) {
                    $productRequest = ProductRequestNormalizer::merge($cartEntry->request(), $productRequest);
                    $entries[$index] = new CartEntry($cartEntry->id(), $productRequestNormalizer->acceptCartRequest($product, $productRequest));

                    return $this->changed($current, $entries, $current->shippingCountry());
                }
            }

            if (count($entries) >= ProductRequestNormalizer::MAX_ENTRIES) {
                throw new CheckoutInputException(SelectionErrorCode::LINE_LIMIT_EXCEEDED);
            }

            $entries[] = new CartEntry(($this->newId)(), $productRequestNormalizer->acceptCartRequest($product, $productRequest));

            return $this->changed($current, $entries, $current->shippingCountry());
        });
    }

    public function update(
        string $itemId,
        int $quantity,
        string $revision,
        ProductRequestNormalizer $productRequestNormalizer,
    ): CartSnapshot {
        return $this->cartStore->mutate(function (CartSnapshot $current) use (
            $itemId,
            $quantity,
            $revision,
            $productRequestNormalizer,
        ): CartSnapshot {
            $this->requireRevision($current, $revision);

            if ($quantity < 1) {
                throw new CheckoutInputException(SelectionErrorCode::QUANTITY_INVALID);
            }

            $entries = $current->entries();
            $index = $this->itemIndex($current, $itemId);
            $cartEntry = $entries[$index];
            // Even an unchanged quantity must still pass current product rules;
            // a successful no-op then preserves the original snapshot/revision.
            $productRequest = $productRequestNormalizer->withQuantity($cartEntry->request(), $quantity);

            if ($quantity === $cartEntry->request()->quantity()) {
                return $current;
            }

            $entries[$index] = new CartEntry($cartEntry->id(), $productRequest);

            return $this->changed($current, array_values($entries), $current->shippingCountry());
        });
    }

    public function remove(string $itemId, string $revision): CartSnapshot
    {
        return $this->cartStore->mutate(function (CartSnapshot $current) use ($itemId, $revision): CartSnapshot {
            $this->requireRevision($current, $revision);
            $entries = $current->entries();
            unset($entries[$this->itemIndex($current, $itemId)]);

            return $this->changed($current, array_values($entries), $current->shippingCountry());
        });
    }

    public function updateShippingCountry(?string $shippingCountry, string $revision): CartSnapshot
    {
        return $this->cartStore->mutate(function (CartSnapshot $current) use ($shippingCountry, $revision): CartSnapshot {
            $this->requireRevision($current, $revision);

            // Zone membership belongs to quote resolution: a supported country with no matching zone is valid input that resolves as unavailable.
            if ($shippingCountry !== null && (new StripeShippingCountryRegistry())->supports($shippingCountry) === false) {
                throw new CheckoutInputException(ShippingErrorCode::COUNTRY_INVALID);
            }

            if ($shippingCountry === $current->shippingCountry()) {
                return $current;
            }

            return $this->changed($current, $current->entries(), $shippingCountry);
        });
    }

    public function clear(string $revision): CartSnapshot
    {
        return $this->cartStore->mutate(function (CartSnapshot $current) use ($revision): CartSnapshot {
            $this->requireRevision($current, $revision);

            return $current->entries() === [] && $current->shippingCountry() === null
                ? $current
                : $this->changed($current, [], null);
        });
    }

    /** Clears only the exact originating cart; later verified Checkout bindings call this. */
    public function clearIfMatches(string $cartId, string $revision): CartSnapshot
    {
        return $this->cartStore->mutate(function (CartSnapshot $current) use ($cartId, $revision): CartSnapshot {
            if ($current->id() !== $cartId || $current->revision() !== $revision) {
                return $current;
            }

            return $current->entries() === [] && $current->shippingCountry() === null
                ? $current
                : $this->changed($current, [], null);
        });
    }

    private function requireRevision(CartSnapshot $current, string $revision): void
    {
        if ($revision === '') {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        if ($revision !== $current->revision()) {
            throw new CartMutationException(CartErrorCode::REVISION_CONFLICT, $current);
        }
    }

    private function itemIndex(CartSnapshot $current, string $itemId): int
    {
        foreach ($current->entries() as $index => $cartEntry) {
            if ($cartEntry->id() === $itemId) {
                return $index;
            }
        }

        throw new CartMutationException(CartErrorCode::ITEM_NOT_FOUND);
    }

    /** @param list<CartEntry> $entries */
    private function changed(
        CartSnapshot $current,
        array $entries,
        ?string $shippingCountry,
    ): CartSnapshot {
        return new CartSnapshot(
            $current->id(),
            ($this->newRevision)(),
            $entries,
            $current->createdAt(),
            // Clock adjustments must not move the stored update time backwards.
            max($current->updatedAt(), ($this->clock)()),
            $shippingCountry,
        );
    }
}
