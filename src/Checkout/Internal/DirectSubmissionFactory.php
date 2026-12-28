<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;

/** @internal */
final readonly class DirectSubmissionFactory
{
    public function __construct(
        private CheckoutResolver $checkoutResolver,
        private CheckoutPreparationFactory $checkoutPreparationFactory,
        private BrowserAttemptStore $browserAttemptStore,
    ) {}

    public function create(
        CheckoutSubmissionInput $checkoutSubmissionInput,
        BrowserAttempt $browserAttempt,
        CheckoutDestinations $destinations,
        DateTimeImmutable $acceptedAt,
        bool $issueNewAttempt = false,
    ): CheckoutSubmission {
        $directSelection = $checkoutSubmissionInput->directSelection();
        $shippingContext = $this->checkoutResolver->directShippingContext($directSelection->shippingCountry);
        $newPurchase = $this->checkoutPreparationFactory->newPurchase(
            selection: $directSelection,
            browserAttemptContext: $browserAttempt->context(),
            destinations: $destinations,
            checkoutContext: $this->checkoutResolver->directCheckoutContext($directSelection),
            shippingContext: $shippingContext,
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
            attemptBinding: $newPurchase->binding,
        );

        return new CheckoutSubmission($browserAttempt, $newPurchase);
    }
}
