<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Translation;

use Kirby\Cms\App;
use Kirby\Toolkit\I18n;
use Throwable;

/**
 * Loads the bundled catalogues and resolves storefront and Panel translations.
 *
 * @internal
 */
final class Catalogue
{
    public const PREFIX = 'programmatordev.stripe-checkout.';

    public static function translate(string $suffix, ?App $kirby = null): string
    {
        $kirby ??= App::instance();
        $key = self::PREFIX . $suffix;

        try {
            $locale = (new LocaleResolver($kirby))->resolve(category: defined('LC_MESSAGES') ? LC_MESSAGES : LC_ALL);
        } catch (Throwable) {
            // A misconfigured locale must not prevent the storefront from explaining a failure.
            $locale = 'en';
        }

        // Kirby's t() doesn't infer "pt_PT" from a "pt" route.
        // Check the language code first so site overrides take precedence over the regional catalogue.
        $candidates = array_unique(array_filter([$kirby->languageCode(), $locale, explode('_', $locale)[0], 'en']));

        foreach ($candidates as $candidate) {
            $message = $kirby->translation($candidate)->get($key);

            if ($message !== null) {
                return $message;
            }
        }

        return self::bundled()['en'][$key];
    }

    public static function translatePanel(string $suffix): string
    {
        // Passing the suffix as a fallback to Kirby would bypass its fallback languages.
        $translation = I18n::translate(self::PREFIX . $suffix);

        return is_string($translation) ? $translation : $suffix;
    }

    /** @return array<string, array<string, string>> */
    public static function bundled(): array
    {
        return [
            'en' => self::load('en'),
            'pt_PT' => self::load('pt_PT'),
        ];
    }

    /** @return list<string> */
    public static function suffixes(): array
    {
        $suffixes = [];

        foreach (array_keys(self::load('en')) as $key) {
            $suffixes[] = substr($key, strlen(self::PREFIX));
        }

        sort($suffixes);

        return $suffixes;
    }

    /** @return array<string, string> */
    private static function load(string $locale): array
    {
        /** @var array<string, string> $catalogue */
        $catalogue = require dirname(__DIR__, 2) . '/translations/' . $locale . '.php';

        return $catalogue;
    }
}
