<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Configuration\CheckoutSettings;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use Throwable;

/**
 * Authorizes one submission and identifies a saved Order before resolving a new purchase.
 * The HTTP edge supplies parsed input after verifying transport, CSRF and origin requirements.
 *
 * @internal
 */
final readonly class CheckoutSubmissionResolver
{
    /**
     * @param Closure(): Configuration $checkoutConfiguration
     * @param Closure(): CheckoutPreparationFactory $checkoutPreparationFactory
     */
    public function __construct(
        private App $kirby,
        private CheckoutSettings $checkoutSettings,
        private Closure $checkoutConfiguration,
        private Closure $checkoutPreparationFactory,
        private SessionRequestContextFactory $sessionRequestContextFactory,
        private BrowserAttemptStore $browserAttemptStore,
        private OrderPageStore $orderPageStore,
        private CheckoutSessionCreator $checkoutSessionCreator,
        private CheckoutSubmissionInput $checkoutSubmissionInput,
        private CartSubmissionFactory|DirectSubmissionFactory $submissionFactory,
    ) {}

    public function authorize(DateTimeImmutable $checkedAt): CheckoutSubmissionAuthorization
    {
        $checkoutSubmissionInput = $this->checkoutSubmissionInput;
        $cartSnapshot = $this->submissionFactory instanceof CartSubmissionFactory
            ? $this->submissionFactory->submittedCart($checkoutSubmissionInput->cartRevision())
            : null;
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: $checkoutSubmissionInput->checkoutSource(),
            uiMode: $this->checkoutSettings->uiMode,
            languageCode: $this->kirby->languageCode(),
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: (string) $this->kirby->csrf(),
            cart: $cartSnapshot,
        );

        // Verify browser authority before product and shipping callbacks can run.
        $browserAttempt = $this->browserAttemptStore->loadByToken($checkoutSubmissionInput->attemptToken(), $browserAttemptContext, $checkedAt);

        return new CheckoutSubmissionAuthorization(
            checkoutSubmissionInput: $checkoutSubmissionInput,
            browserAttempt: $browserAttempt,
            cartSnapshot: $cartSnapshot,
        );
    }

    public function resolve(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        $checkoutSubmissionInput = $checkoutSubmissionAuthorization->input();
        $browserAttempt = $checkoutSubmissionAuthorization->attempt();
        $originalPurchase = null;

        if ($browserAttempt->boundAt() !== null) {
            $pageUuid = OrderData::pageUuid($browserAttempt->token()->orderUuid());
            $orderData = $this->orderPageStore->orderData($pageUuid);

            if ($checkoutSubmissionAuthorization->changesDirectSelection()) {
                if ($orderData === null) {
                    throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
                }

                $originalPurchase = new SavedPurchase($orderData);
            } elseif ($orderData !== null) {
                // Retries keep the saved request and destinations even if the store has changed.
                return new CheckoutSubmission($browserAttempt, new SavedPurchase($orderData));
            } elseif ($browserAttempt->orderPersisted()) {
                // A temporarily unavailable Order must never be recreated under the same token.
                throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }
        }

        // A changed Direct selection starts a new purchase.
        // Check the store before looking up the original Session or any Stripe Prices.
        $configuration = ($this->checkoutConfiguration)();
        $configuration->requireNewPurchase();
        $destinations = $this->sessionRequestContextFactory->destinations($configuration, $browserAttempt->context()->languageCode());
        $checkoutPreparationFactory = ($this->checkoutPreparationFactory)();

        if ($this->submissionFactory instanceof CartSubmissionFactory) {
            return $this->submissionFactory->create(
                checkoutPreparationFactory: $checkoutPreparationFactory,
                checkoutSubmissionInput: $checkoutSubmissionInput,
                browserAttemptContext: $browserAttempt->context(),
                cartSnapshot: $checkoutSubmissionAuthorization->cart(),
                destinations: $destinations,
                acceptedAt: $acceptedAt,
            );
        }

        if ($originalPurchase !== null) {
            $this->assertDirectSelectionCanChange($originalPurchase, $browserAttempt);
        }

        return $this->submissionFactory->create(
            checkoutPreparationFactory: $checkoutPreparationFactory,
            checkoutSubmissionInput: $checkoutSubmissionInput,
            browserAttempt: $browserAttempt,
            destinations: $destinations,
            acceptedAt: $acceptedAt,
            issueNewAttempt: $originalPurchase !== null,
        );
    }

    private function assertDirectSelectionCanChange(SavedPurchase $originalPurchase, BrowserAttempt $browserAttempt): void
    {
        // A changed selection can start a separate purchase while the original Session is open.
        // Check for completion before running product or shipping hooks for the new selection.
        $checkoutStatus = $this->checkoutSessionCreator->verifiedCheckoutStatus($originalPurchase, $browserAttempt);

        if (in_array($checkoutStatus, [CheckoutStatus::Open, CheckoutStatus::Expired, CheckoutStatus::CreationFailed], true) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    public function recoveryAfterFailure(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        ?CheckoutSubmission $checkoutSubmission,
        Throwable $failure,
        DateTimeImmutable $acceptedAt,
    ): CheckoutRecovery {
        $browserAttempt = $checkoutSubmission?->attempt() ?? $checkoutSubmissionAuthorization->attempt();
        $submittedInput = $checkoutSubmissionAuthorization->input();
        $completedDuringValidation = false;

        // A matching submission can save the Order while validation runs, even on an already bound token.
        // A changed Direct selection has its own check against the original purchase.
        if (
            $checkoutSubmission === null
            && $browserAttempt->orderPersisted() === false
            && $checkoutSubmissionAuthorization->changesDirectSelection() === false
        ) {
            $browserAttempt = $this->browserAttemptStore->loadByToken(
                attemptToken: $browserAttempt->token(),
                browserAttemptContext: $browserAttempt->context(),
                checkedAt: $acceptedAt,
            );
            $savedPurchase = $this->checkoutSessionCreator->verifiedSavedPurchase($browserAttempt);

            // Another submission may have bound this token to different Direct choices after authorization.
            $completedDuringValidation = $savedPurchase?->checkoutStatus === CheckoutStatus::Complete
                && $browserAttempt->conflictsWithDirectInput($submittedInput) === false;
            $decision = CheckoutRecoveryDecision::afterValidationFailure($browserAttempt, $savedPurchase, $failure);
        } else {
            $decision = CheckoutRecoveryDecision::afterFailure($checkoutSubmission, $failure);
        }

        // Keep the token for corrections. A Direct edit only gets its own attempt once accepted.
        if (
            $decision === CheckoutRecoveryDecision::Fresh
            && $browserAttempt->boundAt() !== null
            && $browserAttempt->conflictsWithDirectInput($submittedInput) === false
        ) {
            try {
                $browserAttempt = $this->browserAttemptStore->issue(
                    browserAttemptContext: $browserAttempt->context(),
                    initiatingUrl: $browserAttempt->initiatingUrl(),
                    issuedAt: $acceptedAt,
                );
            } catch (CheckoutInputException $error) {
                if ($error->errorCode() !== CheckoutErrorCode::ATTEMPT_LIMIT_REACHED) {
                    throw $error;
                }

                // Keep the original error and return URL, but don't offer the bound token as a fresh attempt.
                $decision = CheckoutRecoveryDecision::Stop;
            }
        }

        return new CheckoutRecovery(
            browserAttempt: $browserAttempt,
            decision: $decision,
            submittedInput: $submittedInput,
            completedDuringValidation: $completedDuringValidation,
        );
    }
}
