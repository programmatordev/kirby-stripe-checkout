<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/** @internal The same merged customer choices drive retry matching, purchase hooks and pricing. */
final readonly class DirectSelection
{
    /** @var non-empty-list<ProductRequest> */
    public array $items;

    /** @param non-empty-list<ProductRequest> $items */
    public function __construct(array $items, public ?string $shippingCountry = null)
    {
        $merged = [];
        $totalQuantity = 0;

        foreach ($items as $item) {
            // As in CartSnapshot, the total must fit in an integer even when every line is distinct.
            $totalQuantity = $totalQuantity === 0
                ? $item->quantity()
                : ProductRequestData::addQuantities($totalQuantity, $item->quantity());

            foreach ($merged as $index => $existing) {
                if (ProductRequestData::sameItem($existing, $item)) {
                    // Keep the first occurrence in place because line order is part of Direct submission identity.
                    $merged[$index] = ProductRequestNormalizer::merge($existing, $item);
                    continue 2;
                }
            }

            $merged[] = $item;
        }

        $this->items = $merged;
    }

    public function fingerprint(): string
    {
        // A repeat submission must be recognizable even if the catalogue or purchase hooks have changed.
        return hash('sha256', json_encode([
            'items' => array_map(ProductRequestData::toArray(...), $this->items),
            'shippingCountry' => $this->shippingCountry,
        ], JSON_THROW_ON_ERROR));
    }
}
