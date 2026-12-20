<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Brick\Money\Money;
use Closure;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductPriceSourceMismatchException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;

/** @internal */
trait HasProductPrice
{
    private Price|KirbyPriceInput|StripePriceReference|null $sourcePrice;

    /** @var null|Closure(StripePriceReference): StripePrice */
    private ?Closure $stripePriceResolver = null;

    /** @internal Keep unconverted Page amounts out of the constructors used by custom resolvers. */
    public function withPagePrice(KirbyPriceInput|StripePriceReference|null $price): self
    {
        $copy = clone $this;
        $copy->sourcePrice = $price;

        return $copy;
    }

    /**
     * A missing Kirby amount returns null. An invalid amount throws here, even if the variant matched successfully.
     */
    public function price(): ?Money
    {
        $price = $this->sourcePrice();

        return $price instanceof Price ? $price->price() : $this->stripePrice()?->price();
    }

    public function stripePrice(): ?StripePrice
    {
        if ($this->sourcePrice instanceof StripePriceReference && $this->stripePriceResolver !== null) {
            return ($this->stripePriceResolver)($this->sourcePrice);
        }

        return null;
    }

    /**
     * Keep the Stripe reference even after displaying a catalogue price.
     * Purchase hooks can replace the reference before Checkout retrieves the current amount.
     *
     * @internal
     */
    public function sourcePrice(): Price|StripePriceReference|null
    {
        return $this->sourcePrice instanceof KirbyPriceInput
            ? $this->sourcePrice->resolve()
            : $this->sourcePrice;
    }

    /** @internal */
    public function validatePriceSource(ProductResolutionContext $context): void
    {
        $price = $this->sourcePrice;

        if ($price === null) {
            return;
        }

        $priceSource = $price instanceof StripePriceReference ? PriceSource::Stripe : PriceSource::Kirby;

        if ($priceSource !== $context->priceSource()) {
            throw new ProductPriceSourceMismatchException();
        }

        if ($price instanceof StripePriceReference) {
            return;
        }

        // Check the catalogue currency without resolving every variant's amount.
        $currency = $price instanceof KirbyPriceInput
            ? $price->currency()
            : $price->price()->getCurrency()->getCurrencyCode();

        if ($currency !== $context->settings()->currency()) {
            throw new InvalidProductException(ProductErrorCode::CURRENCY_MISMATCH);
        }
    }
}
