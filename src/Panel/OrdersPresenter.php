<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use BackedEnum;
use InvalidArgumentException;
use Kirby\Cms\App;
use Kirby\Http\Request\Query;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @internal Converts the Orders tab query into native table and filter drawer props. */
final class OrdersPresenter
{
    /** @return array{rows: list<array<string, mixed>>, loadError?: string, resetSearchUrl?: string, ...} */
    public static function present(App $kirby): array
    {
        $query = $kirby->request()->query();
        $search = $query->get('search');

        try {
            $orderListQuery = self::query($query, is_string($search) ? $search : null);
            $orderListResult = (new OrderListing($kirby))->query($orderListQuery);
        } catch (InvalidArgumentException|OrderQueryException $error) {
            $code = $error instanceof OrderQueryException ? $error->errorCode() : OrderErrorCode::SEARCH_UNAVAILABLE;
            $response = [
                'loadError' => self::translate('error.' . $code),
                'rows' => [],
            ];

            if ($code === OrderErrorCode::SEARCH_UNAVAILABLE) {
                $response['resetSearchUrl'] = self::filteredUrl(self::query($query));
            }

            return $response;
        }

        $orderTable = new OrderTable($kirby);
        $rows = [];

        foreach ($orderListResult->summaries() as $orderSummary) {
            $rows[] = [
                ...$orderTable->cells($orderSummary),
                'createdAt' => $orderTable->formattedDate($orderSummary->createdAt()),
            ];
        }

        $pagination = $orderListResult->pagination();

        return [
            'columns' => OrderTable::columns(dateField: 'createdAt', dateLabelKey: 'orders.fields.createdAt'),
            'rows' => $rows,
            'pagination' => [
                'limit' => $pagination->limit(),
                'page' => $pagination->page(),
                'total' => $pagination->total(),
                'details' => true,
            ],
            'search' => $orderListQuery->search(),
            'filters' => self::filters($orderListQuery),
            'filterFields' => [
                'checkoutStatus' => self::multiselect('fields.checkoutStatus', 'checkout', CheckoutStatus::cases()),
                'payment' => self::multiselect('fields.paymentStatus', 'payment', PaymentStatus::cases()),
                'refundStatus' => self::multiselect('fields.refundStatus', 'refundFilter', RefundStatus::cases()),
                'dispute' => self::multiselect('index.dispute.label', 'disputeFilter', DisputeStatus::cases()),
                'attention' => self::multiselect('index.attention.label', 'attention', OrderAttentionFilter::cases()),
            ],
        ];
    }

    public static function filteredUrl(OrderListQuery $orderListQuery): string
    {
        $parameters = [];

        foreach (self::filters($orderListQuery) as $name => $values) {
            if ($values !== []) {
                $parameters[$name] = implode(',', $values);
            }
        }

        return StripeCheckoutViewController::url('orders', $parameters);
    }

    private static function query(Query $query, ?string $search = null): OrderListQuery
    {
        $page = $query->get('page');

        return new OrderListQuery(
            page: is_numeric($page) ? max(1, (int) $page) : 1,
            search: $search,
            checkoutStatuses: self::parseFilters($query->get('checkoutStatus'), CheckoutStatus::class),
            paymentStatuses: self::parseFilters($query->get('payment'), PaymentStatus::class),
            refundStatuses: self::parseFilters($query->get('refundStatus'), RefundStatus::class),
            disputeStatuses: self::parseFilters($query->get('dispute'), DisputeStatus::class),
            attentionFilters: self::parseFilters($query->get('attention'), OrderAttentionFilter::class),
        );
    }

    /** @return array<string, list<string>> */
    private static function filters(OrderListQuery $orderListQuery): array
    {
        return [
            'checkoutStatus' => array_column($orderListQuery->checkoutStatuses(), 'value'),
            'payment' => array_column($orderListQuery->paymentStatuses(), 'value'),
            'refundStatus' => array_column($orderListQuery->refundStatuses(), 'value'),
            'dispute' => array_column($orderListQuery->disputeStatuses(), 'value'),
            'attention' => array_column($orderListQuery->attentionFilters(), 'value'),
        ];
    }

    /**
     * @template T of BackedEnum
     * @param class-string<T> $enum
     * @return list<T>
     */
    private static function parseFilters(mixed $value, string $enum): array
    {
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        if (!is_array($value)) {
            return [];
        }

        $filters = [];

        foreach ($value as $entry) {
            $filter = is_string($entry) ? $enum::tryFrom($entry) : null;

            if ($filter === null) {
                return [];
            }

            $filters[$filter->value] = $filter;
        }

        return array_values($filters);
    }

    /**
     * @param list<BackedEnum> $cases
     * @return array<string, mixed>
     */
    private static function multiselect(string $label, string $group, array $cases): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[] = [
                'text' => self::translate('orders.index.option.' . $group . '.' . $case->value),
                'value' => $case->value,
            ];
        }

        return [
            'type' => 'multiselect',
            'label' => self::translate('orders.' . $label),
            'options' => $options,
        ];
    }

    private static function translate(string $key): string
    {
        $translation = I18n::translate(Catalogue::PREFIX . $key);

        return is_string($translation) ? $translation : $key;
    }
}
