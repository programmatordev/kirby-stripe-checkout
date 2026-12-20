<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/**
 * Shares reference normalization and checked merging between cart and buy-now input.
 * Cart mutations check the resulting quantity before saving the canonical request.
 * Direct Checkout runs purchase hooks once all aliases have been merged.
 *
 * @internal
 */
final class ProductRequestNormalizer
{
    public const MAX_ENTRIES = 100;

    /**
     * @param Closure(string): Product $resolveProduct
     * @param null|Closure(PurchaseItem): void $acceptCartPurchase
     */
    public function __construct(
        private readonly Closure $resolveProduct,
        private readonly ?Closure $acceptCartPurchase = null,
    ) {}

    public function resolveProduct(string $reference): Product
    {
        return ($this->resolveProduct)($reference);
    }

    public function canonicalRequest(Product $product, ProductRequest $request): ProductRequest
    {
        if ($product->reference() === $request->reference()) {
            return $request;
        }

        return new ProductRequest($product->reference(), $request->quantity(), $request->selectedOptions());
    }

    public function acceptCartRequest(Product $product, ProductRequest $request): ProductRequest
    {
        $purchaseItem = PurchaseItem::select($product, $request);

        if ($this->acceptCartPurchase !== null) {
            ($this->acceptCartPurchase)($purchaseItem);
        }

        return $request;
    }

    public function merge(ProductRequest $existing, ProductRequest $incoming): ProductRequest
    {
        return new ProductRequest(
            reference: $existing->reference(),
            quantity: ProductRequestData::addQuantities($existing->quantity(), $incoming->quantity()),
            selectedOptions: $existing->selectedOptions(),
        );
    }

    public function withQuantity(ProductRequest $existing, int $quantity): ProductRequest
    {
        $product = $this->resolveProduct($existing->reference());

        if ($product->reference() !== $existing->reference()) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        return $this->acceptCartRequest($product, new ProductRequest($existing->reference(), $quantity, $existing->selectedOptions()));
    }

    /** @return non-empty-list<PurchaseItem> */
    public function normalizeDirectInput(mixed $items): array
    {
        return $this->normalizeDirectRequests(ProductRequestData::parseList($items));
    }

    /**
     * @param non-empty-list<ProductRequest> $requests Parsed at the owning input boundary.
     * @return non-empty-list<PurchaseItem>
     */
    public function normalizeDirectRequests(array $requests): array
    {
        $products = [];
        $canonicalRequests = [];
        $totalQuantity = 0;

        foreach ($requests as $request) {
            $totalQuantity = $totalQuantity === 0
                ? $request->quantity()
                : ProductRequestData::addQuantities($totalQuantity, $request->quantity());

            $product = $products[$request->reference()] ??= $this->resolveProduct($request->reference());
            $products[$product->reference()] ??= $product;
            $request = $this->canonicalRequest($product, $request);

            foreach ($canonicalRequests as $index => $existing) {
                if (ProductRequestData::sameItem($existing, $request)) {
                    $canonicalRequests[$index] = $this->merge($existing, $request);
                    continue 2;
                }
            }

            $canonicalRequests[] = $request;
        }

        // Aliases share catalogue facts. Only the combined quantity reaches purchase hooks.
        return array_map(
            static fn(ProductRequest $request): PurchaseItem => PurchaseItem::select($products[$request->reference()], $request),
            $canonicalRequests,
        );
    }
}
