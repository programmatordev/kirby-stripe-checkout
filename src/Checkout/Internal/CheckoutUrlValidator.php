<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Http\Uri;
use Kirby\Toolkit\A;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @internal Shared URL rules for Checkout destinations and hosted Checkout URLs. */
final class CheckoutUrlValidator
{
    public const RESULT_QUERY_KEY = '_stripe_checkout_result';

    public const FORM_FAILURE_QUERY_KEY = '_stripe_checkout_form_result';

    public static function normalize(
        string $value,
        bool $requiresHttps,
        string $path,
        bool $removeCheckoutQueryKeys = false,
    ): string {
        $parts = self::parts($value, $requiresHttps);

        if ($parts === null) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
        }

        // Kirby requires lowercase schemes and browsers lowercase the host before returning the result reference.
        $parts['scheme'] = strtolower($parts['scheme']);
        $parts['host'] = strtolower($parts['host']);

        // Checkout results must match the request URL, which browsers send without the fragment.
        unset($parts['fragment']);

        $uri = new Uri($parts);
        $query = $uri->query()->toArray();

        // The initiating page may still carry a Checkout result or a form failure from a previous redirect.
        if (isset($query[self::RESULT_QUERY_KEY]) || isset($query[self::FORM_FAILURE_QUERY_KEY])) {
            if ($removeCheckoutQueryKeys === false) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
            }

            unset($query[self::RESULT_QUERY_KEY], $query[self::FORM_FAILURE_QUERY_KEY]);
            $uri->setQuery($query);
        }

        return $uri->toString();
    }

    public static function normalizeResultDestination(Uri $uri): string
    {
        // Kirby can retain the configured host's case and omit the trailing slash on the next request.
        // Compare a copy so both the redirect and the request keep their original URLs.
        return $uri->clone([
            'host' => strtolower($uri->host ?? ''),
            'slash' => false,
            'query' => A::without($uri->query()->toArray(), self::RESULT_QUERY_KEY),
        ])->toString();
    }

    public static function sameOrigin(string $url, string $siteUrl): bool
    {
        $urlParts = parse_url($url);
        $siteUrlParts = parse_url($siteUrl);

        if (is_array($urlParts) === false || is_array($siteUrlParts) === false) {
            return false;
        }

        return strtolower((string) ($urlParts['scheme'] ?? '')) === strtolower((string) ($siteUrlParts['scheme'] ?? ''))
            && strtolower((string) ($urlParts['host'] ?? '')) === strtolower((string) ($siteUrlParts['host'] ?? ''))
            && self::port($urlParts) === self::port($siteUrlParts);
    }

    public static function isDestination(string $value, bool $requiresHttps): bool
    {
        return self::parts($value, $requiresHttps) !== null;
    }

    public static function isPersistedDestination(string $value, bool $requiresHttps): bool
    {
        $parts = self::parts($value, $requiresHttps);

        if ($parts === null || isset($parts['fragment'])) {
            return false;
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        // Saved destinations must not carry a previous redirect's session references.
        return array_key_exists(self::RESULT_QUERY_KEY, $query) === false
            && array_key_exists(self::FORM_FAILURE_QUERY_KEY, $query) === false;
    }

    public static function isHostedCheckoutUrl(?string $value): bool
    {
        return $value !== null && self::isDestination($value, requiresHttps: true);
    }

    /** @return array{scheme: string, host: string, query?: string, fragment?: string, ...}|null */
    private static function parts(string $value, bool $requiresHttps): ?array
    {
        $parts = parse_url($value);
        $allowedSchemes = $requiresHttps ? ['https'] : ['http', 'https'];

        if (
            $parts === false
            || strlen($value) > 2048
            || filter_var($value, FILTER_VALIDATE_URL) === false
            || is_string($parts['scheme'] ?? null) === false
            || in_array(strtolower($parts['scheme']), $allowedSchemes, true) === false
            || is_string($parts['host'] ?? null) === false
            || $parts['host'] === ''
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return null;
        }

        return $parts;
    }

    /** @param array{scheme?: string, port?: int} $parts */
    private static function port(array $parts): int
    {
        return $parts['port'] ?? (strtolower($parts['scheme'] ?? '') === 'https' ? 443 : 80);
    }
}
