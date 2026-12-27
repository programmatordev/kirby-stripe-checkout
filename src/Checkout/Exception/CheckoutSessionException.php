<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Exception;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use RuntimeException;
use Throwable;

/** @internal Safe creation/reuse failure for the later HTTP presentation edge. */
final class CheckoutSessionException extends RuntimeException
{
    public function __construct(
        private readonly string $errorCode,
        private readonly bool $retryable = false,
        ?Throwable $previous = null,
        private readonly ?CheckoutStatus $checkoutStatus = null,
    ) {
        parent::__construct($errorCode, previous: $previous);
    }

    public static function closed(CheckoutStatus $checkoutStatus): self
    {
        return new self(CheckoutErrorCode::ATTEMPT_CLOSED, checkoutStatus: $checkoutStatus);
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    // The same public error can describe different outcomes, such as a completed or expired Session.
    // A missing status gives no evidence that a replacement is safe.
    public function checkoutStatus(): ?CheckoutStatus
    {
        return $this->checkoutStatus;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
