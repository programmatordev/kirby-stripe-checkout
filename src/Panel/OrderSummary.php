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

/** @internal Saved facts for the Panel order lists. */
final readonly class OrderSummary
{
    public function __construct(
        private OrderPage $orderPage,
        private string $orderNumber,
        private ?DateTimeImmutable $displayDate,
        private ?string $customerEmail,
        private CheckoutStatus $checkoutStatus,
        private PaymentStatus $paymentStatus,
        private RefundStatus $refundStatus,
        private DisputeStatus $disputeStatus,
        private ?Money $total,
    ) {}

    public function orderPage(): OrderPage
    {
        return $this->orderPage;
    }

    public function orderNumber(): string
    {
        return $this->orderNumber;
    }

    /** The same Order can appear in both Overview tables with different dates. */
    public function displayDate(): ?DateTimeImmutable
    {
        return $this->displayDate;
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

    public function total(): ?Money
    {
        return $this->total;
    }
}
