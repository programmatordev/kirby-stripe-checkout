<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Translation;

use Kirby\Cms\App;
use Kirby\Toolkit\Locale;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Money\MoneyErrorCode;

/**
 * Resolves storefront and Panel locales from their respective language settings.
 *
 * @internal
 */
final class LocaleResolver
{
    public function __construct(private readonly App $kirby) {}

    public function panel(): string
    {
        $panelLanguage = $this->kirby->user()?->language() ?? $this->kirby->panelLanguage();

        return $this->kirby->translation($panelLanguage)->locale();
    }

    public function resolve(?string $explicit = null, int $category = LC_MONETARY): string
    {
        if ($explicit !== null) {
            return $this->normalize($explicit);
        }

        $languageLocale = $this->kirby->language()?->locale($category);

        if (is_string($languageLocale) && trim($languageLocale) !== '') {
            return $this->normalize($languageLocale);
        }

        $configured = $this->kirby->option('locale');

        if (is_array($configured)) {
            $locales = Locale::normalize(array_filter($configured, 'is_string'));
            $configured = $locales[$category] ?? $locales[LC_ALL] ?? null;
        }

        if (is_string($configured) && trim($configured) !== '') {
            return $this->normalize($configured);
        }

        return 'en_US';
    }

    private function normalize(string $locale): string
    {
        if ($locale === '' || trim($locale) !== $locale) {
            throw new MoneyException(MoneyErrorCode::LOCALE_INVALID);
        }

        $locale = preg_replace('/[.@].*$/', '', str_replace('-', '_', $locale));
        $locale = is_string($locale) ? \Locale::canonicalize($locale) : null;

        if (
            is_string($locale) === false
            || preg_match('/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{2,8})*$/D', $locale) !== 1
        ) {
            throw new MoneyException(MoneyErrorCode::LOCALE_INVALID);
        }

        return $locale;
    }
}
