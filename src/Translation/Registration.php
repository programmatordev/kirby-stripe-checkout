<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Translation;

use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/**
 * Applies validated custom overrides after Kirby has loaded all plugins.
 *
 * @internal
 */
final class Registration
{
    public static function applyCustomOverrides(App $kirby): void
    {
        // The Settings Page may still be unavailable when Kirby registers translations.
        try {
            $translations = (new ConfigurationResolver())->translations($kirby->options());
        } catch (ConfigurationException) {
            return;
        }

        $overrides = [];

        foreach ($translations as $locale => $messages) {
            foreach ($messages as $suffix => $value) {
                $overrides[$locale][Catalogue::PREFIX . $suffix] = $value;
            }
        }

        if ($overrides !== []) {
            $kirby->extend(['translations' => $overrides]);
        }
    }
}
