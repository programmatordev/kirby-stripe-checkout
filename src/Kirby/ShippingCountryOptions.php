<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Collator;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingZone;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingZoneScope;
use ProgrammatorDev\StripeCheckout\Shipping\StripeShippingCountryRegistry;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use Symfony\Component\Intl\Countries;
use Throwable;

/** @internal Lists localized shipping countries for Checkout and the Panel. */
final readonly class ShippingCountryOptions
{
    private string $languageCode;

    public function __construct(
        private App $kirby,
        ?string $languageCode = null,
    ) {
        $this->languageCode = $languageCode ?? $kirby->languageCode() ?? 'en';
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return $this->forCodes((new StripeShippingCountryRegistry())->codes());
    }

    /**
     * @param list<ShippingZone> $shippingZones
     * @return array<string, string>
     */
    public function forCheckout(array $shippingZones, bool $customShippingResolver): array
    {
        if ($customShippingResolver) {
            // A replacement resolver decides eligibility for the actual purchase.
            return $this->all();
        }

        $countries = [];

        foreach ($shippingZones as $zone) {
            if ($zone->scope() === ShippingZoneScope::Fallback) {
                return $this->all();
            }

            foreach ($zone->countries() as $country) {
                $countries[$country] = true;
            }
        }

        return $this->forCodes(array_keys($countries));
    }

    /**
     * The registry and validated shipping zones provide the supported codes.
     *
     * @param list<string> $countryCodes
     * @return array<string, string>
     */
    private function forCodes(array $countryCodes): array
    {
        $options = [];

        foreach ($countryCodes as $countryCode) {
            try {
                $name = Countries::getName($countryCode, $this->languageCode);
            } catch (Throwable) {
                $name = $countryCode;
            }

            if ($name === $countryCode) {
                // Symfony Intl does not label every special country code that Stripe accepts, so bundled translations cover those gaps.
                $name = $this->fallbackCountryName($countryCode);
            }

            $options[$countryCode] = $name;
        }

        (new Collator($this->languageCode))->asort($options, Collator::SORT_STRING);

        return $options;
    }

    private function fallbackCountryName(string $countryCode): string
    {
        $key = Catalogue::PREFIX . 'settings.shippingZones.countries.' . strtolower($countryCode);
        $translation = $this->kirby->translation($this->languageCode);

        // A site language such as pt can use the region-specific bundled translation.
        return $translation->get($key)
            ?? $this->kirby->translation($translation->locale())->get($key)
            ?? $this->kirby->translation('en')->get($key)
            ?? $countryCode;
    }
}
