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
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/**
 * Issues private form data using native browser facts, without resolving a purchase.
 *
 * @internal
 */
final class CheckoutBootstrapFactory
{
    /** @param Closure(): ?Cart $currentCart */
    public function __construct(
        private readonly App $kirby,
        private readonly Configuration $configuration,
        private readonly SessionRequestContextFactory $requestContextFactory,
        private readonly CheckoutUrlBuilder $checkoutUrlBuilder,
        private readonly Closure $currentCart,
        private readonly BrowserAttemptStore $browserAttemptStore,
        private readonly CheckoutFormResultStore $formResultStore,
    ) {}

    public function create(
        CheckoutSource $checkoutSource,
        ?string $resumablePageUuid = null,
        ?string $formId = null,
    ): CheckoutBootstrap {
        $this->requireReadyConfiguration();

        // Bind exactly the selections displayed by this request, even if another tab has since edited the Cart.
        $cartSnapshot = null;

        if ($checkoutSource === CheckoutSource::Cart) {
            $cartSnapshot = ($this->currentCart)()?->snapshot() ?? throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        $uiMode = $this->configuration->settings()->uiMode();
        $languageCode = $this->kirby->languageCode();
        // Only a GET URL is a safe browser return target; do not read body or Referer destinations.
        $request = $this->kirby->request();
        $requestUrl = $request->method() === 'GET' ? $request->url() : null;
        $initiatingUrl = $this->requestContextFactory->initiatingUrl($languageCode, $requestUrl?->toString());
        $now = new DateTimeImmutable();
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
        $reference = $requestUrl?->query()->get(CheckoutUrlValidator::FORM_RESULT_QUERY_KEY);
        $formResult = is_string($reference) ? $this->formResultStore->find($reference, $now) : null;
        $error = null;
        $canSubmit = true;
        $checkoutSubmissionInput = null;
        $attemptToken = null;

        // A changed Cart can still show the previous error while receiving its own action.
        if ($formResult !== null && $formResult->context->matches($browserAttemptContext, $initiatingUrl)) {
            $error = $formResult->error;

            try {
                $attemptToken = $this->browserAttemptStore->loadByToken(
                    attemptToken: $formResult->attemptToken,
                    browserAttemptContext: $browserAttemptContext,
                    checkedAt: $now,
                )->token();
                $canSubmit = $formResult->decision->canSubmit();

                if ($formResult->retryInput?->checkoutSource() === $checkoutSource) {
                    $checkoutSubmissionInput = $formResult->retryInput;
                }
            } catch (CheckoutInputException $failure) {
                // Reuse and Stop both protect an existing purchase. Keep the invalid token to prevent a second one.
                if (
                    $failure->errorCode() === CheckoutErrorCode::ATTEMPT_TOKEN_INVALID
                    && $formResult->decision !== CheckoutRecoveryDecision::Fresh
                ) {
                    $attemptToken = $formResult->attemptToken;
                    $canSubmit = false;
                }
            }
        } elseif ($uiMode === UiMode::Embedded && $resumablePageUuid !== null) {
            $browserAttempt = $this->browserAttemptStore->findAcceptedAttemptForOrder($resumablePageUuid, $browserAttemptContext, $now);

            if ($browserAttempt === null) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            $attemptToken = $browserAttempt->token();
            $checkoutSubmissionInput = $browserAttempt->acceptedInput();
        }

        $attemptToken ??= $this->browserAttemptStore->issue(
            context: $browserAttemptContext,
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
            publishableKey: $uiMode === UiMode::Embedded ? $this->configuration->stripe()->publishableKey() : null,
            error: $error,
            submissionInput: $checkoutSubmissionInput,
            canSubmit: $canSubmit,
        );
    }

    private function requireReadyConfiguration(): void
    {
        if ($this->configuration->settings()->currency() === null) {
            throw new ConfigurationException(ConfigurationErrorCode::REQUIRED_MISSING, 'settings.currency');
        }

        $stripe = $this->configuration->stripe();

        if ($stripe->hasSecretKey() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.secretKey');
        }

        if ($stripe->hasWebhookSecret() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.webhookSecret');
        }

        if ($this->configuration->settings()->uiMode() === UiMode::Embedded && $stripe->hasPublishableKey() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.publishableKey');
        }
    }
}
