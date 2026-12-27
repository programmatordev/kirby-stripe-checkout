<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;

/** @internal One safe Checkout error with its HTTP classification. */
final readonly class CheckoutHttpFailure
{
    public function __construct(
        private CheckoutError $error,
        private int $httpStatus,
    ) {}

    public function error(): CheckoutError
    {
        return $this->error;
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function withoutRetry(): self
    {
        if ($this->error->retryable() === false) {
            return $this;
        }

        return new self(
            error: new CheckoutError($this->error->code(), $this->error->message(), retryable: false),
            httpStatus: $this->httpStatus,
        );
    }
}
