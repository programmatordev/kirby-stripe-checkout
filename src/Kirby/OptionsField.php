<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use InvalidArgumentException;
use Kirby\Exception\InvalidArgumentException as KirbyInvalidArgumentException;
use Kirby\Form\Field\InfoField;
use Kirby\Form\Field\InputField;
use Kirby\Reflection\Attributes\Prop;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Internal\ProductOptionsDefinition;
use ProgrammatorDev\StripeCheckout\Product\Internal\ProductOptionsSchema;

/**
 * Adapts canonical product-option storage to Kirby's custom Panel field API.
 *
 * @internal
 */
final class OptionsField extends InputField
{
    #[Prop(export: false)]
    protected ?string $configurationWarning = null;

    #[Prop(export: false)]
    protected ?string $currency = null;

    #[Prop(export: false)]
    protected ?string $priceSource = null;

    protected mixed $value = [
        'options' => [],
        'variants' => [],
    ];

    /** @return array<string, mixed> */
    public function props(): array
    {
        if ($this->configurationWarning !== null) {
            return (new InfoField(
                model: $this->model(),
                name: $this->name(),
                label: $this->label,
                help: $this->help,
                text: $this->configurationWarning,
                theme: 'warning',
                width: $this->width(),
                when: $this->when(),
            ))->props();
        }

        /** @var array<string, mixed> $props */
        $props = parent::props();
        $runtime = new RuntimeFactory($this->kirby());

        try {
            $settings = $runtime->settings();
        } catch (ConfigurationException) {
            $settings = null;
        }

        $automaticTax = $settings?->automaticTax() ?? false;
        $technicalLocked = $this->technicalLocked();
        // Kirby applies the model's update permission to the disabled flag after serializing these props.
        $canImportPresets = $settings !== null
            && $technicalLocked === false
            && $this->isDisabled() === false
            && $this->model()->guards()->isAvailable('update');
        $taxCodesReadable = PluginPermissions::allows($this->kirby(), 'taxCodes.read');
        $priceSource = $this->priceSource !== null && $this->priceSource !== ''
            ? PriceSource::from($this->priceSource)
            : ($settings?->priceSource() ?? PriceSource::Kirby);

        // A blueprint can override the store's price source. Refresh only when this field shows the Tax Code picker.
        $showsTaxCodePicker = $taxCodesReadable && $automaticTax && $priceSource === PriceSource::Kirby;

        if ($showsTaxCodePicker && $runtime->hasStripeServerKey()) {
            $runtime->taxCodeCatalogue()->load();
        }

        return [
            ...$props,
            'currency' => $this->currency !== null && $this->currency !== ''
                ? strtoupper($this->currency)
                : ($settings?->currency() ?? 'EUR'),
            'automaticTax' => $automaticTax,
            'priceSource' => $priceSource->value,
            'pricesReadable' => PluginPermissions::allows($this->kirby(), 'prices.read'),
            'taxCodesReadable' => $taxCodesReadable,
            'serverTechnicalLocked' => $technicalLocked,
            'productOptionPresets' => $canImportPresets
                ? (new OptionPresetLibrary($this->kirby()))->all()
                : [],
        ];
    }

    /** @return list<array<string, mixed>> */
    public function api(): array
    {
        // Kirby resolves field routes independently of the warning shown in the Panel.
        if ($this->configurationWarning !== null) {
            return [];
        }

        return [
            ...StripePriceField::catalogueRoutes('prices'),
            ...TaxCodeField::catalogueRoutes('tax-codes'),
        ];
    }

    /** @return array<string, mixed> */
    public function toFormValue(): array
    {
        try {
            $schema = new ProductOptionsSchema();

            if ($this->technicalLocked() === false) {
                return $schema->canonical($this->value)->toArray();
            }

            return $schema->localized($this->canonicalValue($schema), $this->value)->toArray();
        } catch (InvalidArgumentException $error) {
            // Keep the product schema framework-neutral and translate its validation failure only at Kirby's Field boundary.
            throw new KirbyInvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return array<string, mixed> */
    public function toStoredValue(): array
    {
        try {
            $schema = new ProductOptionsSchema();

            if ($this->technicalLocked() === false) {
                return $schema->canonical($this->value)->toArray();
            }

            // Kirby's default storage conversion uses the display value, which includes fallback labels.
            return $schema->overlay($this->canonicalValue($schema), $this->value);
        } catch (InvalidArgumentException $error) {
            throw new KirbyInvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return array<string, callable> */
    protected function validations(): array
    {
        return [
            'variantData' => fn() => $this->toStoredValue(),
        ];
    }

    private function canonicalValue(ProductOptionsSchema $schema): ProductOptionsDefinition
    {
        return $schema->canonical($this->model()->content('default')->get($this->name())->value());
    }

    private function technicalLocked(): bool
    {
        // A programmatic save can target a different language from the current request.
        // Only the default language owns variant identities, pricing and availability.
        return $this->siblingsCollection()->language()->isDefault() === false;
    }
}
