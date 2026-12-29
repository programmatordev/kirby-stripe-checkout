<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

use LogicException;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @internal The store settings that must still match an existing purchase. */
final readonly class CheckoutSettings
{
    public UiMode $uiMode;
    public ?string $currency;

    public function __construct(
        public Setting $uiModeSetting,
        public Setting $currencySetting,
    ) {
        $uiMode = $uiModeSetting->value();
        $currency = $currencySetting->value();

        if (is_string($uiMode) === false || ($currency !== null && is_string($currency) === false)) {
            throw new LogicException('Expected a resolved Checkout mode and optional currency.');
        }

        $this->uiMode = UiMode::from($uiMode);
        $this->currency = $currency;
    }

    public function requireCurrency(): string
    {
        return $this->currency ?? throw new ConfigurationException(ConfigurationErrorCode::REQUIRED_MISSING, 'settings.currency');
    }

    /** A reopened form still needs to present Checkout, even when the Order already contains the full Stripe request. */
    public function requirePresentation(StripeConfiguration $stripeConfiguration): ?string
    {
        $this->requireCurrency();
        $stripeConfiguration->requireMatchingKeyModes();

        if ($stripeConfiguration->hasSecretKey() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.secretKey');
        }

        return $this->uiMode === UiMode::Embedded ? $stripeConfiguration->requirePublishableKey() : null;
    }
}
