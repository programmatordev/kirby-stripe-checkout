<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use LogicException;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\StoredOrder;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;

/** @internal The outcome describes this write. The verified Order includes changes made by listeners. */
final readonly class ReconciliationResult
{
    private function __construct(
        private ReconciliationOutcome $outcome,
        private ?StoredOrder $storedOrder,
        private bool $checkoutStatusChanged,
        private ?string $paymentIntentId = null,
        private ?PaymentAction $nextAction = null,
        private ?string $errorCode = null,
        private bool $retryable = false,
    ) {}

    public static function committed(
        StoredOrder $storedOrder,
        bool $updated,
        bool $checkoutStatusChanged,
        ?string $paymentIntentId = null,
        ?PaymentAction $nextAction = null,
    ): self {
        if (($paymentIntentId === null) !== ($nextAction === null)) {
            throw new LogicException('A reconciliation payment action requires its PaymentIntent.');
        }

        return new self(
            outcome: $updated ? ReconciliationOutcome::Updated : ReconciliationOutcome::NoChange,
            storedOrder: $storedOrder,
            checkoutStatusChanged: $checkoutStatusChanged,
            paymentIntentId: $paymentIntentId,
            nextAction: $nextAction,
        );
    }

    public static function failed(string $errorCode, bool $retryable = false): self
    {
        return new self(
            outcome: ReconciliationOutcome::Failed,
            storedOrder: null,
            checkoutStatusChanged: false,
            errorCode: $errorCode,
            retryable: $retryable,
        );
    }

    public function outcome(): ReconciliationOutcome
    {
        return $this->outcome;
    }

    public function checkoutStatusChanged(): bool
    {
        return $this->checkoutStatusChanged;
    }

    public function orderPage(): ?OrderPage
    {
        return $this->storedOrder?->orderPage;
    }

    public function orderPageOrFail(): OrderPage
    {
        return $this->storedOrderOrFail()->orderPage;
    }

    public function storedOrderOrFail(): StoredOrder
    {
        return $this->storedOrder ?? throw new LogicException('A failed reconciliation has no committed Order.');
    }

    /** Current provider action observed by this reconciliation, never a permanent Order fact. */
    public function nextAction(): ?PaymentAction
    {
        return $this->nextAction;
    }

    public function paymentIntentId(): ?string
    {
        return $this->paymentIntentId;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function errorCodeOrFail(): string
    {
        return $this->errorCode ?? throw new LogicException('A successful reconciliation has no error code.');
    }

    /** A temporary failure can warrant another explicit invocation; this does not schedule a retry. */
    public function isRetryable(): bool
    {
        return $this->retryable;
    }
}
