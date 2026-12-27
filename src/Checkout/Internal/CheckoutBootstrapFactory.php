<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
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
    public function __construct(
        private readonly App $kirby,
        private readonly Configuration $configuration,
        private readonly SessionRequestContextFactory $requestContextFactory,
        private readonly CheckoutUrlBuilder $checkoutUrlBuilder,
        private readonly CompletedCheckoutCartClearer $completedCheckoutCartClearer,
        private readonly BrowserAttemptStore $browserAttemptStore,
        private readonly CheckoutFormResultStore $formResultStore,
    ) {}

    public function create(
        CheckoutSource $checkoutSource,
        ?string $resumablePageUuid = null,
    ): CheckoutBootstrap {
        $this->requireReadyConfiguration();

        if ($checkoutSource === CheckoutSource::Cart && $this->configuration->cartEnabled() === false) {
            throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        $uiMode = $this->configuration->settings()->uiMode();
        $languageCode = $this->kirby->languageCode();
        // Only a GET URL is a safe browser return target; do not read body or Referer destinations.
        $request = $this->kirby->request();
        $requestUrl = $request->method() === 'GET' ? $request->url() : null;
        $initiatingUrl = $this->requestContextFactory->initiatingUrl($languageCode, $requestUrl?->toString());
        $now = new DateTimeImmutable();
        // Apply locally reconciled completion before issuing an action that could bind the stale Cart.
        // Capture saved input without invoking product or shipping resolvers just to render a form.
        $cartSnapshot = $checkoutSource === CheckoutSource::Cart
            ? $this->completedCheckoutCartClearer->clearIfCheckoutCompleted($now)
            : null;
        $csrf = (string) $this->kirby->csrf();
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
            languageCode: $languageCode,
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: $csrf,
            cart: $cartSnapshot,
        );
        $reference = $requestUrl?->query()->get(CheckoutUrlValidator::FORM_RESULT_QUERY_KEY);
        $formResult = is_string($reference) ? $this->formResultStore->find($reference, $now) : null;
        $error = null;
        $checkoutSubmissionInput = null;
        $browserAttempt = null;

        // A matching result may show its error even when its exact retry is no longer valid.
        // In that case the page receives a fresh action instead of reviving stale authority.
        if ($formResult !== null && $formResult->context()->matches($browserAttemptContext, $initiatingUrl)) {
            $error = $formResult->error();
            $checkoutSubmissionInput = $formResult->retryInput();

            if ($checkoutSubmissionInput !== null) {
                if ($checkoutSubmissionInput->checkoutSource() !== $checkoutSource) {
                    $checkoutSubmissionInput = null;
                } else {
                    try {
                        $browserAttempt = $this->browserAttemptStore->loadByToken(
                            attemptToken: $checkoutSubmissionInput->attemptToken(),
                            browserAttemptContext: $browserAttemptContext,
                            checkedAt: $now,
                        );
                    } catch (CheckoutInputException) {
                        $checkoutSubmissionInput = null;
                    }
                }
            }
        }

        if ($browserAttempt === null && $error === null && $uiMode === UiMode::Embedded && $resumablePageUuid !== null) {
            $browserAttempt = $this->browserAttemptStore->findAcceptedAttemptForOrder($resumablePageUuid, $browserAttemptContext, $now);

            if ($browserAttempt === null) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            $checkoutSubmissionInput = $browserAttempt->acceptedInput();
        }

        $browserAttempt ??= $this->browserAttemptStore->issue(
            context: $browserAttemptContext,
            initiatingUrl: $initiatingUrl,
            issuedAt: $now,
        );

        return new CheckoutBootstrap(
            uiMode: $uiMode,
            checkoutSource: $checkoutSource,
            actionUrl: $this->checkoutUrlBuilder->submissionUrl($languageCode),
            csrf: $csrf,
            attemptToken: $browserAttempt->token(),
            cartRevision: $cartSnapshot?->revision(),
            publishableKey: $uiMode === UiMode::Embedded ? $this->configuration->stripe()->publishableKey() : null,
            error: $error,
            submissionInput: $checkoutSubmissionInput,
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
