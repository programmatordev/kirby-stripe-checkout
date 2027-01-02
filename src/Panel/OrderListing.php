<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Money\Money;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Data\Yaml;
use Kirby\Exception\ErrorPageException;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
use Stripe\Refund;
use Throwable;

/** @internal Reads the native Order inventory once and owns the fixed Panel list semantics. */
final readonly class OrderListing
{
    public const LIMIT = 25;

    private const RECENT_SUCCESSFUL_LIMIT = 10;
    private const DISPUTE_RESPONSE_LIMIT = 5;
    private const OVERVIEW_PERIOD_DAYS = 30;

    private const SEARCH_FIELDS = [
        'uuid',
        'orderNumber',
        'customer',
        'stripeShippingRateIds',
        ...OrderSchema::REFERENCES,
        'payment',
        'refunds',
        'disputes',
        'initiatingLineItems',
        'lineItems',
        'discounts',
        'events',
    ];

    private OrderPageStore $orderPageStore;

    private StripeCurrencyRegistry $stripeCurrencyRegistry;

    public function __construct(private App $kirby)
    {
        $this->orderPageStore = new OrderPageStore($kirby);
        $this->stripeCurrencyRegistry = new StripeCurrencyRegistry();
    }

    public function query(OrderListQuery $orderListQuery): OrderListResult
    {
        $orders = $this->orders();
        $search = $orderListQuery->search();

        if ($search !== null) {
            try {
                // A custom search can mutate its input. Use only its matching IDs and retain the original Order Pages.
                $matches = (clone $orders)->search($search, ['fields' => self::SEARCH_FIELDS]);
                $orders = $orders->filter($matches->has(...));
            } catch (Throwable) {
                throw new OrderQueryException(OrderErrorCode::SEARCH_UNAVAILABLE);
            }
        }

        try {
            $statuses = $this->statusFilters($orderListQuery);
            $attention = $orderListQuery->attentionFilters();

            if ($statuses !== [] || $attention !== []) {
                $orders = $orders->filter(function (Page $page) use ($statuses, $attention): bool {
                    // The lifecycle ledger is intentionally absent from ordinary Page content.
                    $fields = $page->version('latest')->read('default') ?? [];

                    return $this->matchesStatuses($fields, $statuses) && $this->matchesAttention($fields, $attention);
                });
            }

            // An unreadable date can shift page boundaries even when the Order itself is off-screen.
            // Orders created in the same second need a lexical UUID tie-break.
            $orders = $orders->sortBy(
                static fn(Page $page): int => self::createdAt($page)->getTimestamp(),
                'desc',
                SORT_NUMERIC,
                'uid',
                'asc',
                SORT_STRING,
            );

            try {
                $visible = $orders->paginate(self::LIMIT, $orderListQuery->page());
            } catch (ErrorPageException) {
                // A shared URL can outlive the page it referenced as Orders are removed.
                $visible = $orders->paginate(self::LIMIT, 1);
            }

            /** @var list<OrderSummary> $summaries */
            $summaries = $visible->values(fn(OrderPage $orderPage): OrderSummary => $this->summary(
                $orderPage,
                self::createdAt($orderPage),
            ));

            return new OrderListResult($summaries, $orders->pagination() ?? throw new OrderQueryException());
        } catch (Throwable) {
            throw new OrderQueryException();
        }
    }

    /** @return Pages<Page> */
    private function orders(): Pages
    {
        PluginPermissions::require($this->kirby, 'orders.read');

        return $this->orderPageStore->orders();
    }

    public function overview(DateTimeImmutable $asOf): OverviewOrders
    {
        $localDate = $asOf->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $today = $localDate->format('Y-m-d');
        $currentStartDate = $localDate->modify('-' . self::OVERVIEW_PERIOD_DAYS . ' days')->format('Y-m-d');
        $previousStartDate = $localDate->modify('-' . (2 * self::OVERVIEW_PERIOD_DAYS) . ' days')->format('Y-m-d');
        $currentPeriod = new OverviewPeriodTotals(startDate: $currentStartDate, endDate: $today);
        $previousPeriod = new OverviewPeriodTotals(startDate: $previousStartDate, endDate: $currentStartDate);

        $orders = $this->orders();
        $periods = [$currentPeriod, $previousPeriod];
        $successfulPayments = OrderListQuery::successful()->paymentStatuses();
        $responseStatuses = OrderListQuery::requiringDisputeResponse()->disputeStatuses();
        $confirmations = [];
        $deadlines = [];

        try {
            foreach ($orders as $orderPage) {
                $fields = $orderPage->version('latest')->read('default') ?? [];

                if (CheckoutStatus::from($fields['checkoutstatus'] ?? '') !== CheckoutStatus::Complete) {
                    continue;
                }

                $paymentStatus = PaymentStatus::from($fields['paymentstatus'] ?? '');

                if (in_array($paymentStatus, $successfulPayments, true)) {
                    // The stored paidAt also covers completed Checkouts that required no payment.
                    $confirmedAt = OrderData::date($fields['paidat'] ?? null);
                    $confirmations[$orderPage->id()] = $confirmedAt;
                    $period = self::periodFor($confirmedAt->getTimestamp(), $periods);
                    $period?->recordOrder($paymentStatus === PaymentStatus::Paid ? $this->total($fields) : null);
                }

                $this->recordRefunds($fields, $periods);

                $disputeStatus = DisputeStatus::from($fields['disputestatus'] ?? '');

                if (in_array($disputeStatus, $responseStatuses, true)) {
                    $deadlines[$orderPage->id()] = self::earliestDisputeResponseDeadline($fields['disputes'] ?? '');
                }
            }

            // Rank by the reporting dates before reading customer data for the visible rows.
            $recent = $orders
                ->filter(static fn(Page $page): bool => isset($confirmations[$page->id()]))
                ->sortBy(
                    static fn(Page $page): int => $confirmations[$page->id()]->getTimestamp(),
                    'desc',
                    SORT_NUMERIC,
                    'uid',
                    'asc',
                    SORT_STRING,
                )
                ->limit(self::RECENT_SUCCESSFUL_LIMIT);

            // An Order without a known deadline still needs a response, after all dated disputes.
            $requiringResponse = $orders
                ->filter(static fn(Page $page): bool => array_key_exists($page->id(), $deadlines))
                ->sortBy(
                    static fn(Page $page): int => $deadlines[$page->id()]?->getTimestamp() ?? PHP_INT_MAX,
                    'asc',
                    SORT_NUMERIC,
                    'uid',
                    'asc',
                    SORT_STRING,
                )
                ->limit(self::DISPUTE_RESPONSE_LIMIT);

            /** @var list<OrderSummary> $recentSuccessful */
            $recentSuccessful = $recent->values(fn(OrderPage $orderPage): OrderSummary => $this->summary(
                $orderPage,
                $confirmations[$orderPage->id()],
            ));
            /** @var list<OrderSummary> $requiringDisputeResponse */
            $requiringDisputeResponse = $requiringResponse->values(fn(OrderPage $orderPage): OrderSummary => $this->summary(
                $orderPage,
                $deadlines[$orderPage->id()],
            ));

            return new OverviewOrders(
                recentSuccessful: $recentSuccessful,
                requiringDisputeResponse: $requiringDisputeResponse,
                currentPeriod: $currentPeriod,
                previousPeriod: $previousPeriod,
            );
        } catch (Throwable) {
            // Skipping an unreadable reporting fact would present partial sales or hide an actionable dispute.
            throw new OrderQueryException();
        }
    }

    /** @param list<OverviewPeriodTotals> $periods */
    private static function periodFor(int $timestamp, array $periods): ?OverviewPeriodTotals
    {
        foreach ($periods as $period) {
            if ($period->includes($timestamp)) {
                return $period;
            }
        }

        return null;
    }

    /**
     * @param array<string, string> $fields
     * @param list<OverviewPeriodTotals> $periods
     */
    private function recordRefunds(array $fields, array $periods): void
    {
        $refunds = OrderData::list(Yaml::decode($fields['refunds'] ?? ''));

        if ($refunds === [] && ($fields['refundstatus'] ?? null) !== RefundStatus::None->value) {
            throw new OrderQueryException();
        }

        // Even a pending refund summary can include an earlier successful refund on an older Order.
        foreach ($refunds as $refund) {
            if (is_array($refund) === false) {
                throw new OrderQueryException();
            }

            if (RefundSnapshot::readStatus($refund['status'] ?? null) !== Refund::STATUS_SUCCEEDED) {
                continue;
            }

            $period = self::periodFor(OrderData::integer($refund['createdAt'] ?? null), $periods);
            $period?->recordRefund($this->money($refund['amount'] ?? null, $refund['currency'] ?? null));
        }
    }

    /** @return array<string, list<string>> Requested status values by native content field. */
    private function statusFilters(OrderListQuery $orderListQuery): array
    {
        return array_filter([
            'checkoutstatus' => array_column($orderListQuery->checkoutStatuses(), 'value'),
            'paymentstatus' => array_column($orderListQuery->paymentStatuses(), 'value'),
            'refundstatus' => array_column($orderListQuery->refundStatuses(), 'value'),
            'disputestatus' => array_column($orderListQuery->disputeStatuses(), 'value'),
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, list<string>> $statusFilters
     */
    private function matchesStatuses(array $fields, array $statusFilters): bool
    {
        foreach ($statusFilters as $field => $statuses) {
            if (in_array(OrderData::nonEmptyString($fields[$field] ?? null), $statuses, true) === false) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, string> $fields
     * @param list<OrderAttentionFilter> $attentionFilters
     */
    private function matchesAttention(array $fields, array $attentionFilters): bool
    {
        foreach ($attentionFilters as $attentionFilter) {
            $field = match ($attentionFilter) {
                OrderAttentionFilter::FailedEvents => 'events',
                OrderAttentionFilter::FailedHooks => 'lifecycledeliveries',
            };

            foreach (OrderData::list(Yaml::decode($fields[$field] ?? '')) as $entry) {
                $status = is_array($entry) ? $entry['status'] ?? null : null;

                if (OrderData::string($status) === 'failed') {
                    return true;
                }
            }
        }

        return $attentionFilters === [];
    }

    private static function createdAt(Page $page): DateTimeImmutable
    {
        return OrderData::date($page->version('latest')->read('default')['createdat'] ?? null);
    }

    private function summary(OrderPage $orderPage, ?DateTimeImmutable $displayDate): OrderSummary
    {
        $fields = $orderPage->version('latest')->read('default') ?? [];
        $customer = Yaml::decode($fields['customer'] ?? '');
        $customerEmail = OrderData::nullableString($customer['email'] ?? null);
        $checkoutStatus = CheckoutStatus::from(OrderData::string($fields['checkoutstatus'] ?? null));

        return new OrderSummary(
            orderPage: $orderPage,
            orderNumber: OrderData::text($fields['ordernumber'] ?? null),
            displayDate: $displayDate,
            customerEmail: $customerEmail === '' ? null : $customerEmail,
            checkoutStatus: $checkoutStatus,
            paymentStatus: PaymentStatus::from(OrderData::string($fields['paymentstatus'] ?? null)),
            refundStatus: RefundStatus::from(OrderData::string($fields['refundstatus'] ?? null)),
            disputeStatus: DisputeStatus::from(OrderData::string($fields['disputestatus'] ?? null)),
            total: $checkoutStatus === CheckoutStatus::Complete ? $this->total($fields) : null,
        );
    }

    private static function earliestDisputeResponseDeadline(string $disputes): ?DateTimeImmutable
    {
        $deadlines = [];

        foreach (OrderData::list(Yaml::decode($disputes)) as $dispute) {
            if (is_array($dispute) === false) {
                throw new OrderQueryException();
            }

            // A dispute can retain its deadline after it stops needing a response.
            $status = DisputeSnapshot::readStatus($dispute['status'] ?? null);

            if (DisputeSnapshot::statusRequiresResponse($status) === false) {
                continue;
            }

            OrderData::validateRequiredKeys($dispute, ['evidenceDueBy']);
            $evidenceDueBy = $dispute['evidenceDueBy'];

            // Stripe reports zero when the issuer disallows an evidence response.
            // https://docs.stripe.com/api/disputes/object#dispute_object-evidence_details-due_by
            $deadlines[] = $evidenceDueBy === null ? null : OrderData::integer($evidenceDueBy);
        }

        if ($deadlines === []) {
            throw new OrderQueryException();
        }

        $dated = array_filter($deadlines);

        return $dated === [] ? null : (new DateTimeImmutable())->setTimestamp(min($dated));
    }

    /** @param array<string, string> $fields */
    private function total(array $fields): Money
    {
        return $this->money($fields['total'] ?? null, $fields['currency'] ?? null);
    }

    private function money(mixed $amount, mixed $currency): Money
    {
        return $this->stripeCurrencyRegistry->toMoney($this->stripeCurrencyRegistry->fromDecimal(
            OrderData::string($amount),
            OrderData::string($currency),
        ));
    }
}
