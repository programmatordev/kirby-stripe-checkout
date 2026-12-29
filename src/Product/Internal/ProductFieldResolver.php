<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Kirby\Content\Content;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\ProductFields;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;

/**
 * Resolves price, shipping requirements and tax classification for both products and variants.
 *
 * @internal
 */
final class ProductFieldResolver
{
    public function price(
        Content $technicalContent,
        ProductFields $productFields,
        ProductResolutionContext $productResolutionContext,
        ?VariantDefinition $variantDefinition = null,
    ): KirbyPriceInput|StripePriceReference|null {
        if ($productResolutionContext->priceSource() === PriceSource::Stripe) {
            $priceId = $variantDefinition?->stripePriceId();
            $priceId ??= $this->optionalString($technicalContent->get($productFields->stripePrice())->value());

            if ($priceId === null) {
                return null;
            }

            return new StripePriceReference($priceId);
        }

        $amount = $variantDefinition?->price();
        $amount ??= $this->optionalString($technicalContent->get($productFields->price())->value());
        $currency = $productResolutionContext->settings()->currency();

        if ($amount === null || $currency === null) {
            return null;
        }

        return new KirbyPriceInput($amount, $currency);
    }

    public function requiresShipping(
        Content $technicalContent,
        ProductFields $productFields,
        ProductResolutionContext $productResolutionContext,
        ?VariantDefinition $variantDefinition = null,
    ): ?bool {
        $requiresShipping = $variantDefinition?->shippingOverride();
        $requiresShipping ??= $this->shippingValue($technicalContent->get($productFields->requiresShipping())->value());

        return $requiresShipping ?? $productResolutionContext->settings()->defaultRequiresShipping();
    }

    public function taxCode(
        Content $technicalContent,
        ProductFields $productFields,
        ProductResolutionContext $productResolutionContext,
        ?VariantDefinition $variantDefinition = null,
    ): ?TaxCode {
        if ($productResolutionContext->settings()->usesLocalTaxCodes() === false) {
            return null;
        }

        $value = $variantDefinition?->taxCodeId() ?? $technicalContent->get($productFields->taxCode())->value();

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
