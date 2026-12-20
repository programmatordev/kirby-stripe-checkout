<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductPriceSourceMismatchException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use Throwable;

/**
 * An accepted selection and its unit price before provider lookup and subtotal calculation.
 * A Cart can still store and edit this selection if its subtotal overflows.
 *
 * @internal
 */
final readonly class PurchaseItem
{
    private const VALIDATE = 'programmatordev.stripe-checkout.purchase.validate';
    private const PRICE = 'programmatordev.stripe-checkout.purchase.price';

    private function __construct(
        public Product $product,
        public ProductRequest $request,
        public ?ProductVariant $variant,
        public Price|StripePriceReference $price,
    ) {}

    public static function resolve(Product $product, ProductResolutionContext $context): self
    {
        $request = $product->request();
        $sourcePrice = $product->price();
        // The resolver has already rejected disabled combinations and applied the selected variant's overrides.
        $variant = $product->variantId() === null ? null : new ProductVariant(
            id: $product->variantId(),
            selectedOptions: $request->selectedOptions(),
            enabled: true,
            sourcePrice: $sourcePrice,
            requiresShipping: $product->requiresShipping(),
            sku: $product->sku(),
            taxCode: $product->taxCode(),
        );
        $kirby = $context->site()->kirby();
        $arguments = [
            'product' => $product,
            'variant' => $variant,
            'request' => $request,
            'context' => $context,
        ];
        $price = $sourcePrice instanceof Price ? $sourcePrice->price() : $sourcePrice;

        try {
            // A rejection stops later validation hooks and prevents pricing.
            $kirby->trigger(self::VALIDATE, $arguments);

            // Kirby passes each price directly to the next hook and keeps the previous value on null.
            // We normalize the final price after all hooks have run.
            $price = $kirby->apply(self::PRICE, ['price' => $price, ...$arguments], 'price');
        } catch (ProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::PURCHASE_HOOK_FAILED, $error);
        }

        return new self(
            product: $product,
            request: $request,
            variant: $variant,
            price: self::normalizePurchasePrice($sourcePrice, $price),
        );
    }

    public function matches(ProductRequest $request): bool
    {
        return $this->request->quantity() === $request->quantity()
            && ProductRequestData::sameItem($this->request, $request);
    }

    private static function normalizePurchasePrice(Price|StripePriceReference $sourcePrice, mixed $price): Price|StripePriceReference
    {
        if ($price instanceof Money === false && $price instanceof StripePriceReference === false) {
            throw new InvalidProductException(ProductErrorCode::PRICE_INVALID);
        }

        if ($price instanceof StripePriceReference && $sourcePrice instanceof StripePriceReference) {
            return $price;
        }

        if ($price instanceof Money === false || $sourcePrice instanceof Price === false) {
            throw new ProductPriceSourceMismatchException();
        }

        if ($price === $sourcePrice->price()) {
            return $sourcePrice;
        }

        if ($price->getCurrency()->getCurrencyCode() !== $sourcePrice->price()->getCurrency()->getCurrencyCode()) {
            throw new InvalidProductException(ProductErrorCode::CURRENCY_MISMATCH);
        }

        return new Price($price);
    }
}
