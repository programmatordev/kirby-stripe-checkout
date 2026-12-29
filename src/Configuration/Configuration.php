<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @internal The store settings and Stripe credentials used together by Checkout. */
final readonly class Configuration
{
    public function __construct(
        private Settings $settings,
        private StripeConfiguration $stripeConfiguration,
    ) {}

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function stripe(): StripeConfiguration
    {
        return $this->stripeConfiguration;
    }

    /** Returns the publishable key for Embedded forms. A submission must pass the same checks before any new purchase. */
    public function requireNewPurchase(): ?string
    {
        $publishableKey = $this->settings->checkoutSettings()->requirePresentation($this->stripeConfiguration);

        if ($this->stripeConfiguration->hasWebhookSecret() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.webhookSecret');
        }

        return $publishableKey;
    }
}
