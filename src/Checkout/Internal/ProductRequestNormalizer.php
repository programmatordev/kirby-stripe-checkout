<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/**
 * Resolves Cart selections and shares checked quantity merging with Direct Checkout.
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

    public function acceptCartRequest(Product $product, ProductRequest $request, bool $fromSavedCart = false): ProductRequest
    {
        $purchaseItem = PurchaseItem::select($product, $request, $fromSavedCart);

        if ($this->acceptCartPurchase !== null) {
            ($this->acceptCartPurchase)($purchaseItem);
        }

        return $request;
    }

    public static function merge(ProductRequest $existing, ProductRequest $incoming): ProductRequest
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

        $request = new ProductRequest($existing->reference(), $quantity, $existing->selectedOptions());

        return $this->acceptCartRequest($product, $request, fromSavedCart: true);
    }
}
