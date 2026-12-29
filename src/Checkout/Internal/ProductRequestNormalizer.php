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
     * @param null|Closure(PurchaseItem): void $acceptCartPurchaseItem
     */
    public function __construct(
        private readonly Closure $resolveProduct,
        private readonly ?Closure $acceptCartPurchaseItem = null,
    ) {}

    public function resolveProduct(string $reference): Product
    {
        return ($this->resolveProduct)($reference);
    }

    public function canonicalRequest(Product $product, ProductRequest $productRequest): ProductRequest
    {
        if ($product->reference() === $productRequest->reference()) {
            return $productRequest;
        }

        return new ProductRequest($product->reference(), $productRequest->quantity(), $productRequest->selectedOptions());
    }

    public function acceptCartRequest(Product $product, ProductRequest $productRequest, bool $fromSavedCart = false): ProductRequest
    {
        $purchaseItem = PurchaseItem::select($product, $productRequest, $fromSavedCart);

        if ($this->acceptCartPurchaseItem !== null) {
            ($this->acceptCartPurchaseItem)($purchaseItem);
        }

        return $productRequest;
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

        $productRequest = new ProductRequest($existing->reference(), $quantity, $existing->selectedOptions());

        return $this->acceptCartRequest($product, $productRequest, fromSavedCart: true);
    }
}
