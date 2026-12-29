<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Kirby\Content\Content;
use Kirby\Content\Field;
use ProgrammatorDev\StripeCheckout\Configuration\ProductConfiguration;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use Throwable;

/**
 * Builds the safe localized storefront projection from a Kirby Page field.
 *
 * @internal
 */
final class ProductOptionsFactory
{
    public function __construct(
        private readonly ProductConfiguration $productConfiguration,
        private readonly ProductResolutionContext $productResolutionContext,
        private readonly ProductOptionsSchema $productOptionsSchema = new ProductOptionsSchema(),
        private readonly ProductFieldResolver $productFieldResolver = new ProductFieldResolver(),
    ) {}

    public function fromField(Content $technicalContent, Field $field): ProductOptions
    {
        $productFields = $this->productConfiguration->fields();

        // The calling field can come from a different language than the current request.
        // Only the default language owns variant IDs, prices and availability.
        $technicalValue = $technicalContent->get($field->key())->value();
        $displayValue = $field->value() ?? $technicalValue;

        try {
            $canonical = $this->productOptionsSchema->canonical($technicalValue);
            // Kirby falls back to default content for missing translations, so avoid parsing the same YAML twice.
            $localized = $displayValue === $technicalValue
                ? $canonical
                : $this->productOptionsSchema->localized($canonical, $displayValue);
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::OPTIONS_INVALID, $error);
        }

        $options = array_map(
            static fn(OptionDefinition $optionDefinition): ProductOption => new ProductOption(
                $optionDefinition->id(),
                $optionDefinition->label(),
                array_map(
                    static fn(OptionValueDefinition $optionValueDefinition): ProductOptionValue => new ProductOptionValue(
                        $optionValueDefinition->id(),
                        $optionValueDefinition->label(),
                    ),
                    $optionDefinition->values(),
                ),
            ),
            $localized->options(),
        );
        $variants = [];

        foreach ($localized->variants() as $variantDefinition) {
            $productVariant = new ProductVariant(
                id: $variantDefinition->id(),
                selectedOptions: $variantDefinition->selectedOptions(),
                enabled: $variantDefinition->enabled(),
                price: null,
                requiresShipping: $this->productFieldResolver->requiresShipping(
                    technicalContent: $technicalContent,
                    productFields: $productFields,
                    productResolutionContext: $this->productResolutionContext,
                    variantDefinition: $variantDefinition,
                ),
                sku: $variantDefinition->sku(),
                taxCode: $this->productFieldResolver->taxCode(
                    technicalContent: $technicalContent,
                    productFields: $productFields,
                    productResolutionContext: $this->productResolutionContext,
                    variantDefinition: $variantDefinition,
                ),
            );
            $sourcePrice = $this->productFieldResolver->price(
                technicalContent: $technicalContent,
                productFields: $productFields,
                productResolutionContext: $this->productResolutionContext,
                variantDefinition: $variantDefinition,
            );
            $variants[] = $productVariant->withPagePrice($sourcePrice);
        }

        return new ProductOptions($options, $variants);
    }
}
