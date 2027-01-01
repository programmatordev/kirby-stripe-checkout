<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Math\BigNumber;
use Brick\Math\BigRational;
use Brick\Math\RoundingMode;
use Brick\Money\AbstractMoney;
use Brick\Money\Context\DefaultContext;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Toolkit\I18n;
use NumberFormatter;
use ProgrammatorDev\StripeCheckout\Money\MoneyFormatter;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use ProgrammatorDev\StripeCheckout\Translation\LocaleResolver;

/**
 * @internal Presents the plugin-area Overview from one local order listing.
 *
 * @phpstan-type StatReport array{label: string, value: string, info?: string, theme?: string}
 */
final class OverviewPresenter
{
    /**
     * @return array{
     *     loadError?: string,
     *     stats: list<StatReport>,
     *     sections: array<string, array{
     *         columns: array<string, array<string, mixed>>,
     *         rows: list<array{title: array{href: string, text: string}, customer: string, status: list<array{key: string, text: string, theme: string}>, total: string, confirmedAt?: ?string, evidenceDueBy?: string}>,
     *         viewAllUrl: string
     *     }>
     * }
     */
    public static function present(App $kirby, ?DateTimeImmutable $asOf = null): array
    {
        try {
            $overviewOrders = (new OrderListing($kirby))->overview($asOf ?? new DateTimeImmutable());
        } catch (OrderQueryException $error) {
            return [
                'loadError' => self::translate('error.' . $error->errorCode()),
                'stats' => [],
                'sections' => [],
            ];
        }

        $orderTable = new OrderTable($kirby);
        $sections = [
            'successfulOrders' => [
                'columns' => OrderTable::columns(
                    dateField: 'confirmedAt',
                    dateLabelKey: 'overview.successfulOrders.confirmedAt',
                    mobileColumn: 'total',
                ),
                'rows' => array_map(
                    static fn(OrderSummary $orderSummary): array => [
                        ...$orderTable->cells($orderSummary),
                        'confirmedAt' => $orderTable->formattedDate($orderSummary->confirmedAt()),
                    ],
                    $overviewOrders->recentSuccessful(),
                ),
                'viewAllUrl' => OrdersPresenter::filteredUrl(OrderListQuery::successful()),
            ],
        ];

        $ordersRequiringDisputeResponse = $overviewOrders->requiringDisputeResponse();

        if ($ordersRequiringDisputeResponse !== []) {
            $sections['disputesNeedingResponse'] = [
                'columns' => OrderTable::columns(
                    dateField: 'evidenceDueBy',
                    dateLabelKey: 'orders.fields.evidenceDueBy',
                    mobileColumn: 'evidenceDueBy',
                ),
                'rows' => array_map(
                    static fn(OrderSummary $orderSummary): array => [
                        ...$orderTable->cells($orderSummary),
                        'evidenceDueBy' => $orderTable->formattedDate($orderSummary->earliestDisputeResponseDeadline()) ?? '–',
                    ],
                    $ordersRequiringDisputeResponse,
                ),
                'viewAllUrl' => OrdersPresenter::filteredUrl(OrderListQuery::requiringDisputeResponse()),
            ];
        }

        return [
            'stats' => self::stats($kirby, $overviewOrders->currentPeriod, $overviewOrders->previousPeriod),
            'sections' => $sections,
        ];
    }

    /** @return list<StatReport> */
    private static function stats(App $kirby, OverviewPeriodTotals $currentPeriod, OverviewPeriodTotals $previousPeriod): array
    {
        $panelLocale = (new LocaleResolver($kirby))->panel();
        $moneyFormatter = new MoneyFormatter($kirby);
        $numberFormatter = new NumberFormatter($panelLocale, NumberFormatter::DECIMAL);
        $percentFormatter = new NumberFormatter($panelLocale, NumberFormatter::PERCENT);
        $percentFormatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 1);

        $report = static function (
            string $key,
            AbstractMoney|int|null $current,
            AbstractMoney|int|null $previous = null,
            ?string $currency = null,
            bool $colorize = true,
        ) use ($moneyFormatter, $panelLocale, $numberFormatter, $percentFormatter): array {
            $label = self::translate('overview.stats.' . $key);

            return [
                'label' => $currency === null ? $label : $label . ' (' . $currency . ')',
                'value' => match (true) {
                    $current instanceof AbstractMoney => $moneyFormatter->format(
                        $current->toContext(new DefaultContext(), RoundingMode::HalfUp),
                        locale: $panelLocale,
                    ),
                    $current === null => '–',
                    default => $numberFormatter->format($current) ?: (string) $current,
                },
                ...self::comparison(
                    percentFormatter: $percentFormatter,
                    current: $current instanceof AbstractMoney ? $current->getAmount() : $current,
                    previous: $previous instanceof AbstractMoney ? $previous->getAmount() : $previous,
                    colorize: $colorize,
                ),
            ];
        };

        $reports = [$report('successfulOrders', $currentPeriod->successfulOrders(), $previousPeriod->successfulOrders())];

        // Include currencies from the previous period so a drop to zero remains visible.
        $currencies = array_unique([...$currentPeriod->currencies(), ...$previousPeriod->currencies()]);
        sort($currencies);

        if ($currencies === []) {
            $reports[] = $report('paidOrderTotal', null);
            $reports[] = $report('averagePaidOrderValue', null);
            $reports[] = $report('refunds', null);
        }

        foreach ($currencies as $currency) {
            $currencyLabel = count($currencies) > 1 ? $currency : null;
            $reports[] = $report('paidOrderTotal', $currentPeriod->paidOrderTotal($currency), $previousPeriod->paidOrderTotal($currency), $currencyLabel);
            $reports[] = $report('averagePaidOrderValue', $currentPeriod->averagePaidOrderValue($currency), $previousPeriod->averagePaidOrderValue($currency), $currencyLabel);
            $reports[] = $report('refunds', $currentPeriod->refundTotal($currency), $previousPeriod->refundTotal($currency), $currencyLabel, colorize: false);
        }

        return $reports;
    }

    /** @return array{info?: string, theme?: string} */
    private static function comparison(NumberFormatter $percentFormatter, BigNumber|int|null $current, BigNumber|int|null $previous, bool $colorize): array
    {
        if ($current === null) {
            return [];
        }

        $current = BigRational::of($current);
        $previous = BigRational::of($previous ?? 0);

        if ($previous->isZero()) {
            return $current->isZero() ? [] : ['info' => self::translate('overview.stats.noPreviousActivity')];
        }

        $change = $current->minus($previous)->dividedBy($previous)->toScale(3, RoundingMode::HalfUp);
        $percentage = $percentFormatter->format($change->toFloat());
        $info = ($change->isPositive() ? '+' : '') . ($percentage === false ? $change->multipliedBy(100) . '%' : $percentage);

        return $colorize && $change->isZero() === false
            ? ['info' => $info, 'theme' => $change->isPositive() ? 'positive' : 'negative']
            : ['info' => $info];
    }

    private static function translate(string $key): string
    {
        $translation = I18n::translate(Catalogue::PREFIX . $key);

        return is_string($translation) ? $translation : $key;
    }
}
