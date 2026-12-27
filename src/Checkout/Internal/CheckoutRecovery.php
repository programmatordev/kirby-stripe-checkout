<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

/** @internal The decision applies to the attempt accepted by the server, which can differ from the submitted form. */
final readonly class CheckoutRecovery
{
    public function __construct(
        public BrowserAttempt $browserAttempt,
        public CheckoutRecoveryDecision $decision,
        private CheckoutSubmissionInput $submittedInput,
    ) {}

    public function attemptTokenChanged(): bool
    {
        return $this->browserAttempt->token()->value() !== $this->submittedInput->attemptToken()->value();
    }

    public function retryInput(): ?CheckoutSubmissionInput
    {
        // A stopped purchase must keep its binding so the redirect cannot issue a competing action.
        return $this->decision === CheckoutRecoveryDecision::Fresh
            ? null
            : $this->submittedInput->withAttemptToken($this->browserAttempt->token());
    }
}
