<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

/**
 * Carries normalized configuration inside one operation-scoped service graph.
 *
 * @internal
 */
final class Configuration
{
    /**
     * @param array<string, array<string, string>> $translations
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly bool $hasSettingsPage,
        private readonly StripeConfiguration $stripe,
        private readonly array $translations,
        private readonly ProductConfiguration $products,
        private readonly ShippingConfiguration $shipping,
        private readonly bool $cartEnabled,
        private readonly HousekeepingConfiguration $housekeeping,
    ) {}

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function hasSettingsPage(): bool
    {
        return $this->hasSettingsPage;
    }

    public function cartEnabled(): bool
    {
        return $this->cartEnabled;
    }

    public function housekeeping(): HousekeepingConfiguration
    {
        return $this->housekeeping;
    }

    public function stripe(): StripeConfiguration
    {
        return $this->stripe;
    }

    public function products(): ProductConfiguration
    {
        return $this->products;
    }

    public function shipping(): ShippingConfiguration
    {
        return $this->shipping;
    }

    /** @return array<string, array<string, string>> */
    public function translations(): array
    {
        return $this->translations;
    }
}
