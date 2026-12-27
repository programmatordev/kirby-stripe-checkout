<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;

/** @internal */
final readonly class DirectSubmissionFactory
{
    public function __construct(
        private CheckoutResolver $checkoutResolver,
        private CheckoutPreparationFactory $checkoutPreparationFactory,
        private BrowserAttemptStore $browserAttemptStore,
        private CheckoutSessionCreator $checkoutSessionCreator,
    ) {}

    public function create(
        CheckoutSubmissionInput $checkoutSubmissionInput,
        BrowserAttempt $browserAttempt,
        DateTimeImmutable $acceptedAt,
        ?SavedPurchase $originalPurchase = null,
    ): CheckoutSubmission {
        // Even a validation error can issue fresh form data, so verify the original purchase first.
        if ($originalPurchase !== null) {
            $checkoutStatus = $this->checkoutSessionCreator->verifiedCheckoutStatus($originalPurchase, $browserAttempt);

            if (in_array($checkoutStatus, [CheckoutStatus::Open, CheckoutStatus::Expired, CheckoutStatus::CreationFailed], true) === false) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }
        }

        $directSelection = $checkoutSubmissionInput->directSelection();
        $shippingContext = $this->checkoutResolver->directShippingContext($directSelection->shippingCountry);
        $newPurchase = $this->checkoutPreparationFactory->newPurchase(
            selection: $directSelection,
            browserAttemptContext: $browserAttempt->context(),
            checkoutContext: $this->checkoutResolver->directCheckoutContext($directSelection),
            shippingContext: $shippingContext,
        );

        // A rejected selection must not consume a browser slot or evict another form.
        if ($originalPurchase !== null) {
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
