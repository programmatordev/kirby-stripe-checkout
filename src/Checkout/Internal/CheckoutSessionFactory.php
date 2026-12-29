<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionRecord;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;
use Stripe\Checkout\Session;

/** Correlates provider Sessions and verifies the data needed to open Checkout. */
final class CheckoutSessionFactory
{
    public function fromRecord(
        CheckoutSessionRecord $checkoutSessionRecord,
        SessionRequestContext $sessionRequestContext,
        SessionRequest $sessionRequest,
        ?bool $liveMode,
    ): CheckoutSession {
        return $this->forPresentation(
            checkoutSessionRecord: $checkoutSessionRecord,
            sessionRequestContext: $sessionRequestContext,
            association: $this->association($checkoutSessionRecord, $sessionRequestContext->order(), $sessionRequest, $liveMode),
        );
    }

    /** The caller has already correlated this Session with the Order and checked any saved association. */
    public function forPresentation(
        CheckoutSessionRecord $checkoutSessionRecord,
        SessionRequestContext $sessionRequestContext,
        CheckoutSessionAssociation $association,
    ): CheckoutSession {
        if (
            $checkoutSessionRecord->expiresAt !== $sessionRequestContext->expiresAt()->getTimestamp()
            || $checkoutSessionRecord->status !== Session::STATUS_OPEN
            || in_array($checkoutSessionRecord->paymentStatus, [
                Session::PAYMENT_STATUS_UNPAID,
                Session::PAYMENT_STATUS_NO_PAYMENT_REQUIRED,
            ], true) === false
        ) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        $this->validatePresentation($checkoutSessionRecord, $sessionRequestContext->uiMode());

        return new CheckoutSession(
            association: $association,
            url: $checkoutSessionRecord->url,
            clientSecret: $checkoutSessionRecord->clientSecret,
        );
    }

    private function validatePresentation(CheckoutSessionRecord $checkoutSessionRecord, UiMode $uiMode): void
    {
        if (($uiMode === UiMode::Hosted) !== ($checkoutSessionRecord->url !== null)) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if (($uiMode === UiMode::Embedded) !== ($checkoutSessionRecord->clientSecret !== null)) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->url !== null && CheckoutUrlValidator::isHostedCheckoutUrl($checkoutSessionRecord->url) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        $clientSecret = $checkoutSessionRecord->clientSecret;

        // Keep the provider secret opaque and reject malformed input rather than silently trimming it.
        if (
            $clientSecret !== null
            && (
                $clientSecret === ''
                || trim($clientSecret) !== $clientSecret
                || strlen($clientSecret) > 2048
                || TextValidator::isSingleLine($clientSecret) === false
            )
        ) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }
    }

    /**
     * Shared purchase correlation. Historical reads reconcile payment facts without opening Checkout,
     * so they do not require a hosted URL or embedded client secret.
     *
     * @param bool|null $liveMode Expected credential mode. Null means it cannot be inferred;
     *                           the returned Session must still declare its actual mode.
     */
    public function association(
        CheckoutSessionRecord $checkoutSessionRecord,
        OrderCreationContext $orderCreationContext,
        SessionRequest $sessionRequest,
        ?bool $liveMode,
    ): CheckoutSessionAssociation {
        $this->validateSessionState(checkoutSessionRecord: $checkoutSessionRecord, sessionRequest: $sessionRequest);

        if ($checkoutSessionRecord->liveMode === null || $liveMode !== null && $checkoutSessionRecord->liveMode !== $liveMode) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        $this->validatePurchaseCorrelation(
            checkoutSessionRecord: $checkoutSessionRecord,
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
        );

        if ($checkoutSessionRecord->requestId !== null && trim($checkoutSessionRecord->requestId) === '') {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        try {
            $association = new CheckoutSessionAssociation(
                sessionId: $checkoutSessionRecord->id ?? '',
                shippingRateIds: $this->shippingRateIds($checkoutSessionRecord, $sessionRequest),
                sessionRequest: $sessionRequest,
            );
        } catch (OrderDataException) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        return $association;
    }

    private function validateSessionState(CheckoutSessionRecord $checkoutSessionRecord, SessionRequest $sessionRequest): void
    {
        if ($checkoutSessionRecord->createdAt === null || $checkoutSessionRecord->createdAt < 0) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->expiresAt === null || $checkoutSessionRecord->expiresAt <= $checkoutSessionRecord->createdAt) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->expiresAt !== ($sessionRequest->parameters()['expires_at'] ?? null)) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        // Closed Sessions still identify the purchase. Only presentation requires an open Session.
        if (CheckoutStatus::fromStripe($checkoutSessionRecord->status) === null) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if (in_array($checkoutSessionRecord->paymentStatus, [
            Session::PAYMENT_STATUS_PAID,
            Session::PAYMENT_STATUS_UNPAID,
            Session::PAYMENT_STATUS_NO_PAYMENT_REQUIRED,
        ], true) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }
    }

    private function validatePurchaseCorrelation(
        CheckoutSessionRecord $checkoutSessionRecord,
        OrderCreationContext $orderCreationContext,
        SessionRequest $sessionRequest,
    ): void {
        $parameters = $sessionRequest->parameters();
        // Correlate only plugin-owned metadata; merchant keys and additional provider metadata need not match the saved request.
        $expectedMetadata = array_filter(
            is_array($parameters['metadata'] ?? null) ? $parameters['metadata'] : [],
            static fn(mixed $value, mixed $key): bool => is_string($key)
                && str_starts_with($key, PluginMetadata::KEY_PREFIX),
            ARRAY_FILTER_USE_BOTH,
        );
        $uiMode = match ($orderCreationContext->uiMode()) {
            UiMode::Hosted => Session::UI_MODE_HOSTED_PAGE,
            UiMode::Embedded => Session::UI_MODE_EMBEDDED_PAGE,
        };

        if ($checkoutSessionRecord->mode !== Session::MODE_PAYMENT) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->uiMode !== $uiMode) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if (strtoupper((string) $checkoutSessionRecord->currency) !== $orderCreationContext->currency()) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->clientReferenceId !== $orderCreationContext->pageUuid()) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($checkoutSessionRecord->integrationIdentifier !== ($parameters['integration_identifier'] ?? null)) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if (
            ($checkoutSessionRecord->metadata[PluginMetadata::OWNER_KEY] ?? null) !== PluginMetadata::NAME
            || ($checkoutSessionRecord->metadata[PluginMetadata::ORDER_KEY] ?? null) !== $orderCreationContext->pageUuid()
        ) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($this->hasExpectedMetadata($checkoutSessionRecord->metadata, $expectedMetadata) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }
    }

    /**
     * @return list<mixed>
     */
    private function shippingRateIds(
        CheckoutSessionRecord $checkoutSessionRecord,
        SessionRequest $sessionRequest,
    ): array {
        $expectedOptions = $sessionRequest->parameters()['shipping_options'] ?? null;
        $shippingOptions = $checkoutSessionRecord->shippingOptions;

        if ($expectedOptions === null) {
            if ($shippingOptions !== null && $shippingOptions !== []) {
                throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
            }

            return [];
        }

        if (
            is_array($expectedOptions) === false
            || array_is_list($expectedOptions) === false
            || is_array($shippingOptions) === false
            || array_is_list($shippingOptions) === false
            || count($shippingOptions) !== count($expectedOptions)
        ) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        $ids = [];

        foreach ($shippingOptions as $shippingOption) {
            if (is_array($shippingOption) === false || array_is_list($shippingOption)) {
                throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
            }

            // The gateway reduces expanded Rates to IDs; all references remain untrusted until the association validates them against the request.
            $ids[] = $shippingOption['shipping_rate'] ?? null;
        }

        return $ids;
    }

    /**
     * Provider map ordering is not part of the metadata contract.
     *
     * @param array<string, mixed> $actual
     * @param array<string, mixed> $expected
     */
    private function hasExpectedMetadata(array $actual, array $expected): bool
    {
        foreach ($expected as $key => $value) {
            if (array_key_exists($key, $actual) === false || $actual[$key] !== $value) {
                return false;
            }
        }

        return true;
    }
}
