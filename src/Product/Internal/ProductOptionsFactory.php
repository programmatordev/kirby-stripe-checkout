<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Closure;
use Kirby\Cms\Language;
use Kirby\Cms\Page;
use Kirby\Content\Field;
use ProgrammatorDev\StripeCheckout\Configuration\ProductConfiguration;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;
use Throwable;

/**
 * Builds the safe localized storefront projection from a Kirby Page field.
 *
 * @internal
 */
final class ProductOptionsFactory
{
    /**
     * @param null|Closure(StripePriceReference): StripePrice $stripePriceResolver
     * @param null|Closure(TaxCode): void $taxCodeValidator
     */
    public function __construct(
        private readonly ProductConfiguration $configuration,
        private readonly ProductResolutionContext $context,
        private readonly ProductOptionsSchema $schema = new ProductOptionsSchema(),
        private readonly ProductCommerceResolver $commerce = new ProductCommerceResolver(),
        private readonly ?Closure $stripePriceResolver = null,
        private readonly ?Closure $taxCodeValidator = null,
    ) {}

    public function forPage(Page $page, ?Field $field = null): ProductOptions
    {
        $fields = $this->configuration->fields();
        $language = Language::ensure($this->context->languageCode());
        $technicalContent = $page->content('default');

        // The calling field can come from a different language than the current request.
        // Only the default language owns variant IDs, prices and availability.
        $fieldName = $field?->key() ?? $fields->options();
        $technicalValue = $technicalContent->get($fieldName)->value();

        if ($field === null && $language->isDefault() === false) {
            $field = $page->content($language->code())->get($fieldName);
        }

        $displayValue = $field?->value() ?? $technicalValue;

        try {
            $canonical = $this->schema->canonical($technicalValue);
            // Kirby falls back to default content for missing translations, so avoid parsing the same YAML twice.
            $localized = $displayValue === $technicalValue
                ? $canonical
                : $this->schema->localized($canonical, $displayValue);
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::OPTIONS_INVALID, $error);
        }

        $options = array_map(
            static fn(OptionDefinition $option): ProductOption => new ProductOption(
                $option->id(),
                $option->label(),
                array_map(
                    static fn(OptionValueDefinition $value): ProductOptionValue => new ProductOptionValue(
                        $value->id(),
                        $value->label(),
                    ),
                    $option->values(),
                ),
            ),
            $localized->options(),
        );
        $stripePrices = [];
        $variants = array_map(
            function (VariantDefinition $variant) use (&$stripePrices, $technicalContent, $fields): ProductVariant {
                $price = $this->commerce->price(
                    $technicalContent,
                    $fields,
                    $variant,
                    $this->context,
                );

                if ($price instanceof StripePriceReference) {
                    $price = $stripePrices[$price->priceId()]
                        ??= $this->resolveStripePrice($price);
                }

                $taxCode = $this->commerce->taxCode($technicalContent, $fields, $variant, $this->context);

                if ($taxCode !== null) {
                    if ($this->taxCodeValidator === null) {
                        throw new InvalidProductException(TaxErrorCode::CATALOGUE_UNAVAILABLE);
                    }

                    ($this->taxCodeValidator)($taxCode);
                }

                return new ProductVariant(
                    $variant->id(),
                    $variant->selectedOptions(),
                    $variant->enabled(),
                    $price,
                    $this->commerce->requiresShipping(
                        $technicalContent,
                        $fields,
                        $variant,
                        $this->context,
                    ),
                    sku: $variant->sku(),
                    taxCode: $taxCode,
                );
            },
            $localized->variants(),
        );

        return new ProductOptions($options, $variants);
    }

    private function resolveStripePrice(StripePriceReference $reference): StripePrice
    {
        if ($this->stripePriceResolver === null) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_UNAVAILABLE);
        }

        return ($this->stripePriceResolver)($reference);
    }
}
