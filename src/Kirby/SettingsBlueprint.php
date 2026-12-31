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
        /**
         * @var array{
         *     fields: array<string, array<string, mixed>>,
         *     tabs: array<string, array<string, mixed>>,
         *     ...
         * } $blueprint
         */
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
        $blueprint['fields']['currency']['options'] = self::currencyOptions();
        $blueprint['fields']['shippingZones']['countryOptions'] = (new ShippingCountryOptions($kirby, $panelLanguage))->all();

        // Use the same defaults for native Page creation and runtime fallbacks.
        foreach (Defaults::SETTINGS as $name => $default) {
            if ($default !== null) {
                $blueprint['fields'][$name]['default'] = $default;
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

        foreach ($lockedSettings as $name) {
            $blueprint['fields'][$name]['disabled'] = true;
        }

        if ($customShippingResolver) {
            $blueprint['fields']['shippingZones']['disabled'] = true;
        }

        // The view controller supplies scalar overrides. Only these editors need PHP rows when Kirby builds the form.
        $customFieldsLocked = in_array('customFields', $lockedSettings, true);
        $shippingZonesLocked = in_array('shippingZones', $lockedSettings, true);

        if (!$customFieldsLocked && !$shippingZonesLocked) {
            return $blueprint;
        }

        try {
            // PHP shipping zones can use the currency saved in the default language.
            $pageSettings = $shippingZonesLocked
                ? (new StripeCheckoutPageStore($kirby))->checkoutSettings()
                : null;
            $settings = $resolver->settings($options, $pageSettings);
        } catch (ConfigurationException) {
            return $blueprint;
        }

        if ($customFieldsLocked) {
            $blueprint['fields']['customFields']['lockedValue'] = array_map(
                static fn(CustomField $customField): array => $customField->toArray(),
                $settings->customFields(),
            );
        }

        if ($shippingZonesLocked) {
            $blueprint['fields']['shippingZones']['lockedValue'] = array_map(
                static fn(ShippingZone $shippingZone): array => $shippingZone->toArray(),
                $settings->shippingZones(),
            );
        }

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
}
