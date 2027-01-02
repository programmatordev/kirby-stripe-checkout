<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Money\Money;
use Brick\Money\RationalMoney;

/** @internal Accumulates Overview stats for one period from saved Order facts. */
final class OverviewPeriodTotals
{
    private int $successfulOrders = 0;

    /** @var array<string, int> */
    private array $paidOrders = [];

    /** @var array<string, Money> */
    private array $paidOrderTotals = [];

    /** @var array<string, Money> */
    private array $refundTotals = [];

    public function __construct(
        private readonly string $startDate,
        private readonly string $endDate,
    ) {}

    public function includes(int $timestamp): bool
    {
        // Use the store's calendar date so a repeated hour stays within one period.
        $date = date('Y-m-d', $timestamp);

        return $date >= $this->startDate && $date < $this->endDate;
    }

    public function recordOrder(?Money $paidOrderTotal): void
    {
        $this->successfulOrders++;

        if ($paidOrderTotal === null) {
            return;
        }

        $currency = $paidOrderTotal->getCurrency()->getCurrencyCode();
        $this->paidOrders[$currency] = ($this->paidOrders[$currency] ?? 0) + 1;
        $this->paidOrderTotals[$currency] = $this->paidOrderTotal($currency)->plus($paidOrderTotal);
    }

    public function recordRefund(Money $amount): void
    {
        $currency = $amount->getCurrency()->getCurrencyCode();
        $this->refundTotals[$currency] = $this->refundTotal($currency)->plus($amount);
    }

    /** @return list<string> */
    public function currencies(): array
    {
        return array_keys($this->paidOrderTotals + $this->refundTotals);
    }

    public function successfulOrders(): int
    {
        return $this->successfulOrders;
    }

    public function paidOrderTotal(string $currency): Money
    {
        return $this->paidOrderTotals[$currency] ?? Money::zero($currency);
    }

    public function averagePaidOrderValue(string $currency): ?RationalMoney
    {
        $paidOrders = $this->paidOrders[$currency] ?? 0;

        // Keep fractions of a minor unit so rounding the displayed average does not change the percentage.
        return $paidOrders === 0
            ? null
            : $this->paidOrderTotal($currency)->toRational()->dividedBy($paidOrders);
    }

    public function refundTotal(string $currency): Money
    {
        return $this->refundTotals[$currency] ?? Money::zero($currency);
    }
}
