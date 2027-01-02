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
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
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
                static fn(Page $page): int => OrderData::date($page->version('latest')->read('default')['createdat'] ?? null)->getTimestamp(),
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
                $orderPage->version('latest')->read('default') ?? [],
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

        $successful = $this->statusFilters(OrderListQuery::successful());
        $requiringResponse = $this->statusFilters(OrderListQuery::requiringDisputeResponse());
        $successfulOrders = [];
        $disputedOrders = [];

        /** @var OrderPage $orderPage */
        foreach ($this->orders() as $orderPage) {
            try {
                $data = $this->orderPageStore->data($orderPage);
            } catch (OrderStorageException) {
                // A malformed child must not hide valid siblings.
                error_log('Stripe Checkout: ' . PersistenceErrorCode::ORDER_INVALID);
                continue;
            }

            // The strict read restores schema casing. The shared filters and rows use Kirby's lowercase field names.
            $fields = array_change_key_case($data);
            $isSuccessful = $this->matchesStatuses($fields, $successful);
            $needsResponse = $this->matchesStatuses($fields, $requiringResponse);
            // The stored paidAt also covers completed Checkouts that required no payment.
            $confirmedAt = $isSuccessful && isset($data['paidAt']) ? OrderData::date($data['paidAt']) : null;
            /** @var list<array{status: string, evidenceDueBy: ?int}> $disputes */
            $disputes = $data['disputes'] ?? [];
            $orderSummary = $this->summary(
                $orderPage,
                $fields,
                $confirmedAt,
                $needsResponse ? self::earliestDisputeResponseDeadline($disputes) : null,
            );

            if ($isSuccessful) {
                $successfulOrders[] = $orderSummary;
            }

            if ($needsResponse) {
                $disputedOrders[] = $orderSummary;
            }

            $paidOrderTotal = $orderSummary->paymentStatus() === PaymentStatus::Paid ? $orderSummary->total() : null;
            /** @var list<array{status: string, createdAt: int, amount: string, currency: string}> $refunds */
            $refunds = $data['refunds'] ?? [];
            $currentPeriod->record($confirmedAt, $paidOrderTotal, $refunds);
            $previousPeriod->record($confirmedAt, $paidOrderTotal, $refunds);
        }

        return new OverviewOrders(
            recentSuccessful: $this->recentSuccessful($successfulOrders),
            requiringDisputeResponse: $this->requiringDisputeResponse($disputedOrders),
            currentPeriod: $currentPeriod,
            previousPeriod: $previousPeriod,
        );
    }

    /**
     * @param list<OrderSummary> $summaries
     * @return list<OrderSummary>
     */
    private function recentSuccessful(array $summaries): array
    {
        // Sort by confirmation so a delayed payment can bring an older order into the Overview.
        usort($summaries, static function (OrderSummary $left, OrderSummary $right): int {
            $confirmedAtComparison = $right->confirmedAt() <=> $left->confirmedAt();

            return $confirmedAtComparison !== 0
                ? $confirmedAtComparison
                : strcmp($left->pageUuid(), $right->pageUuid());
        });

        return array_slice($summaries, 0, self::RECENT_SUCCESSFUL_LIMIT);
    }

    /**
     * @param list<OrderSummary> $summaries
     * @return list<OrderSummary>
     */
    private function requiringDisputeResponse(array $summaries): array
    {
        usort($summaries, static function (OrderSummary $left, OrderSummary $right): int {
            // Unknown deadlines follow dated disputes. UUIDs keep the cut-off stable when deadlines tie.
            $leftDeadline = $left->earliestDisputeResponseDeadline();
            $rightDeadline = $right->earliestDisputeResponseDeadline();
            $deadlineComparison = ($leftDeadline === null) <=> ($rightDeadline === null);

            if ($deadlineComparison === 0) {
                $deadlineComparison = $leftDeadline <=> $rightDeadline;
            }

            return $deadlineComparison !== 0
                ? $deadlineComparison
                : strcmp($left->pageUuid(), $right->pageUuid());
        });

        return array_slice($summaries, 0, self::DISPUTE_RESPONSE_LIMIT);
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

    /** @param array<string, mixed> $fields */
    private function summary(
        OrderPage $orderPage,
        array $fields,
        ?DateTimeImmutable $confirmedAt = null,
        ?DateTimeImmutable $earliestDisputeResponseDeadline = null,
    ): OrderSummary {
        $customer = Yaml::decode($fields['customer'] ?? '');
        $customerEmail = OrderData::nullableString($customer['email'] ?? null);
        $checkoutStatus = CheckoutStatus::from(OrderData::string($fields['checkoutstatus'] ?? null));

        return new OrderSummary(
            orderPage: $orderPage,
            orderPageUuid: 'page://' . $orderPage->uid(),
            orderNumber: OrderData::text($fields['ordernumber'] ?? null),
            createdAt: OrderData::date($fields['createdat'] ?? null),
            confirmedAt: $confirmedAt,
            customerEmail: $customerEmail === '' ? null : $customerEmail,
            checkoutStatus: $checkoutStatus,
            paymentStatus: PaymentStatus::from(OrderData::string($fields['paymentstatus'] ?? null)),
            refundStatus: RefundStatus::from(OrderData::string($fields['refundstatus'] ?? null)),
            disputeStatus: DisputeStatus::from(OrderData::string($fields['disputestatus'] ?? null)),
            earliestDisputeResponseDeadline: $earliestDisputeResponseDeadline,
            total: $checkoutStatus === CheckoutStatus::Complete ? $this->total($fields) : null,
        );
    }

    /** @param list<array{status: string, evidenceDueBy: ?int}> $disputes */
    private static function earliestDisputeResponseDeadline(array $disputes): ?DateTimeImmutable
    {
        $earliestEvidenceDueBy = null;

        foreach ($disputes as $dispute) {
            // A dispute can retain its deadline after it stops needing a response.
            if (DisputeSnapshot::statusRequiresResponse($dispute['status']) === false) {
                continue;
            }

            $evidenceDueBy = $dispute['evidenceDueBy'];

            // Stripe reports zero when the issuer disallows an evidence response.
            // https://docs.stripe.com/api/disputes/object#dispute_object-evidence_details-due_by
            if ($evidenceDueBy === null || $evidenceDueBy === 0) {
                continue;
            }

            if ($earliestEvidenceDueBy === null || $evidenceDueBy < $earliestEvidenceDueBy) {
                $earliestEvidenceDueBy = $evidenceDueBy;
            }
        }

        return $earliestEvidenceDueBy === null
            ? null
            : (new DateTimeImmutable())->setTimestamp($earliestEvidenceDueBy);
    }

    /** @param array<string, mixed> $fields */
    private function total(array $fields): Money
    {
        return $this->stripeCurrencyRegistry->toMoney($this->stripeCurrencyRegistry->fromDecimal(
            OrderData::string($fields['total'] ?? null),
            OrderData::string($fields['currency'] ?? null),
        ));
    }
}
