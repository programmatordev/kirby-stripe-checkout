<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\App;
use Kirby\Data\Data;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Collection\CustomField;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\Defaults;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingZone;
use Symfony\Component\Intl\Currencies;
use Throwable;

/**
 * Adapts the plugin-owned Settings blueprint to permissions and PHP locks.
 *
 * @internal
 */
final class SettingsBlueprint
{
    /** @return array<string, mixed> */
    public static function load(App $kirby): array
    {
        /** @var array<string, mixed> $blueprint */
        $blueprint = Data::read(
            dirname(__DIR__, 2) . '/blueprints/pages/stripe-checkout.yml',
        );
        $canReadSettings = PluginPermissions::allows($kirby, 'settings.read')
            && $kirby->panel()->access()->area(StripeCheckoutPage::ID);
        $canReadOrders = PluginPermissions::allows($kirby, 'orders.read');
        $canReadDiagnostics = PluginPermissions::allows($kirby, 'diagnostics.read');
        $blueprintOptions = $blueprint['options'] ?? [];
        $blueprintOptions = is_array($blueprintOptions) ? $blueprintOptions : [];
        $blueprintOptions['access'] = $canReadSettings;
        $blueprintOptions['list'] = false;
        $blueprintOptions['read'] = $canReadSettings;
        $blueprintOptions['update'] = $canReadSettings
            && PluginPermissions::allows($kirby, 'settings.update');
        $blueprint['options'] = $blueprintOptions;

        /** @var array<string, array<string, mixed>> $tabs */
        $tabs = $blueprint['tabs'];

        if ($canReadSettings === false) {
            unset($tabs['settings']);
        }

        if ($canReadOrders === false) {
            unset($tabs['overview']);
            unset($tabs['orders']);
        }

        if ($canReadDiagnostics === true) {
            $tabs['diagnostics']['sections'] = [
                'diagnostics' => [
                    'type' => 'stripe-checkout-diagnostics',
                ],
            ];
        } else {
            unset($tabs['diagnostics']);
        }

        $blueprint['tabs'] = $tabs;

        if ($canReadSettings === false) {
            // The language dropdown reads the Settings Page's translations through its own endpoint.
            $blueprint['buttons'] = false;

            return $blueprint;
        }

        $panelLanguage = $kirby->user()?->language() ?? $kirby->panelLanguage();
        // Runtime properties follow field handles so native layout changes do not alter Settings behavior.
        // Currency and country options depend on runtime registries and the active Panel locale;
        // YAML contains only their static field configuration.
        $blueprint = self::applyFieldProperties(
            blueprint: $blueprint,
            fieldName: 'currency',
            properties: ['options' => self::currencyOptions()],
        );
        $blueprint = self::applyFieldProperties(
            blueprint: $blueprint,
            fieldName: 'shippingZones',
            properties: ['countryOptions' => (new ShippingCountryOptions($kirby, $panelLanguage))->all()],
        );

        // Use the same defaults for native Page creation and runtime fallbacks.
        foreach (Defaults::SETTINGS as $name => $default) {
            if ($default !== null) {
                $blueprint = self::applyFieldProperties(
                    blueprint: $blueprint,
                    fieldName: $name,
                    properties: ['default' => $default],
                );
            }
        }

        /** @var array<string, mixed> $options */
        $options = $kirby->options();
        $resolver = new ConfigurationResolver(
            languageCode: $kirby->languageCode(),
        );

        try {
            $lockedSettings = $resolver->lockedSettingNames($options);
        } catch (ConfigurationException) {
            $lockedSettings = [];
        }

        try {
            $customShippingResolver = $resolver->shippingResolver($options) !== null;
        } catch (ConfigurationException) {
            $customShippingResolver = false;
        }

        $shippingZonesLocked = in_array('shippingZones', $lockedSettings, true);

        try {
            // PHP shipping zones can use the currency saved in the default language.
            $pageSettings = $shippingZonesLocked
                ? (new StripeCheckoutPageStore($kirby))->checkoutSettings()
                : null;
            $resolvedSettings = $resolver->settings($options, $pageSettings);
        } catch (ConfigurationException) {
            $resolvedSettings = null;
        }

        foreach ($lockedSettings as $name) {
            $properties = ['disabled' => true];

            if ($name === 'customFields' && $resolvedSettings !== null) {
                $properties['lockedValue'] = array_map(
                    static fn(CustomField $customField): array => $customField->toArray(),
                    $resolvedSettings->customFields(),
                );
            }

            if ($name === 'shippingZones' && $resolvedSettings !== null) {
                $properties['lockedValue'] = array_map(
                    static fn(ShippingZone $zone): array => $zone->toArray(),
                    $resolvedSettings->shippingZones(),
                );
            }

            $blueprint = self::applyFieldProperties(
                blueprint: $blueprint,
                fieldName: $name,
                properties: $properties,
            );
        }

        if ($customShippingResolver && !$shippingZonesLocked) {
            $blueprint = self::applyFieldProperties(
                blueprint: $blueprint,
                fieldName: 'shippingZones',
                properties: ['disabled' => true],
            );
        }

        /** @var array<string, mixed> $blueprint */
        return $blueprint;
    }

    /** @return array<string, string> */
    private static function currencyOptions(): array
    {
        $options = [];

        foreach ((new StripeCurrencyRegistry())->codes() as $currency) {
            try {
                $name = Currencies::getName($currency, I18n::locale());
            } catch (Throwable) {
                $name = $currency;
            }

            $options[$currency] = $currency . ' — ' . $name;
        }

        return $options;
    }

    /**
     * @param array<mixed, mixed> $blueprint
     * @param array<string, mixed> $properties
     * @return array<mixed, mixed>
     */
    private static function applyFieldProperties(
        array $blueprint,
        string $fieldName,
        array $properties,
    ): array {
        foreach ($blueprint as $key => $value) {
            if (is_array($value) === false) {
                continue;
            }

            if ($key === 'fields' && is_array($value[$fieldName] ?? null)) {
                $value[$fieldName] = [...$value[$fieldName], ...$properties];
                $blueprint[$key] = $value;

                continue;
            }

            $blueprint[$key] = self::applyFieldProperties($value, $fieldName, $properties);
        }

        return $blueprint;
    }
}
