<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Kirby\Content\Content;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\ProductFields;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;
use Throwable;

/**
 * Keeps commerce fallbacks identical for product resolution and storefront projections.
 *
 * @internal
 */
final class ProductCommerceResolver
{
    public function __construct(
        private readonly StripeCurrencyRegistry $currencies = new StripeCurrencyRegistry(),
    ) {}

    public function price(
        Content $content,
        ProductFields $fields,
        ?VariantDefinition $variant,
        ProductResolutionContext $context,
    ): Price|StripePriceReference {
        if ($context->priceSource() === PriceSource::Stripe) {
            $priceId = $variant?->stripePriceId();
            $priceId ??= $this->optionalString($content->get($fields->stripePrice())->value());

            if ($priceId === null) {
                throw new InvalidProductException(ProductErrorCode::PRICE_MISSING);
            }

            return new StripePriceReference($priceId);
        }

        $amount = $variant?->price();
        $amount ??= $this->optionalString($content->get($fields->price())->value());
        $currency = $context->settings()->currency();

        if ($amount === null || $currency === null) {
            throw new InvalidProductException(ProductErrorCode::PRICE_MISSING);
        }

        try {
            $snapshot = $this->currencies->fromDecimal($amount, $currency);

            return new Price($this->currencies->toMoney($snapshot));
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::PRICE_INVALID, $error);
        }
    }

    public function requiresShipping(
        Content $content,
        ProductFields $fields,
        ?VariantDefinition $variant,
        ProductResolutionContext $context,
    ): bool {
        $shipping = $variant?->shippingOverride();
        $shipping ??= $this->shippingValue($content->get($fields->requiresShipping())->value());
        $shipping ??= $context->settings()->defaultRequiresShipping();

        if ($shipping === null) {
            throw new InvalidProductException(ProductErrorCode::SHIPPING_MISSING);
        }

        return $shipping;
    }

    public function taxCode(
        Content $content,
        ProductFields $fields,
        ?VariantDefinition $variant,
        ProductResolutionContext $context,
    ): ?TaxCode {
        // Retained local classification is dormant when Stripe Prices own it.
        if ($context->settings()->automaticTax() === false || $context->priceSource() !== PriceSource::Kirby) {
            return null;
        }

        $value = $variant?->taxCodeId() ?? $content->get($fields->taxCode())->value();

        // Omission delegates to Stripe's account preset; never invent a code.
        // https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior
        if ($value === null) {
            return null;
        }

        if (is_string($value) === false) {
            throw new InvalidProductException(TaxErrorCode::CODE_INVALID);
        }

        $value = trim($value);

        return $value === '' ? null : new TaxCode($value);
    }

    private function shippingValue(mixed $value): ?bool
    {
        return match ($value) {
            null, '', 'inherit' => null,
            true, 'yes' => true,
            false, 'no' => false,
            default => throw new InvalidProductException(ProductErrorCode::SHIPPING_INVALID),
        };
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
