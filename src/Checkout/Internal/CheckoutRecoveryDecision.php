<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\InvalidSessionRequestException;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\ShippingException;
use Throwable;

/** @internal What the shopper can do after an authorized Checkout submission fails. */
enum CheckoutRecoveryDecision
{
    case Fresh;
    case Reuse;
    case Stop;

    public static function afterFailure(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        BrowserAttempt $browserAttempt,
        bool $submissionResolved,
        Throwable $failure,
    ): self {
        if ($browserAttempt->boundAt() === null) {
            return self::Fresh;
        }

        // A matching request may still be saving the Order when validation fails.
        // Use the original authorization because the token may have been bound during validation.
        if ($submissionResolved === false && $checkoutSubmissionAuthorization->changesDirectSelection() === false) {
            return self::Reuse;
        }

        if ($failure instanceof CheckoutSessionException) {
            return match ($failure->errorCode()) {
                CheckoutErrorCode::SESSION_UNCERTAIN,
                CheckoutErrorCode::SESSION_UNAVAILABLE,
                CheckoutErrorCode::SESSION_ATTACHMENT_FAILED => $failure->isRetryable() ? self::Reuse : self::Stop,
                default => self::Fresh,
            };
        }

        if ($failure instanceof CheckoutInputException) {
            return match ($failure->errorCode()) {
                CheckoutErrorCode::ATTEMPT_CONFLICT, CheckoutErrorCode::ATTEMPT_LIMIT_REACHED => self::Stop,
                default => self::Fresh,
            };
        }

        return match (true) {
            $failure instanceof OrderStorageException, $failure instanceof OrderQueryException => self::Reuse,
            $failure instanceof OrderDataException && $failure->errorCode() === OrderErrorCode::NUMBER_INVALID,
            $failure instanceof InvalidSessionRequestException, $failure instanceof ConfigurationException,
            $failure instanceof ProductException, $failure instanceof ShippingException, $failure instanceof MoneyException => self::Fresh,
            default => self::Stop,
        };
    }
}
