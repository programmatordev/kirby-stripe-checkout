<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\App;

/** @internal Presents recent successful orders on the plugin-area Overview. */
final class SuccessfulOrdersSection
{
    /** @return array<string, mixed> */
    public static function definition(): array
    {
        // Kirby rebinds section callbacks, so resolve the active App when the endpoint executes.
        return [
            'toArray' => fn(): array => SuccessfulOrdersSection::response(App::instance()),
        ];
    }

    /**
     * @return array{
     *     columns: array<string, array<string, mixed>>,
     *     rows: list<array{title: array{href: string, text: string}, customer: string, status: list<array{key: string, text: string, theme: string}>, total: string, confirmedAt: ?string}>,
     *     viewAllUrl: string
     * }
     */
    public static function response(App $kirby): array
    {
        $summaries = (new OrderListing($kirby))->recentSuccessful();
        $orderTable = new OrderTable($kirby);
        $rows = [];

        foreach ($summaries as $summary) {
            $rows[] = [
                ...$orderTable->cells($summary),
                'confirmedAt' => $orderTable->formattedDate($summary->paidAt()),
            ];
        }

        return [
            'columns' => OrderTable::columns(
                dateField: 'confirmedAt',
                dateLabelKey: 'overview.successfulOrders.confirmedAt',
            ),
            'rows' => $rows,
            'viewAllUrl' => OrdersSection::filteredUrl(OrderListQuery::successful()),
        ];
    }
}
