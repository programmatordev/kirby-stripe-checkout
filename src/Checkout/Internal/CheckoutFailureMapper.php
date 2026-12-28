<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\InvalidSessionRequestException;
use ProgrammatorDev\StripeCheckout\Checkout\RequestErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Exception\InternalErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\ShippingException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use Throwable;

/** @internal Keeps JSON and hosted-form error classification on one public contract. */
final readonly class CheckoutFailureMapper
{
    private const HTTP_BAD_REQUEST = 400;
    private const HTTP_FORBIDDEN = 403;
    private const HTTP_NOT_ACCEPTABLE = 406;
    private const HTTP_CONFLICT = 409;
    private const HTTP_UNSUPPORTED_MEDIA_TYPE = 415;
    private const HTTP_UNPROCESSABLE_ENTITY = 422;
    private const HTTP_INTERNAL_SERVER_ERROR = 500;
    private const HTTP_BAD_GATEWAY = 502;
    private const HTTP_SERVICE_UNAVAILABLE = 503;
    private const HTTP_ACCEPTED = 202;

    public function __construct(private App $kirby) {}

    public function map(Throwable $failure, ?CheckoutRecovery $checkoutRecovery = null): CheckoutHttpFailure
    {
        // A stale Cart form must be blocked even before authorization provides a recovery decision.
        // Other failures share the public attempt conflict code and can still allow resubmission.
        $isCartRevisionConflict = $failure instanceof CheckoutInputException && $failure->errorCode() === CartErrorCode::REVISION_CONFLICT;
        $code = match (true) {
            // A verified completion supersedes the losing submission's validation error.
            $checkoutRecovery?->completedDuringValidation => CheckoutErrorCode::ATTEMPT_CLOSED,
            $isCartRevisionConflict => CheckoutErrorCode::ATTEMPT_CONFLICT,
            $failure instanceof CheckoutInputException => $this->inputErrorCode($failure),
            $failure instanceof CheckoutSessionException => $failure->errorCode(),
            $failure instanceof ConfigurationException => $failure->errorCode() === ConfigurationErrorCode::CREDENTIAL_MODE_MISMATCH
                ? ConfigurationErrorCode::CREDENTIAL_MODE_MISMATCH : ConfigurationErrorCode::NOT_READY,
            $failure instanceof ProductException => $this->productErrorCode($failure),
            $failure instanceof OrderDataException && $failure->errorCode() === OrderErrorCode::NUMBER_INVALID,
            $failure instanceof ShippingException,
            $failure instanceof InvalidSessionRequestException,
            $failure instanceof MoneyException => CheckoutErrorCode::PREPARATION_FAILED,
            $failure instanceof OrderStorageException || $failure instanceof OrderQueryException => PersistenceErrorCode::ORDER_UNAVAILABLE,
            default => InternalErrorCode::ERROR,
        };
        $httpStatus = match ($code) {
            RequestErrorCode::INVALID_BODY,
            SelectionErrorCode::INVALID, SelectionErrorCode::QUANTITY_INVALID, SelectionErrorCode::LINE_LIMIT_EXCEEDED => self::HTTP_BAD_REQUEST,
            RequestErrorCode::CSRF_INVALID, RequestErrorCode::ORIGIN_INVALID => self::HTTP_FORBIDDEN,
            RequestErrorCode::UNSUPPORTED_REPRESENTATION => self::HTTP_NOT_ACCEPTABLE,
            RequestErrorCode::UNSUPPORTED_MEDIA_TYPE => self::HTTP_UNSUPPORTED_MEDIA_TYPE,
            CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, CheckoutErrorCode::ATTEMPT_CONFLICT,
            CheckoutErrorCode::ATTEMPT_CLOSED, CheckoutErrorCode::ATTEMPT_RETRY_EXPIRED,
            CheckoutErrorCode::CART_DISABLED, CheckoutErrorCode::SESSION_MISSING,
            ProductErrorCode::UNAVAILABLE, ProductErrorCode::PRICE_SOURCE_MISMATCH,
            ShippingErrorCode::COUNTRY_REQUIRED, ShippingErrorCode::COUNTRY_INVALID, ShippingErrorCode::UNAVAILABLE,
            ConfigurationErrorCode::CREDENTIAL_MODE_MISMATCH => self::HTTP_CONFLICT,
            CheckoutErrorCode::PREPARATION_FAILED => self::HTTP_UNPROCESSABLE_ENTITY,
            ConfigurationErrorCode::NOT_READY, PersistenceErrorCode::ORDER_UNAVAILABLE,
            ProductErrorCode::RESOLUTION_UNAVAILABLE, CheckoutErrorCode::SESSION_UNAVAILABLE,
            CheckoutErrorCode::SESSION_ATTACHMENT_FAILED => self::HTTP_SERVICE_UNAVAILABLE,
            CheckoutErrorCode::SESSION_REJECTED, CheckoutErrorCode::SESSION_INCOMPATIBLE => self::HTTP_BAD_GATEWAY,
            CheckoutErrorCode::SESSION_UNCERTAIN => self::HTTP_ACCEPTED,
            default => self::HTTP_INTERNAL_SERVER_ERROR,
        };

        // Callback exceptions may supply arbitrary codes; neither their code nor their message is public authority.
        if ($httpStatus === self::HTTP_INTERNAL_SERVER_ERROR) {
            $code = InternalErrorCode::ERROR;
        }

        // A fresh attempt can be submitted even when the failed operation itself cannot be retried.
        $retryable = match (true) {
            $checkoutRecovery?->decision === CheckoutRecoveryDecision::Stop,
            $httpStatus === self::HTTP_INTERNAL_SERVER_ERROR => false,
            $failure instanceof CheckoutSessionException => $failure->isRetryable(),
            default => in_array($code, [ProductErrorCode::RESOLUTION_UNAVAILABLE, PersistenceErrorCode::ORDER_UNAVAILABLE], true),
        };

        // A fresh attempt alone doesn't prove expiry. Creation may have failed instead.
        $checkoutStatus = $failure instanceof CheckoutSessionException ? $failure->checkoutStatus() : null;
        $messageKey = match (true) {
            $checkoutRecovery?->completedDuringValidation,
            $checkoutStatus === CheckoutStatus::Complete => 'checkout.already_completed',
            $checkoutStatus === CheckoutStatus::Expired => 'checkout.session_expired',
            default => $code,
        };

        return new CheckoutHttpFailure(
            error: new CheckoutError(
                code: $code,
                message: Catalogue::translate($messageKey, $this->kirby),
                retryable: $retryable,
            ),
            httpStatus: $httpStatus,
            canSubmit: !$isCartRevisionConflict && $checkoutRecovery?->decision !== CheckoutRecoveryDecision::Stop,
        );
    }

    private function inputErrorCode(CheckoutInputException $failure): string
    {
        $code = $failure->errorCode();

        // A changed Direct selection needs a new attempt. The original token still belongs to the accepted purchase.
        if ($code === CheckoutErrorCode::ATTEMPT_LIMIT_REACHED) {
            return CheckoutErrorCode::ATTEMPT_CONFLICT;
        }

        if (in_array($code, [ShippingErrorCode::COUNTRY_REQUIRED, ShippingErrorCode::COUNTRY_INVALID], true)) {
            return $code;
        }

        // Custom quotes expose shipping.* reason codes; retain the unavailable outcome without publishing custom details.
        return str_starts_with($code, 'shipping.') ? ShippingErrorCode::UNAVAILABLE : $code;
    }

    private function productErrorCode(ProductException $failure): string
    {
        return match ($failure->errorCode()) {
            ProductErrorCode::REQUEST_INVALID, ProductErrorCode::SELECTED_OPTIONS_INVALID => SelectionErrorCode::INVALID,
            ProductErrorCode::NOT_FOUND, ProductErrorCode::UNAVAILABLE, ProductErrorCode::VARIANT_UNAVAILABLE,
            ProductErrorCode::STRIPE_PRICE_INELIGIBLE, ProductErrorCode::STRIPE_PRODUCT_INELIGIBLE => ProductErrorCode::UNAVAILABLE,
            ProductErrorCode::STRIPE_PRICE_UNAVAILABLE, ProductErrorCode::RESOLVER_FAILED, ProductErrorCode::PURCHASE_HOOK_FAILED,
            TaxErrorCode::CATALOGUE_UNAVAILABLE => ProductErrorCode::RESOLUTION_UNAVAILABLE,
            ProductErrorCode::PRICE_SOURCE_MISMATCH => ProductErrorCode::PRICE_SOURCE_MISMATCH,
            default => CheckoutErrorCode::PREPARATION_FAILED,
        };
    }
}
