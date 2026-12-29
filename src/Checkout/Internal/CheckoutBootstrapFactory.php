<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Configuration\CheckoutSettings;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;

/**
 * Issues private form data using native browser facts, without resolving a purchase.
 *
 * @internal
 */
final class CheckoutBootstrapFactory
{
    /**
     * @param Closure(): Configuration $checkoutConfiguration
     * @param Closure(): StripeConfiguration $presentationCredentials
     * @param Closure(): ?Cart $currentCart
     */
    public function __construct(
        private readonly App $kirby,
        private readonly CheckoutSettings $checkoutSettings,
        private readonly Closure $checkoutConfiguration,
        private readonly Closure $presentationCredentials,
        private readonly SessionRequestContextFactory $sessionRequestContextFactory,
        private readonly CheckoutUrlBuilder $checkoutUrlBuilder,
        private readonly Closure $currentCart,
        private readonly BrowserAttemptStore $browserAttemptStore,
        private readonly CheckoutFormFailureStore $checkoutFormFailureStore,
    ) {}

    public function create(
        CheckoutSource $checkoutSource,
        ?string $resumablePageUuid = null,
        ?string $formId = null,
    ): CheckoutBootstrap {
        $uiMode = $this->checkoutSettings->uiMode;
        $languageCode = $this->kirby->languageCode();
        // Only a GET URL is a safe browser return target. Do not read body or Referer destinations.
        $request = $this->kirby->request();
        $requestUrl = $request->method() === 'GET' ? $request->url() : null;
        $reference = $requestUrl?->query()->get(CheckoutUrlValidator::FORM_FAILURE_QUERY_KEY);
        $now = new DateTimeImmutable();
        $checkoutFormFailure = is_string($reference) ? $this->checkoutFormFailureStore->find($reference, $now) : null;
        $hasReturn = $resumablePageUuid !== null || $checkoutFormFailure !== null;

        // Ordinary forms must fail before opening a browser session or clearing a completed Cart.
        if ($hasReturn === false) {
            $publishableKey = ($this->checkoutConfiguration)()->requireNewPurchase();
        }

        // Bind exactly the selections displayed by this request, even if another tab has since edited the Cart.
        $cartSnapshot = null;

        if ($checkoutSource === CheckoutSource::Cart) {
            $cartSnapshot = ($this->currentCart)()?->snapshot() ?? throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        $initiatingUrl = $this->sessionRequestContextFactory->initiatingUrl($languageCode, $requestUrl?->toString());
        $csrf = (string) $this->kirby->csrf();
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
            languageCode: $languageCode,
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: $csrf,
            cart: $cartSnapshot,
            formId: $formId,
        );
        $checkoutFormFailure = $checkoutFormFailure?->forForm($browserAttemptContext, $initiatingUrl);
        $canSubmit = true;
        $checkoutSubmissionInput = null;
        $attemptToken = null;

        if ($checkoutFormFailure !== null) {
            try {
                $attemptToken = $this->browserAttemptStore->loadByToken(
                    attemptToken: $checkoutFormFailure->attemptToken,
                    browserAttemptContext: $browserAttemptContext,
                    checkedAt: $now,
                )->token();
                $canSubmit = $checkoutFormFailure->decision->canSubmit();

                if ($checkoutFormFailure->retryInput?->checkoutSource() === $checkoutSource) {
                    $checkoutSubmissionInput = $checkoutFormFailure->retryInput;
                }
            } catch (CheckoutInputException $failure) {
                // Reuse and Stop both protect an existing purchase. Keep the invalid token to prevent a second one.
                if (
                    $failure->errorCode() === CheckoutErrorCode::ATTEMPT_TOKEN_INVALID
                    && $checkoutFormFailure->decision !== CheckoutRecoveryDecision::Fresh
                ) {
                    $attemptToken = $checkoutFormFailure->attemptToken;
                    $canSubmit = false;
                }
            }
        } elseif ($resumablePageUuid !== null) {
            $browserAttempt = $this->browserAttemptStore->findAcceptedAttemptForOrder($resumablePageUuid, $browserAttemptContext, $now);

            if ($browserAttempt === null) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            $attemptToken = $browserAttempt->token();
            $checkoutSubmissionInput = $browserAttempt->acceptedInput();
        }

        if ($hasReturn) {
            $publishableKey = $attemptToken === null || $checkoutFormFailure?->decision === CheckoutRecoveryDecision::Fresh
                ? ($this->checkoutConfiguration)()->requireNewPurchase()
                : $this->checkoutSettings->requirePresentation(($this->presentationCredentials)());
        }

        $attemptToken ??= $this->browserAttemptStore->issue(
            browserAttemptContext: $browserAttemptContext,
            initiatingUrl: $initiatingUrl,
            issuedAt: $now,
        )->token();

        return new CheckoutBootstrap(
            uiMode: $uiMode,
            checkoutSource: $checkoutSource,
            actionUrl: $this->checkoutUrlBuilder->submissionUrl($languageCode),
            csrf: $csrf,
            attemptToken: $attemptToken,
            cartRevision: $cartSnapshot?->revision(),
            publishableKey: $publishableKey,
            error: $checkoutFormFailure?->checkoutError,
            submissionInput: $checkoutSubmissionInput,
            canSubmit: $canSubmit,
        );
    }
}
