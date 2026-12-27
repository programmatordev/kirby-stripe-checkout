<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Exception\InternalErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use Throwable;

/** @internal What the shopper can do after an authorized Checkout submission fails. */
enum CheckoutRecoveryDecision
{
    case Fresh;
    case Reuse;
    case Stop;

    public static function allowsReplacement(?CheckoutStatus $checkoutStatus): bool
    {
        return $checkoutStatus === CheckoutStatus::CreationFailed || $checkoutStatus === CheckoutStatus::Expired;
    }

    public static function afterFailure(?CheckoutSubmission $checkoutSubmission, Throwable $failure, CheckoutError $error): self
    {
        if ($failure instanceof CheckoutSessionException) {
            // A rejected lookup says nothing about whether the original Session can still be paid.
            if (self::allowsReplacement($failure->checkoutStatus())) {
                return self::Fresh;
            }

            return $failure->isRetryable() ? self::Reuse : self::Stop;
        }

        if ($error->code() === PersistenceErrorCode::ORDER_UNAVAILABLE) {
            return self::Reuse;
        }

        if ($checkoutSubmission?->purchase() instanceof SavedPurchase) {
            return self::Stop;
        }

        // CheckoutFailureMapper normalizes unknown failures to internal.error, which keeps the original attempt.
        // When exposing a new error, check whether it can occur after the Order is saved before allowing a fresh attempt.
        return match ($error->code()) {
            CheckoutErrorCode::ATTEMPT_CONFLICT, CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, InternalErrorCode::ERROR => self::Stop,
            default => self::Fresh,
        };
    }
}
