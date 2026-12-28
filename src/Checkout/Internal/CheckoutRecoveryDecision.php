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
enum CheckoutRecoveryDecision: string
{
    case Fresh = 'fresh';
    case Reuse = 'reuse';
    case Stop = 'stop';

    public function canSubmit(): bool
    {
        return $this !== self::Stop;
    }

    public static function afterValidationFailure(
        BrowserAttempt $browserAttempt,
        ?SavedPurchase $savedPurchase,
        Throwable $failure,
    ): self {
        // Another tab can complete the Cart before this form has an Order of its own.
        if ($failure instanceof CheckoutInputException && $failure->errorCode() === CheckoutErrorCode::ATTEMPT_CLOSED) {
            return self::Stop;
        }

        if ($browserAttempt->boundAt() === null || self::allowsReplacement($savedPurchase?->checkoutStatus)) {
            return self::Fresh;
        }

        // A rejected replay can block further creation requests while the original outcome remains uncertain.
        // If the Session has since been found, the same attempt can still retrieve it.
        if ($savedPurchase?->checkoutStatus === CheckoutStatus::CreationUncertain && $savedPurchase->nonRetryableFailure !== null) {
            return self::Stop;
        }

        // A concurrent submission may still be saving the Order. Only its original attempt can recover it.
        return $savedPurchase?->checkoutStatus === CheckoutStatus::Complete ? self::Stop : self::Reuse;
    }

    public static function afterFailure(?CheckoutSubmission $checkoutSubmission, Throwable $failure): self
    {
        if ($failure instanceof CheckoutSessionException) {
            // A rejected lookup says nothing about whether the original Session can still be paid.
            if (self::allowsReplacement($failure->checkoutStatus())) {
                return self::Fresh;
            }

            return $failure->isRetryable() ? self::Reuse : self::Stop;
        }

        if ($failure instanceof OrderStorageException || $failure instanceof OrderQueryException) {
            return self::Reuse;
        }

        if ($checkoutSubmission?->purchase() instanceof SavedPurchase) {
            return self::Stop;
        }

        if ($failure instanceof CheckoutInputException) {
            // By the time markOrderPersisted() detects a missing browser attempt, Kirby has already saved the Order.
            return match ($failure->errorCode()) {
                CheckoutErrorCode::ATTEMPT_TOKEN_INVALID,
                CheckoutErrorCode::ATTEMPT_CONFLICT,
                CheckoutErrorCode::ATTEMPT_LIMIT_REACHED => self::Stop,
                default => self::Fresh,
            };
        }

        // Allow a fresh attempt only for known preparation failures.
        return match (true) {
            $failure instanceof OrderDataException && $failure->errorCode() === OrderErrorCode::NUMBER_INVALID => self::Fresh,
            $failure instanceof InvalidSessionRequestException,
            $failure instanceof ConfigurationException,
            $failure instanceof ProductException,
            $failure instanceof ShippingException,
            $failure instanceof MoneyException => self::Fresh,
            default => self::Stop,
        };
    }

    private static function allowsReplacement(?CheckoutStatus $checkoutStatus): bool
    {
        return $checkoutStatus === CheckoutStatus::CreationFailed || $checkoutStatus === CheckoutStatus::Expired;
    }
}
