<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;

/** @internal */
final readonly class DirectSubmissionFactory
{
    public function __construct(private BrowserAttemptStore $browserAttemptStore) {}

    public function create(
        CheckoutPreparationFactory $checkoutPreparationFactory,
        CheckoutSubmissionInput $checkoutSubmissionInput,
        BrowserAttempt $browserAttempt,
        CheckoutDestinations $destinations,
        DateTimeImmutable $acceptedAt,
        bool $issueNewAttempt = false,
    ): CheckoutSubmission {
        $newPurchase = $checkoutPreparationFactory->newPurchase(
            selection: $checkoutSubmissionInput->directSelection(),
            browserAttemptContext: $browserAttempt->context(),
            destinations: $destinations,
        );

        // A rejected selection must not consume a browser slot or evict another form.
        if ($issueNewAttempt) {
            $browserAttempt = $this->browserAttemptStore->issue($browserAttempt->context(), $browserAttempt->initiatingUrl(), $acceptedAt);
            $checkoutSubmissionInput = $checkoutSubmissionInput->withAttemptToken($browserAttempt->token());
        }

        $browserAttempt = $this->browserAttemptStore->bindAttempt(
            checkoutSubmissionInput: $checkoutSubmissionInput,
            browserAttemptContext: $browserAttempt->context(),
            boundAt: $acceptedAt,
            attemptBinding: $newPurchase->attemptBinding,
        );

        return new CheckoutSubmission($browserAttempt, $newPurchase);
    }
}
