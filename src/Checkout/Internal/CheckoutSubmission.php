<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

/**
 * The accepted browser action and either its saved Order or the facts needed to create one.
 *
 * @internal
 */
final readonly class CheckoutSubmission
{
    public function __construct(
        private CheckoutSubmissionInput $input,
        private BrowserAttempt $attempt,
        private NewPurchase|SavedPurchase $purchase,
    ) {}

    public function attempt(): BrowserAttempt
    {
        return $this->attempt;
    }

    public function purchase(): NewPurchase|SavedPurchase
    {
        return $this->purchase;
    }

    /** Exact normalized form input for retrying this already accepted action. */
    public function retryInput(): CheckoutSubmissionInput
    {
        // A competing Cart tab may have won with a different token.
        return $this->attempt->acceptedInput() ?? $this->input;
    }
}
