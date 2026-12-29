<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;

/**
 * Preserves the form's original attempt even when a changed Direct selection receives a new token.
 * CheckoutSubmission carries the accepted attempt for Hosted retries and Embedded resume.
 *
 * @internal
 */
final readonly class CheckoutSubmissionAuthorization
{
    public function __construct(
        private CheckoutSubmissionInput $checkoutSubmissionInput,
        private BrowserAttempt $browserAttempt,
        private ?CartSnapshot $cartSnapshot,
    ) {}

    public function input(): CheckoutSubmissionInput
    {
        return $this->checkoutSubmissionInput;
    }

    public function attempt(): BrowserAttempt
    {
        return $this->browserAttempt;
    }

    public function changesDirectSelection(): bool
    {
        return $this->browserAttempt->conflictsWithDirectInput($this->checkoutSubmissionInput);
    }

    public function cart(): CartSnapshot
    {
        return $this->cartSnapshot ?? throw new \LogicException('Cart Checkout requires a submitted Cart.');
    }
}
