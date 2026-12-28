<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Cms\App;
use Kirby\Exception\NotFoundException;
use Kirby\Http\Url;
use Kirby\Uuid\Uuid;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @internal Resolves the active destinations independently so Diagnostics can report both problems at once. */
final readonly class CheckoutDestinationResolver
{
    private string $siteUrl;

    /** @var array<string, string|null> */
    private array $activeDestinations;

    private bool $requiresHttps;

    public function __construct(
        private App $kirby,
        Configuration $configuration,
        private ?string $languageCode,
    ) {
        $this->requiresHttps = $configuration->stripe()->secretKeyMode() !== CredentialMode::Test;
        // Stripe returns to this site even when both configured destinations are external.
        $this->siteUrl = CheckoutUrlValidator::normalize(
            value: $kirby->site()->url($languageCode),
            requiresHttps: $this->requiresHttps,
            path: 'site.url',
        );

        $settings = $configuration->settings();
        $activeDestinations = ['successDestination' => $settings->successDestination()];

        if ($settings->uiMode() === UiMode::Hosted) {
            $activeDestinations['cancelDestination'] = $settings->cancelDestination();
        } else {
            $activeDestinations['returnDestination'] = $settings->returnDestination();
        }

        $this->activeDestinations = $activeDestinations;
    }

    /** @return list<string> */
    public function activeNames(): array
    {
        return array_keys($this->activeDestinations);
    }

    public function resolveAll(): CheckoutDestinations
    {
        $destinations = [];

        foreach ($this->activeNames() as $name) {
            $destinations[$name] = $this->resolve($name) ?? $this->siteUrl;
        }

        return new CheckoutDestinations(
            successDestination: $destinations['successDestination'],
            cancelDestination: $destinations['cancelDestination'] ?? null,
            returnDestination: $destinations['returnDestination'] ?? null,
        );
    }

    /** Only an unavailable Page returns null, distinguishing a fallback from a selected homepage. */
    public function resolve(string $name): ?string
    {
        $value = $this->activeDestinations[$name];

        if ($value === null) {
            throw new ConfigurationException(ConfigurationErrorCode::REQUIRED_MISSING, 'settings.' . $name);
        }

        if (str_starts_with($value, '//')) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.' . $name);
        }

        if (str_starts_with($value, '/')) {
            $value = Url::makeAbsolute($value, $this->siteUrl);
        } elseif (Uuid::is($value, 'page')) {
            try {
                $page = $this->kirby->page($value, drafts: false);
            } catch (NotFoundException) {
                // With UUID indexing disabled, Kirby throws on a cache miss in debug mode.
                return null;
            }

            // UUID lookup can still return a draft even with drafts disabled.
            if ($page === null || $page->isPublished() === false) {
                return null;
            }

            $value = $page->url($this->languageCode);
        }

        return CheckoutUrlValidator::normalize(
            value: $value,
            requiresHttps: $this->requiresHttps,
            path: 'settings.' . $name,
        );
    }
}
