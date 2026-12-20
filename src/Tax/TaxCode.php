<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Tax;

use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;

/**
 * Represents a product tax classification and optional Stripe catalogue facts.
 * A code carries no fixed rate: Stripe applies jurisdiction-specific rules using the customer location and the merchant's tax setup and active registrations.
 * Catalogue membership alone does not guarantee applicability or tax collection.
 * https://docs.stripe.com/tax/checkout/page
 */
final readonly class TaxCode
{
    public function __construct(
        private string $id,
        private string $label = '',
        private string $providerName = '',
        private string $providerDescription = '',
        private bool $confirmed = false,
        private ?bool $requiresPerformanceLocation = null,
    ) {
        // IDs are opaque; confirmation requires the exact ID from the catalogue.
        // https://docs.stripe.com/api/tax_codes
        if (
            $this->id === ''
            || TextValidator::isUtf8($this->id) === false
            || TextValidator::isSingleLine($this->label) === false
            || TextValidator::isSingleLine($this->providerName) === false
            || TextValidator::isUtf8($this->providerDescription) === false
            || ($this->confirmed && trim($this->providerName) === '')
        ) {
            throw new InvalidProductException(TaxErrorCode::CODE_INVALID);
        }
    }

    public function id(): string
    {
        return $this->id;
    }

    public function label(): string
    {
        return $this->label !== '' ? $this->label : ($this->providerName !== '' ? $this->providerName : $this->id);
    }

    public function providerName(): string
    {
        return $this->providerName;
    }

    public function providerDescription(): string
    {
        return $this->providerDescription;
    }

    /**
     * Reports attached catalogue facts, not current membership or tax readiness.
     * Product and variant taxCode() reads check membership independently, even when this is true.
     */
    public function isConfirmed(): bool
    {
        return $this->confirmed;
    }

    /** Null means no requirement metadata is attached; this does not inspect the Session filter. */
    public function requiresPerformanceLocation(): ?bool
    {
        return $this->requiresPerformanceLocation;
    }
}
