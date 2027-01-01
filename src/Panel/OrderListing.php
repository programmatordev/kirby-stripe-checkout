<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Brick\Money\Money;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Exception\ErrorPageException;
use Kirby\Toolkit\Collection;
use Kirby\Uuid\Uuids;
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
        $summaries = array_values(array_filter(
            $this->summaries(orderListQuery: $orderListQuery),
            fn(OrderSummary $orderSummary): bool => $this->matches($orderSummary, $orderListQuery),
        ));

        usort($summaries, static function (OrderSummary $left, OrderSummary $right): int {
            $createdAtComparison = $right->createdAt()->getTimestamp() <=> $left->createdAt()->getTimestamp();

            // Persisted timestamps have second precision; UUIDs keep page boundaries stable when Orders share one second.
            return $createdAtComparison !== 0
                ? $createdAtComparison
                : strcmp($left->pageUuid(), $right->pageUuid());
        });

        $indexed = [];

        foreach ($summaries as $orderSummary) {
            $indexed[$orderSummary->pageUuid()] = $orderSummary;
        }

        /** @var Collection<OrderSummary> $collection */
        $collection = new Collection($indexed);

        try {
            $page = $collection->paginate(self::LIMIT, $orderListQuery->page());
        } catch (ErrorPageException) {
            // A previously valid shared URL can outlive the page it referenced as Orders are removed.
            $page = $collection->paginate(self::LIMIT, 1);
        }

        $pagination = $collection->pagination();

        if ($pagination === null) {
            throw new OrderQueryException();
        }

        /** @var list<OrderSummary> $pageSummaries */
        $pageSummaries = $page->values();

        return new OrderListResult($pageSummaries, $pagination);
    }

    public function overview(DateTimeImmutable $asOf): OverviewOrders
    {
        $localDate = $asOf->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $today = $localDate->format('Y-m-d');
        $currentStartDate = $localDate->modify('-' . self::OVERVIEW_PERIOD_DAYS . ' days')->format('Y-m-d');
        $previousStartDate = $localDate->modify('-' . (2 * self::OVERVIEW_PERIOD_DAYS) . ' days')->format('Y-m-d');
        $currentPeriod = new OverviewPeriodTotals(startDate: $currentStartDate, endDate: $today);
        $previousPeriod = new OverviewPeriodTotals(startDate: $previousStartDate, endDate: $currentStartDate);

        // Reading summaries validates every stored order. Share that work across the lists and stats.
        $summaries = $this->summaries([$currentPeriod, $previousPeriod]);

        return new OverviewOrders(
            recentSuccessful: $this->recentSuccessful($summaries),
            requiringDisputeResponse: $this->requiringDisputeResponse($summaries),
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
        $orderListQuery = OrderListQuery::successful();
        $summaries = array_filter(
            $summaries,
            fn(OrderSummary $orderSummary): bool => $this->matches($orderSummary, $orderListQuery),
        );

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
        $orderListQuery = OrderListQuery::requiringDisputeResponse();
        $summaries = array_filter(
            $summaries,
            fn(OrderSummary $orderSummary): bool => $this->matches($orderSummary, $orderListQuery),
        );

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

    /**
     * @param list<OverviewPeriodTotals> $overviewPeriods
     * @return list<OrderSummary>
     */
    private function summaries(array $overviewPeriods = [], ?OrderListQuery $orderListQuery = null): array
    {
        PluginPermissions::require($this->kirby, 'orders.read');

        try {
            if (Uuids::enabled() === false) {
                throw new OrderStorageException(PersistenceErrorCode::UUID_UNAVAILABLE);
            }

            $pages = $this->orderPageStore->container()?->childrenAndDrafts() ?? new Pages();
            $search = $orderListQuery?->search();

            // Kirby's native search matches each Page independently, so it can narrow the candidates before validation.
            if ($search !== null && App::instance()->isNativeComponent('search')) {
                try {
                    $pages = $pages->search($search, ['fields' => self::SEARCH_FIELDS]);
                    $search = null;
                } catch (Throwable) {
                    // Retry after validation if reading an invalid Page interrupted native search.
                }
            }

            // A custom search may depend on seeing the full validated collection before status filters apply.
            $statusFilters = $search === null && $orderListQuery !== null ? $this->statusFilters($orderListQuery) : [];
            $successfulOrdersQuery = OrderListQuery::successful();
            $summaries = [];

            foreach ($pages as $page) {
                if ($statusFilters !== [] && $this->couldMatchStoredStatuses($page, $statusFilters) === false) {
                    continue;
                }

                try {
                    $data = $this->orderPageStore->data($page);
                } catch (OrderStorageException) {
                    // Match trusted Order queries: malformed children remain invisible but do not hide valid siblings.
                    error_log('Stripe Checkout: ' . PersistenceErrorCode::ORDER_INVALID);
                    continue;
                }

                /** @var OrderPage $page The store rejects every other Page model above. */
                $orderSummary = $this->summary($page, $data);
                $summaries[] = $orderSummary;

                if ($overviewPeriods === []) {
                    continue;
                }

                $confirmedAt = $this->matches($orderSummary, $successfulOrdersQuery) ? $orderSummary->confirmedAt() : null;
                $paidOrderTotal = $orderSummary->paymentStatus() === PaymentStatus::Paid ? $orderSummary->total() : null;
                /** @var list<array{status: string, createdAt: int, amount: string, currency: string}> $refunds */
                $refunds = $data['refunds'] ?? [];

                foreach ($overviewPeriods as $overviewPeriod) {
                    $overviewPeriod->record(confirmedAt: $confirmedAt, paidOrderTotal: $paidOrderTotal, refunds: $refunds);
                }
            }
        } catch (OrderStorageException) {
            throw new OrderQueryException();
        }

        return $search === null ? $summaries : $this->searchValidatedSummaries($summaries, $search);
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

    /** @param array<string, list<string>> $statusFilters */
    private function couldMatchStoredStatuses(Page $page, array $statusFilters): bool
    {
        try {
            // Use the canonical language and version that the store validates below.
            $fields = $page->version('latest')->read('default');
        } catch (Throwable) {
            // The canonical read owns failure handling for unreadable orders.
            return true;
        }

        foreach ($statusFilters as $field => $statuses) {
            if (in_array($fields[$field] ?? null, $statuses, true) === false) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $data */
    private function summary(OrderPage $orderPage, array $data): OrderSummary
    {
        $customerEmail = null;

        if (isset($data['customer'])) {
            /** @var array{email: ?string} $customer */
            $customer = $data['customer'];
            $customerEmail = $customer['email'] === '' ? null : $customer['email'];
        }

        /** @var string $orderUuid */
        $orderUuid = $data['uuid'];
        /** @var string $orderNumber */
        $orderNumber = $data['orderNumber'];
        /** @var string $createdAt */
        $createdAt = $data['createdAt'];
        // The stored paidAt also covers completed Checkouts that required no payment.
        /** @var string|null $confirmedAt */
        $confirmedAt = $data['paidAt'] ?? null;
        /** @var string $checkoutStatus */
        $checkoutStatus = $data['checkoutStatus'];
        /** @var string $paymentStatus */
        $paymentStatus = $data['paymentStatus'];
        /** @var string $refundStatus */
        $refundStatus = $data['refundStatus'];
        /** @var string $disputeStatusValue */
        $disputeStatusValue = $data['disputeStatus'];
        $disputeStatus = DisputeStatus::from($disputeStatusValue);
        /** @var list<array{status: string, evidenceDueBy: ?int}> $disputes */
        $disputes = $data['disputes'] ?? [];
        /** @var list<array<string, mixed>> $events */
        $events = $data['events'] ?? [];
        /** @var list<array<string, mixed>> $lifecycleDeliveries */
        $lifecycleDeliveries = $data['lifecycleDeliveries'] ?? [];
        $orderPageUuid = OrderData::pageUuid($orderUuid);

        return new OrderSummary(
            orderPage: $orderPage,
            orderPageUuid: $orderPageUuid,
            orderNumber: $orderNumber,
            createdAt: OrderData::date($createdAt),
            confirmedAt: $confirmedAt === null ? null : OrderData::date($confirmedAt),
            customerEmail: $customerEmail,
            checkoutStatus: CheckoutStatus::from($checkoutStatus),
            paymentStatus: PaymentStatus::from($paymentStatus),
            refundStatus: RefundStatus::from($refundStatus),
            disputeStatus: $disputeStatus,
            earliestDisputeResponseDeadline: $disputeStatus === DisputeStatus::NeedsResponse
                ? self::earliestDisputeResponseDeadline($disputes)
                : null,
            total: $this->total($data),
            failedEvents: $this->hasFailedEntry($events),
            failedHooks: $this->hasFailedEntry($lifecycleDeliveries),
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

    /** @param array<string, mixed> $data */
    private function total(array $data): ?Money
    {
        if (isset($data['total']) === false) {
            return null;
        }

        return $this->stripeCurrencyRegistry->toMoney($this->stripeCurrencyRegistry->fromDecimal(
            OrderData::string($data['total']),
            OrderData::string($data['currency']),
        ));
    }

    /** @param list<array<string, mixed>> $entries */
    private function hasFailedEntry(array $entries): bool
    {
        foreach ($entries as $entry) {
            if ($entry['status'] === 'failed') {
                return true;
            }
        }

        return false;
    }

    private function matches(OrderSummary $orderSummary, OrderListQuery $orderListQuery): bool
    {
        if (
            $orderListQuery->checkoutStatuses() !== []
            && in_array($orderSummary->checkoutStatus(), $orderListQuery->checkoutStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $orderListQuery->paymentStatuses() !== []
            && in_array($orderSummary->paymentStatus(), $orderListQuery->paymentStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $orderListQuery->refundStatuses() !== []
            && in_array($orderSummary->refundStatus(), $orderListQuery->refundStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $orderListQuery->disputeStatuses() !== []
            && in_array($orderSummary->disputeStatus(), $orderListQuery->disputeStatuses(), true) === false
        ) {
            return false;
        }

        if ($orderListQuery->attentionFilters() === []) {
            return true;
        }

        foreach ($orderListQuery->attentionFilters() as $attentionFilter) {
            $matches = match ($attentionFilter) {
                OrderAttentionFilter::FailedEvents => $orderSummary->failedEvents(),
                OrderAttentionFilter::FailedHooks => $orderSummary->failedHooks(),
            };

            if ($matches) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<OrderSummary> $summaries
     * @return list<OrderSummary>
     */
    private function searchValidatedSummaries(array $summaries, string $search): array
    {
        $pages = new Pages(array_map(
            static fn(OrderSummary $orderSummary): OrderPage => $orderSummary->orderPage(),
            $summaries,
        ));

        try {
            $matches = $pages->search($search, ['fields' => self::SEARCH_FIELDS]);
        } catch (Throwable) {
            // Kirby renders uncaught field exceptions verbatim, including messages from custom search providers.
            throw new OrderQueryException(OrderErrorCode::SEARCH_UNAVAILABLE);
        }

        // Intersect with the validated summaries so a search override cannot introduce other Pages.
        return array_values(array_filter(
            $summaries,
            static fn(OrderSummary $orderSummary): bool => $matches->has($orderSummary->orderPage()->id()),
        ));
    }
}
