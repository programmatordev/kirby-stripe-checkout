<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

/** @internal The store settings and Stripe credentials used together by Checkout. */
final readonly class Configuration
{
    public function __construct(
        private Settings $settings,
        private StripeConfiguration $stripe,
    ) {
        $stripe->requireMatchingKeyModes();
    }

    public function settings(): Settings
    {
        return $this->settings;
    }

    public function stripe(): StripeConfiguration
    {
        return $this->stripe;
    }
}
