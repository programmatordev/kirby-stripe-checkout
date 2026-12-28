<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Http\Url;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @internal Shared URL rules for Checkout destinations and hosted Checkout URLs. */
final class CheckoutUrlValidator
{
    public const RESULT_QUERY_KEY = '_stripe_checkout_result';

    public const FORM_RESULT_QUERY_KEY = '_stripe_checkout_form_result';

    public static function normalize(
        string $value,
        bool $requiresHttps,
        string $path,
        bool $removeResultKey = false,
    ): string {
        $parts = self::parts($value, $requiresHttps);

        if ($parts === null) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);

        $resultKeys = [
            self::RESULT_QUERY_KEY,
            self::FORM_RESULT_QUERY_KEY,
        ];
        $presentResultKeys = array_intersect($resultKeys, array_keys($query));

        // The initiating page can still carry a previous result. Configured URLs must leave these keys to Checkout.
        if ($presentResultKeys !== []) {
            if ($removeResultKey === false) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
            }

            foreach ($presentResultKeys as $resultKey) {
                unset($query[$resultKey]);
            }

            $value = Url::build([
                'fragment' => null,
                'query' => $query,
            ], $value);
        }

        return Url::stripFragment($value);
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

        // These parameters belong only to short-lived browser result flows;
        // accepting them in canonical navigation would make those flows ambiguous.
        return array_key_exists(self::RESULT_QUERY_KEY, $query) === false
            && array_key_exists(self::FORM_RESULT_QUERY_KEY, $query) === false;
    }

    public static function isHostedCheckoutUrl(?string $value): bool
    {
        return $value !== null && self::isDestination($value, requiresHttps: true);
    }

    /** @return array<string, int|string>|null */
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
