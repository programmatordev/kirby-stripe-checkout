<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Cms\App;
use Kirby\Http\Uri;
use Kirby\Toolkit\A;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;

/**
 * Owns fixed Checkout paths and their native localized URLs.
 * Configured customer-facing Page destinations keep their own Kirby URLs.
 *
 * @internal
 */
final class CheckoutUrlBuilder
{
    public const SUBMISSION_PATH = 'stripe-checkout/checkout';

    public const SUCCESS_PATH = 'stripe-checkout/success';

    public const CANCEL_PATH = 'stripe-checkout/cancel';

    public const RETURN_PATH = 'stripe-checkout/return';

    public const ORDER_QUERY_KEY = '_stripe_checkout_order';

    public const SESSION_ID_QUERY_KEY = 'session_id';

    private const SESSION_ID_PLACEHOLDER = '{CHECKOUT_SESSION_ID}';

    public function __construct(private readonly App $kirby) {}

    public function submissionUrl(?string $languageCode): string
    {
        return $this->localizedUrl(self::SUBMISSION_PATH, $languageCode);
    }

    public function successUrl(SessionRequestContext $sessionRequestContext): string
    {
        return $this->resultUrl(path: self::SUCCESS_PATH, sessionRequestContext: $sessionRequestContext, includeSessionId: true);
    }

    public function cancelUrl(SessionRequestContext $sessionRequestContext): string
    {
        return $this->resultUrl(path: self::CANCEL_PATH, sessionRequestContext: $sessionRequestContext, includeSessionId: false);
    }

    public function returnUrl(SessionRequestContext $sessionRequestContext): string
    {
        return $this->resultUrl(path: self::RETURN_PATH, sessionRequestContext: $sessionRequestContext, includeSessionId: true);
    }

    public function formFailureUrl(string $initiatingUrl, string $reference): string
    {
        $url = new Uri($initiatingUrl);
        $url->query()->merge([CheckoutUrlValidator::FORM_FAILURE_QUERY_KEY => $reference]);

        return $url->toString();
    }

    public function checkoutResultUrl(string $destinationUrl, string $reference): string
    {
        $url = new Uri($destinationUrl);
        $url->query()->merge([CheckoutUrlValidator::RESULT_QUERY_KEY => $reference]);

        return $url->toString();
    }

    public function localizedSiteUrl(?string $languageCode): string
    {
        if ($this->kirby->multilang()) {
            // A saved attempt's language may have been removed since creation.
            $languageCode = $this->kirby->language($languageCode)?->code()
                ?? $this->kirby->defaultLanguage()?->code();
        } else {
            $languageCode = null;
        }

        return $this->kirby->site()->url($languageCode);
    }

    public static function resultDestinationUrl(Uri $requestUrl): string
    {
        // Compare the destination without changing the request URL shared by templates and snippets.
        $query = A::without($requestUrl->query()->toArray(), CheckoutUrlValidator::RESULT_QUERY_KEY);

        return $requestUrl->clone(['query' => $query])->toString();
    }

    public static function normalizedDestinationUrl(string $url): string
    {
        return (new Uri($url))->toString();
    }

    private function resultUrl(string $path, SessionRequestContext $sessionRequestContext, bool $includeSessionId): string
    {
        $url = $this->localizedUrl($path, $sessionRequestContext->languageCode())
            . '?' . self::ORDER_QUERY_KEY . '=' . rawurlencode($sessionRequestContext->order()->pageUuid());

        if ($includeSessionId) {
            // Stripe replaces this exact unencoded placeholder after creating the Session, so it must not pass through URL encoding.
            // https://docs.stripe.com/payments/checkout/custom-success-page?payment-ui=stripe-hosted
            $url .= '&' . self::SESSION_ID_QUERY_KEY . '=' . self::SESSION_ID_PLACEHOLDER;
        }

        return $url;
    }

    private function localizedUrl(string $path, ?string $languageCode): string
    {
        return rtrim($this->localizedSiteUrl($languageCode), '/') . '/' . $path;
    }
}
