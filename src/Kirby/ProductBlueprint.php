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
    /** @return array<string, mixed> */
    public static function price(App $kirby): array
    {
        try {
            $settings = (new RuntimeFactory($kirby))->settings();
        } catch (ConfigurationException) {
            return self::configurationWarning();
        }

        $currency = $settings->currency();

        if ($settings->priceSource() !== PriceSource::Kirby) {
            return [
                'label' => 'programmatordev.stripe-checkout.product.price.label',
                'help' => 'programmatordev.stripe-checkout.product.price.help',
                'after' => $currency,
                'disabled' => true,
                'pattern' => '[0-9]+(?:\.[0-9]+)?',
                'translate' => false,
                'type' => 'text',
            ];
        }

        if ($currency === null) {
            return self::configurationWarning();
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
            return self::configurationWarning();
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
            return self::configurationWarning();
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
            return self::configurationWarning();
        }

        $currency = $settings->currency();

        if ($currency === null) {
            return self::configurationWarning();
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
    private static function configurationWarning(): array
    {
        return [
            'label' => 'programmatordev.stripe-checkout.product.configuration.label',
            'text' => 'programmatordev.stripe-checkout.product.configuration.help',
            'theme' => 'warning',
            'type' => 'info',
        ];
    }
}
