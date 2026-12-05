<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\App;

/** @internal Presents the plugin-area Overview from one local order listing. */
final class OverviewSection
{
    /** @return array<string, mixed> */
    public static function definition(): array
    {
        // Kirby rebinds section callbacks, so resolve the active App when the endpoint executes.
        return [
            'toArray' => fn(): array => OverviewSection::response(App::instance()),
        ];
    }

    /**
     * @return array{
     *     sections: array<string, array{
     *         columns: array<string, array<string, mixed>>,
     *         rows: list<array{title: array{href: string, text: string}, customer: string, status: list<array{key: string, text: string, theme: string}>, total: string, confirmedAt?: ?string, evidenceDueBy?: string}>,
     *         viewAllUrl: string
     *     }>
     * }
     */
    public static function response(App $kirby): array
    {
        $overviewOrders = (new OrderListing($kirby))->overview();
        $orderTable = new OrderTable($kirby);
        $sections = [
            'successfulOrders' => [
                'columns' => OrderTable::columns(
                    dateField: 'confirmedAt',
                    dateLabelKey: 'overview.successfulOrders.confirmedAt',
                ),
                'rows' => array_map(
                    static fn(OrderSummary $summary): array => [
                        ...$orderTable->cells($summary),
                        'confirmedAt' => $orderTable->formattedDate($summary->paidAt()),
                    ],
                    $overviewOrders->recentSuccessful(),
                ),
                'viewAllUrl' => OrdersSection::filteredUrl(OrderListQuery::successful()),
            ],
        ];

        $ordersRequiringDisputeResponse = $overviewOrders->requiringDisputeResponse();

        if ($ordersRequiringDisputeResponse !== []) {
            $sections['disputesNeedingResponse'] = [
                'columns' => OrderTable::columns(
                    dateField: 'evidenceDueBy',
                    dateLabelKey: 'orders.fields.evidenceDueBy',
                    prioritizeDateOnMobile: true,
                ),
                'rows' => array_map(
                    static fn(OrderSummary $summary): array => [
                        ...$orderTable->cells($summary),
                        'evidenceDueBy' => $orderTable->formattedDate($summary->earliestDisputeResponseDeadline()) ?? '–',
                    ],
                    $ordersRequiringDisputeResponse,
                ),
                'viewAllUrl' => OrdersSection::filteredUrl(OrderListQuery::requiringDisputeResponse()),
            ];
        }

        return ['sections' => $sections];
    }
}
