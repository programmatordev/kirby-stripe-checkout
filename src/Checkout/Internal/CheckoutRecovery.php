<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;

/** @internal The attempt to return to the browser after an authorized failure. */
final readonly class CheckoutRecovery
{
    public function __construct(
        public BrowserAttempt $browserAttempt,
        public CheckoutRecoveryDecision $decision,
        public CheckoutSubmissionInput $submittedInput,
        public bool $completedDuringValidation = false,
    ) {}

    public function hostedFormDecision(): CheckoutRecoveryDecision
    {
        // Another tab completed the Cart before this form bound a purchase.
        // Stop the stale submission, but let the redirected page start a new Cart even if the unused token is evicted.
        if (
            $this->decision === CheckoutRecoveryDecision::Stop
            && $this->submittedInput->checkoutSource() === CheckoutSource::Cart
            && $this->browserAttempt->boundAt() === null
        ) {
            return CheckoutRecoveryDecision::Fresh;
        }

        return $this->decision;
    }

    public function retryInput(?CheckoutSubmissionInput $previousRetryInput): ?CheckoutSubmissionInput
    {
        // The Cart revision is already verified when the browser attempt is loaded.
        if ($this->decision === CheckoutRecoveryDecision::Fresh || $this->submittedInput->checkoutSource() === CheckoutSource::Cart) {
            return null;
        }

        if ($this->browserAttempt->conflictsWithDirectInput($this->submittedInput)) {
            // Hosted forms submit restored items as hidden fields.
            // Restoring them after a retryable lookup failure would replace the shopper's edit with the original selection.
            return $this->decision === CheckoutRecoveryDecision::Stop ? $previousRetryInput : null;
        }

        return $this->submittedInput->withAttemptToken($this->browserAttempt->token());
    }
}
