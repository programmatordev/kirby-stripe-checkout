<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Cms\App;
use Kirby\Cms\Language;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;

/**
 * Normalizes language, expiry, the initiating URL, and configured destinations.
 *
 * @internal
 */
final class SessionRequestContextFactory
{
    // Stripe does not expose Checkout's supported locales through the API.
    // Normalize Kirby locales against this documented list and fall back to auto.
    private const SUPPORTED_STRIPE_LOCALES = [
        'auto',
        'bg',
        'cs',
        'da',
        'de',
        'el',
        'en',
        'en-GB',
        'es',
        'es-419',
        'et',
        'fi',
        'fil',
        'fr',
        'fr-CA',
        'hr',
        'hu',
        'id',
        'it',
        'ja',
        'ko',
        'lt',
        'lv',
        'ms',
        'mt',
        'nb',
        'nl',
        'pl',
        'pt',
        'pt-BR',
        'ro',
        'ru',
        'sk',
        'sl',
        'sv',
        'th',
        'tr',
        'vi',
        'zh',
        'zh-HK',
        'zh-TW',
    ];

    public function __construct(private readonly App $kirby) {}

    public function initiatingUrl(?string $languageCode, ?string $requestUrl = null): string
    {
        // Hosted forms need a same-origin URL to show errors even when the site fails the HTTPS check on submission.
        $siteUrl = CheckoutUrlValidator::normalize(
            value: $this->kirby->site()->url($languageCode),
            requiresHttps: false,
            path: 'site.url',
        );

        return $this->resolveInitiatingUrl($requestUrl, $siteUrl);
    }

    public function destinations(Configuration $configuration, ?string $languageCode): CheckoutDestinations
    {
        $checkoutDestinationResolver = new CheckoutDestinationResolver(
            kirby: $this->kirby,
            settings: $configuration->settings(),
            secretKeyMode: $configuration->stripe()->secretKeyMode(),
            languageCode: $this->resolveLanguage($languageCode)?->code(),
        );

        return $checkoutDestinationResolver->resolveAll();
    }

    public function create(
        OrderCreationContext $order,
        Configuration $configuration,
        DateTimeImmutable $createdAt,
        CheckoutDestinations $destinations,
        ?string $initiatingUrl = null,
    ): SessionRequestContext {
        $settings = $configuration->settings();

        if ($order->uiMode() !== $settings->uiMode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $currency = $settings->currency();

        if ($currency === null) {
            throw new ConfigurationException(
                ConfigurationErrorCode::REQUIRED_MISSING,
                'settings.currency',
            );
        }

        if ($order->currency() !== $currency) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $language = $this->resolveLanguage($order->languageCode());

        return new SessionRequestContext(
            order: $order,
            locale: $this->resolveStripeLocale($language),
            expiresAt: $createdAt
                ->setTimezone(new DateTimeZone('UTC'))
                ->add(new DateInterval(CheckoutAttempt::SESSION_LIFETIME)),
            initiatingUrl: $this->initiatingUrl($language?->code(), $initiatingUrl),
            successDestination: $destinations->successDestination,
            cancelDestination: $destinations->cancelDestination,
            returnDestination: $destinations->returnDestination,
        );
    }

    private function resolveLanguage(?string $languageCode): ?Language
    {
        if ($this->kirby->multilang() === false) {
            return null;
        }

        return $this->kirby->language($languageCode)
            ?? $this->kirby->defaultLanguage();
    }

    private function resolveStripeLocale(?Language $language): string
    {
        $locale = $language?->locale(LC_ALL) ?? $language?->code();

        if ($locale === null) {
            $locale = $this->kirby->option('locale');

            if (is_array($locale)) {
                $locale = $locale[LC_ALL]
                    ?? $locale['LC_ALL']
                    ?? null;
            }
        }

        if (is_string($locale) === false || trim($locale) === '') {
            return 'auto';
        }

        $locale = preg_replace('/[.@].*$/', '', trim($locale));
        $locale = is_string($locale) ? str_replace('_', '-', $locale) : '';
        $supportedLocales = array_combine(
            array_map('strtolower', self::SUPPORTED_STRIPE_LOCALES),
            self::SUPPORTED_STRIPE_LOCALES,
        );
        $exact = $supportedLocales[strtolower($locale)] ?? null;

        if (is_string($exact)) {
            return $exact;
        }

        $primary = explode('-', $locale)[0];

        return $supportedLocales[strtolower($primary)] ?? 'auto';
    }

    private function resolveInitiatingUrl(?string $value, string $siteUrl): string
    {
        if ($value === null) {
            return $siteUrl;
        }

        // Unlike a configured destination, this optional request context can be discarded safely when it is malformed or does not belong to this site.
        try {
            $initiatingUrl = CheckoutUrlValidator::normalize(
                value: $value,
                requiresHttps: false,
                path: 'checkout.initiatingUrl',
                removeResultKey: true,
            );
        } catch (ConfigurationException) {
            return $siteUrl;
        }

        return CheckoutUrlValidator::sameOrigin($initiatingUrl, $siteUrl) ? $initiatingUrl : $siteUrl;
    }
}
