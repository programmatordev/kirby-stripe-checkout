<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\InvalidSessionRequestException;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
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
        ?CheckoutSubmission $checkoutSubmission,
        Throwable $failure,
    ): self {
        if ($browserAttempt->boundAt() === null) {
            return self::Fresh;
        }

        // A matching request may still be saving the Order when validation fails.
        // Use the original authorization because the token may have been bound during validation.
        if ($checkoutSubmission === null && $checkoutSubmissionAuthorization->changesDirectSelection() === false) {
            return self::Reuse;
        }

        if ($failure instanceof CheckoutSessionException) {
            // A rejected lookup says nothing about whether the original Session can still be paid.
            return match ($failure->checkoutStatus()) {
                CheckoutStatus::CreationFailed, CheckoutStatus::Expired => self::Fresh,
                default => $failure->isRetryable() ? self::Reuse : self::Stop,
            };
        }

        if ($failure instanceof CheckoutInputException && in_array($failure->errorCode(), [
            CheckoutErrorCode::ATTEMPT_CONFLICT,
            CheckoutErrorCode::ATTEMPT_LIMIT_REACHED,
        ], true)) {
            return self::Stop;
        }

        // Only a known preparation error can release a new purchase. An unexpected failure may follow a write.
        return match (true) {
            $failure instanceof OrderStorageException, $failure instanceof OrderQueryException => self::Reuse,
            $checkoutSubmission?->purchase() instanceof SavedPurchase => self::Stop,
            $failure instanceof CheckoutInputException,
            $failure instanceof OrderDataException && $failure->errorCode() === OrderErrorCode::NUMBER_INVALID,
            $failure instanceof InvalidSessionRequestException, $failure instanceof ConfigurationException,
            $failure instanceof ProductException, $failure instanceof ShippingException, $failure instanceof MoneyException => self::Fresh,
            default => self::Stop,
        };
    }
}
