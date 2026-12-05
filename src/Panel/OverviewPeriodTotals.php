<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Money\Money;
use Brick\Money\RationalMoney;
use DateTimeImmutable;
use Stripe\Refund;

/** @internal Accumulates Overview stats for one period from validated local orders. */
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

    /** @param list<array{status: string, createdAt: int, amount: string, currency: string}> $refunds */
    public function record(?DateTimeImmutable $confirmedAt, ?Money $paidOrderTotal, array $refunds): void
    {
        $this->recordOrder(confirmedAt: $confirmedAt, paidOrderTotal: $paidOrderTotal);

        // Refunds are attributed to their own creation date, including refunds on older orders.
        foreach ($refunds as $refund) {
            if ($refund['status'] !== Refund::STATUS_SUCCEEDED || $this->includes($refund['createdAt']) === false) {
                continue;
            }

            $currency = $refund['currency'];
            $amount = Money::of($refund['amount'], $currency);
            $this->refundTotals[$currency] = ($this->refundTotals[$currency] ?? Money::zero($currency))->plus($amount);
        }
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

    private function recordOrder(?DateTimeImmutable $confirmedAt, ?Money $paidOrderTotal): void
    {
        if ($confirmedAt === null || $this->includes($confirmedAt->getTimestamp()) === false) {
            return;
        }

        $this->successfulOrders++;

        if ($paidOrderTotal === null) {
            return;
        }

        $currency = $paidOrderTotal->getCurrency()->getCurrencyCode();
        $this->paidOrders[$currency] = ($this->paidOrders[$currency] ?? 0) + 1;
        $this->paidOrderTotals[$currency] = $this->paidOrderTotal($currency)->plus($paidOrderTotal);
    }

    private function includes(int $timestamp): bool
    {
        // Use the store's calendar date so a repeated hour stays within one period.
        $date = date('Y-m-d', $timestamp);

        return $date >= $this->startDate && $date < $this->endDate;
    }
}
