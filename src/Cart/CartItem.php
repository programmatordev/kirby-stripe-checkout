<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart;

use Brick\Money\Money;
use Kirby\Cms\File;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;

/** One immutable resolved line; unavailable selections remain removable. */
final readonly class CartItem
{
    /**
     * @internal Constructed from stored selection and current product resolution.
     * @param list<CartError> $errors
     */
    public function __construct(
        private string $id,
        private ProductRequest $request,
        private ?Product $product,
        private ?ProductVariant $variant,
        private ?CheckoutLineItem $lineItem,
        private array $errors = [],
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function request(): ProductRequest
    {
        return $this->request;
    }

    public function quantity(): int
    {
        return $this->request->quantity();
    }

    public function product(): ?Product
    {
        return $this->product;
    }

    /** The selected catalogue variant. Use the Cart item's price() for the unit price after purchase hooks. */
    public function variant(): ?ProductVariant
    {
        return $this->variant;
    }

    public function sku(): ?string
    {
        return $this->lineItem?->sku();
    }

    public function requiresShipping(): ?bool
    {
        return $this->lineItem?->requiresShipping();
    }

    /** Returns the original Kirby image for crops and thumbnails. */
    public function image(): ?File
    {
        return $this->product?->image();
    }

    /**
     * Checkout skips relative URLs, so the first URL can differ from the storefront cover.
     *
     * @return list<string>
     */
    public function imageUrls(): array
    {
        return $this->lineItem?->imageUrls() ?? [];
    }

    /** @return list<SelectedOption> Empty when there are no options or resolution failed. */
    public function options(): array
    {
        return $this->lineItem?->options() ?? [];
    }

    /** Effective price of one selected unit, regardless of Kirby or Stripe source. */
    public function price(): ?Money
    {
        return $this->lineItem?->price();
    }

    /** Includes purchase pricing, before Checkout applies shipping, discounts and tax. */
    public function subtotal(): ?Money
    {
        return $this->lineItem?->subtotal();
    }

    public function hasErrors(): bool
    {
        return $this->errors !== [];
    }

    /** @return list<CartError> */
    public function errors(): array
    {
        return $this->errors;
    }
}
