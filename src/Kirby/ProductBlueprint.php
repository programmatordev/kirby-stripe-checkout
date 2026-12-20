<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;

/**
 * Builds the product fields that depend on the current store settings.
 *
 * @internal
 */
final class ProductBlueprint
{
    private const CONFIGURATION_LABEL = 'programmatordev.stripe-checkout.product.configuration.label';
    private const CONFIGURATION_HELP = 'programmatordev.stripe-checkout.product.configuration.help';

    /** @return array<string, mixed> */
    public static function price(App $kirby): array
    {
        try {
            $settings = (new RuntimeFactory($kirby))->settings();
        } catch (ConfigurationException) {
            return self::priceWarning();
        }

        $currency = $settings->currency();

        if ($settings->priceSource() !== PriceSource::Kirby) {
            // Kirby validates disabled fields on publish, so only the active price gets a decimal pattern.
            return [
                'label' => 'programmatordev.stripe-checkout.product.price.label',
                'help' => 'programmatordev.stripe-checkout.product.price.help',
                'after' => $currency,
                'disabled' => true,
                'translate' => false,
                'type' => 'text',
            ];
        }

        if ($currency === null) {
            return self::priceWarning();
        }

        return [
            'label' => 'programmatordev.stripe-checkout.product.price.label',
            'help' => 'programmatordev.stripe-checkout.product.price.help',
            'after' => $currency,
            'pattern' => '[0-9]+(?:\.[0-9]+)?',
            'required' => true,
            'translate' => false,
            'type' => 'text',
        ];
    }

    /** @return array<string, mixed> */
    public static function stripePrice(App $kirby): array
    {
        try {
            $settings = (new RuntimeFactory($kirby))->settings();
        } catch (ConfigurationException) {
            return self::priceWarning();
        }

        if ($settings->priceSource() !== PriceSource::Stripe) {
            return [
                'label' => 'programmatordev.stripe-checkout.product.stripePrice.label',
                'help' => 'programmatordev.stripe-checkout.product.stripePrice.help',
                'disabled' => true,
                'sourceInactive' => true,
                'translate' => false,
                'type' => 'stripe-checkout-price',
            ];
        }

        if ($settings->currency() === null) {
            return self::priceWarning();
        }

        return [
            'label' => 'programmatordev.stripe-checkout.product.stripePrice.label',
            'help' => 'programmatordev.stripe-checkout.product.stripePrice.help',
            'required' => true,
            'translate' => false,
            'type' => 'stripe-checkout-price',
        ];
    }

    /** @return array<string, mixed> */
    public static function options(App $kirby): array
    {
        try {
            $settings = (new RuntimeFactory($kirby))->settings();
        } catch (ConfigurationException) {
            return self::optionsWarning();
        }

        $currency = $settings->currency();

        if ($currency === null) {
            return self::optionsWarning();
        }

        return [
            'label' => 'programmatordev.stripe-checkout.options.label',
            'help' => 'programmatordev.stripe-checkout.options.help',
            'currency' => $currency,
            'presets' => (new OptionPresetLibrary($kirby))->all(),
            'priceSource' => $settings->priceSource()->value,
            'type' => 'stripe-checkout-options',
        ];
    }

    /** @return array<string, mixed> */
    private static function priceWarning(): array
    {
        // Kirby uses the blueprint's translate flag to omit inherited prices even when the field only displays a warning.
        return [
            'label' => self::CONFIGURATION_LABEL,
            'text' => self::CONFIGURATION_HELP,
            'theme' => 'warning',
            'translate' => false,
            'type' => 'info',
        ];
    }

    /** @return array<string, mixed> */
    private static function optionsWarning(): array
    {
        // Kirby passes inherited values through unchanged for display fields.
        // Keep OptionsField in charge of storing only translated labels.
        return [
            'label' => self::CONFIGURATION_LABEL,
            'configurationWarning' => self::CONFIGURATION_HELP,
            'type' => 'stripe-checkout-options',
        ];
    }
}
