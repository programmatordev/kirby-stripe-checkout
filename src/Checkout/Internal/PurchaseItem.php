<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductPriceSourceMismatchException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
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

    /** @param list<string> $imageUrls */
    private function __construct(
        public Product $product,
        public ProductRequest $request,
        public ?ProductVariant $variant,
        public Price|StripePriceReference $price,
        public bool $requiresShipping,
        public ?TaxCode $taxCode,
        public array $imageUrls,
    ) {}

    public static function select(Product $product, ProductRequest $request, bool $fromSavedCart = false): self
    {
        if ($product->reference() !== $request->reference()) {
            // A saved Cart line was canonical when accepted. A mismatch now means the catalogue changed.
            throw $fromSavedCart
                ? new InvalidProductException(ProductErrorCode::RESOLVER_CHANGED_REQUEST)
                : new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        $variant = $product->variantForPurchase($request->selectedOptions());

        // Variant values already include inheritance. A missing effective value cannot fall back to the base again.
        $selection = $variant ?? $product;

        return new self(
            product: $product,
            request: $request,
            variant: $variant,
            price: $selection->sourcePrice() ?? throw new InvalidProductException(ProductErrorCode::PRICE_MISSING),
            requiresShipping: $selection->requiresShipping() ?? throw new InvalidProductException(ProductErrorCode::SHIPPING_MISSING),
            taxCode: $selection->taxCode(),
            imageUrls: self::eligibleImageUrls($product),
        );
    }

    /**
     * Freeze the eligible URLs before purchase hooks run or a Cart mutation is saved.
     *
     * @return list<string>
     */
    private static function eligibleImageUrls(Product $product): array
    {
        try {
            $imageUrls = [];

            foreach ($product->images() as $image) {
                $url = $image->url();

                if (!str_starts_with($url, 'https://') && !str_starts_with($url, 'http://')) {
                    continue;
                }

                $imageUrls[$url] = true;

                if (count($imageUrls) === ProductData::MAX_CHECKOUT_IMAGES) {
                    break;
                }
            }
        } catch (ProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::RESOLVER_FAILED, $error);
        }

        return ProductData::imageUrls(array_keys($imageUrls));
    }

    /** @return list<SelectedOption> */
    public function options(): array
    {
        $options = [];

        // Requests sort IDs for matching. Preserve the catalogue's display order for Cart and Order labels.
        foreach ($this->product->options() as $option) {
            $valueId = $this->request->selectedOptions()[$option->id()];

            foreach ($option->values() as $value) {
                if ($value->id() === $valueId) {
                    $options[] = new SelectedOption($option->id(), $option->name(), $valueId, $value->name());
                    break;
                }
            }
        }

        return $options;
    }

    public function applyHooks(ProductResolutionContext $context): self
    {
        $kirby = $context->site()->kirby();
        $arguments = [
            'product' => $this->product,
            'variant' => $this->variant,
            'request' => $this->request,
            'context' => $context,
        ];
        $price = $this->price instanceof Price ? $this->price->price() : $this->price;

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

        $purchasePrice = self::normalizePurchasePrice($this->price, $price);

        if ($purchasePrice === $this->price) {
            return $this;
        }

        return new self(
            product: $this->product,
            request: $this->request,
            variant: $this->variant,
            price: $purchasePrice,
            requiresShipping: $this->requiresShipping,
            taxCode: $this->taxCode,
            imageUrls: $this->imageUrls,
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
