<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use InvalidArgumentException;
use Kirby\Cms\App;
use Kirby\Panel\Panel;
use Kirby\Panel\Ui\Item\PageItem;
use Kirby\Toolkit\I18n;
use Kirby\Toolkit\Pagination;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @internal Presents the local Order listing through Kirby's native custom-section endpoint. */
final class OrdersSection
{
    /** @return array<string, mixed> */
    public static function definition(): array
    {
        return [
            // Kirby rebinds section callbacks, so resolve the active App when the endpoint executes.
            'toArray' => fn(): array => OrdersSection::response(App::instance()),
        ];
    }

    /**
     * @return array{
     *     data: list<array<mixed>>,
     *     error: ?string,
     *     filters: array{
     *         attention: list<string>,
     *         checkoutStatus: list<string>,
     *         dispute: list<string>,
     *         payment: list<string>,
     *         refundStatus: list<string>
     *     },
     *     options: array<string, mixed>,
     *     pagination: array<string, int>
     * }
     */
    public static function response(App $kirby): array
    {
        try {
            $orderListQuery = self::query($kirby);
            $orderListing = new OrderListing($kirby);
            $orderListResult = $orderListing->query($orderListQuery);
        } catch (InvalidArgumentException|OrderQueryException $error) {
            $orderListQuery = new OrderListQuery();

            return [
                'data' => [],
                'error' => self::errorMessage($error),
                'filters' => self::filters($orderListQuery),
                'options' => self::options($orderListQuery),
                'pagination' => self::pagination(new Pagination([
                    'limit' => OrderListing::LIMIT,
                    'page' => 1,
                    'total' => 0,
                ])),
            ];
        }

        $orderTable = new OrderTable($kirby);
        $data = [];

        foreach ($orderListResult->summaries() as $orderSummary) {
            // Reuse Kirby's native Page item identity and detail metadata for each collection row.
            $item = (new PageItem(
                page: $orderSummary->orderPage(),
                image: false,
                layout: 'table',
                text: $orderSummary->orderNumber(),
            ))->props();
            $data[] = [
                ...$item,
                ...$orderTable->cells($orderSummary),
                'createdAt' => $orderTable->formattedDate($orderSummary->createdAt()),
            ];
        }

        return [
            'data' => $data,
            'error' => null,
            'filters' => self::filters($orderListQuery),
            'options' => self::options($orderListQuery),
            'pagination' => self::pagination($orderListResult->pagination()),
        ];
    }

    public static function filteredUrl(OrderListQuery $orderListQuery): string
    {
        $parameters = ['tab' => 'orders'];

        // The Orders tab restores multiselect filters from comma-separated URL values.
        foreach (self::filters($orderListQuery) as $name => $values) {
            if ($values !== []) {
                $parameters[$name] = implode(',', $values);
            }
        }

        return Panel::url('stripe-checkout', ['query' => $parameters]);
    }

    private static function query(App $kirby): OrderListQuery
    {
        $requestQuery = $kirby->request()->query();
        $checkoutStatus = $requestQuery->get('checkoutStatus');
        $paymentStatus = $requestQuery->get('payment');
        $refundStatus = $requestQuery->get('refundStatus');
        $disputeStatus = $requestQuery->get('dispute');
        $attentionFilters = $requestQuery->get('attention');

        return new OrderListQuery(
            page: self::page($requestQuery->get('page')),
            search: self::string($requestQuery->get('searchterm')),
            checkoutStatuses: self::parseFilters(
                $checkoutStatus,
                static fn(string $value): ?CheckoutStatus => CheckoutStatus::tryFrom($value),
            ) ?? [],
            paymentStatuses: self::parseFilters(
                $paymentStatus,
                static fn(string $value): ?PaymentStatus => PaymentStatus::tryFrom($value),
            ) ?? [],
            refundStatuses: self::parseFilters(
                $refundStatus,
                static fn(string $value): ?RefundStatus => RefundStatus::tryFrom($value),
            ) ?? [],
            disputeStatuses: self::parseFilters(
                $disputeStatus,
                static fn(string $value): ?DisputeStatus => DisputeStatus::tryFrom($value),
            ) ?? [],
            attentionFilters: self::parseFilters(
                $attentionFilters,
                static fn(string $value): ?OrderAttentionFilter => OrderAttentionFilter::tryFrom($value),
            ) ?? [],
        );
    }

    /**
     * @return array{
     *     attention: list<string>,
     *     checkoutStatus: list<string>,
     *     dispute: list<string>,
     *     payment: list<string>,
     *     refundStatus: list<string>
     * }
     */
    private static function filters(OrderListQuery $orderListQuery): array
    {
        return [
            'attention' => array_map(
                static fn(OrderAttentionFilter $attentionFilter): string => $attentionFilter->value,
                $orderListQuery->attentionFilters(),
            ),
            'checkoutStatus' => array_map(
                static fn(CheckoutStatus $checkoutStatus): string => $checkoutStatus->value,
                $orderListQuery->checkoutStatuses(),
            ),
            'dispute' => array_map(
                static fn(DisputeStatus $disputeStatus): string => $disputeStatus->value,
                $orderListQuery->disputeStatuses(),
            ),
            'payment' => array_map(
                static fn(PaymentStatus $paymentStatus): string => $paymentStatus->value,
                $orderListQuery->paymentStatuses(),
            ),
            'refundStatus' => array_map(
                static fn(RefundStatus $refundStatus): string => $refundStatus->value,
                $orderListQuery->refundStatuses(),
            ),
        ];
    }

    /** @return array<string, mixed> */
    private static function options(OrderListQuery $orderListQuery): array
    {
        return [
            'add' => false,
            'batch' => false,
            'columns' => OrderTable::columns(dateField: 'createdAt', dateLabelKey: 'orders.fields.createdAt'),
            'empty' => self::translation(self::isFiltered($orderListQuery)
                ? 'orders.index.emptyFiltered'
                : 'orders.index.empty'),
            'headline' => self::translation('orders.title'),
            'help' => null,
            'layout' => 'table',
            'link' => null,
            'max' => null,
            'min' => null,
            'search' => true,
            'size' => 'auto',
            'sortable' => false,
        ];
    }

    private static function isFiltered(OrderListQuery $orderListQuery): bool
    {
        return $orderListQuery->search() !== null
            || $orderListQuery->checkoutStatuses() !== []
            || $orderListQuery->paymentStatuses() !== []
            || $orderListQuery->refundStatuses() !== []
            || $orderListQuery->disputeStatuses() !== []
            || $orderListQuery->attentionFilters() !== [];
    }

    /**
     * @template T
     * @param callable(string): ?T $parse
     * @return list<T>|null
     */
    private static function parseFilters(mixed $value, callable $parse): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            $value = $value === '' ? [] : explode(',', $value);
        }

        if (is_array($value) === false) {
            return null;
        }

        $filters = [];

        foreach (array_values($value) as $entry) {
            if (is_string($entry) === false) {
                return null;
            }

            $filter = $parse($entry);

            if ($filter === null) {
                return null;
            }

            $filters[$entry] = $filter;
        }

        return array_values($filters);
    }

    private static function errorMessage(InvalidArgumentException|OrderQueryException $error): string
    {
        $key = $error instanceof OrderQueryException
            ? 'error.' . $error->errorCode()
            : 'orders.index.error';

        return self::translation($key);
    }

    private static function translation(string $key): string
    {
        $translation = I18n::translate(Catalogue::PREFIX . $key);

        return is_string($translation) ? $translation : $key;
    }

    /** @return array{limit: int, offset: int, page: int, total: int} */
    private static function pagination(Pagination $pagination): array
    {
        return [
            'limit' => $pagination->limit(),
            'offset' => $pagination->offset(),
            'page' => $pagination->page(),
            'total' => $pagination->total(),
        ];
    }

    private static function page(mixed $value): int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : 1;
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }
}
