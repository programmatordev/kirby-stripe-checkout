<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Money\Money;
use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;

/** @internal Validated facts for the Panel order lists. */
final readonly class OrderSummary
{
    public function __construct(
        private OrderPage $orderPage,
        private string $orderPageUuid,
        private string $orderNumber,
        private DateTimeImmutable $createdAt,
        private ?DateTimeImmutable $confirmedAt,
        private ?string $customerEmail,
        private CheckoutStatus $checkoutStatus,
        private PaymentStatus $paymentStatus,
        private RefundStatus $refundStatus,
        private DisputeStatus $disputeStatus,
        private ?DateTimeImmutable $earliestDisputeResponseDeadline,
        private ?Money $total,
        private bool $failedEvents,
        private bool $failedHooks,
    ) {}

    public function orderPage(): OrderPage
    {
        return $this->orderPage;
    }

    public function pageUuid(): string
    {
        return $this->orderPageUuid;
    }

    public function orderNumber(): string
    {
        return $this->orderNumber;
    }

    public function createdAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function confirmedAt(): ?DateTimeImmutable
    {
        return $this->confirmedAt;
    }

    public function customerEmail(): ?string
    {
        return $this->customerEmail;
    }

    public function checkoutStatus(): CheckoutStatus
    {
        return $this->checkoutStatus;
    }

    public function paymentStatus(): PaymentStatus
    {
        return $this->paymentStatus;
    }

    public function refundStatus(): RefundStatus
    {
        return $this->refundStatus;
    }

    public function disputeStatus(): DisputeStatus
    {
        return $this->disputeStatus;
    }

    public function earliestDisputeResponseDeadline(): ?DateTimeImmutable
    {
        return $this->earliestDisputeResponseDeadline;
    }

    public function total(): ?Money
    {
        return $this->total;
    }

    public function failedEvents(): bool
    {
        return $this->failedEvents;
    }

    public function failedHooks(): bool
    {
        return $this->failedHooks;
    }
}
