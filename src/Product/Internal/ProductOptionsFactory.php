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
        private readonly ProductConfiguration $configuration,
        private readonly ProductResolutionContext $context,
        private readonly ProductOptionsSchema $schema = new ProductOptionsSchema(),
        private readonly ProductCommerceResolver $commerce = new ProductCommerceResolver(),
    ) {}

    public function fromField(Content $technicalContent, Field $field): ProductOptions
    {
        $fields = $this->configuration->fields();

        // The calling field can come from a different language than the current request.
        // Only the default language owns variant IDs, prices and availability.
        $technicalValue = $technicalContent->get($field->key())->value();
        $displayValue = $field->value() ?? $technicalValue;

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
        $variants = [];

        foreach ($localized->variants() as $definition) {
            $variant = new ProductVariant(
                id: $definition->id(),
                selectedOptions: $definition->selectedOptions(),
                enabled: $definition->enabled(),
                price: null,
                requiresShipping: $this->commerce->requiresShipping($technicalContent, $fields, $this->context, $definition),
                sku: $definition->sku(),
                taxCode: $this->commerce->taxCode($technicalContent, $fields, $this->context, $definition),
            );
            $price = $this->commerce->price($technicalContent, $fields, $this->context, $definition);
            $variants[] = $variant->withPagePrice($price);
        }

        return new ProductOptions($options, $variants);
    }
}
