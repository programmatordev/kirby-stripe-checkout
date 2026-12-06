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

    private OrderPageStore $orders;

    private StripeCurrencyRegistry $currencyRegistry;

    public function __construct(private App $kirby)
    {
        $this->orders = new OrderPageStore($kirby);
        $this->currencyRegistry = new StripeCurrencyRegistry();
    }

    public function query(OrderListQuery $query): OrderListResult
    {
        $summaries = array_values(array_filter(
            $this->summaries(query: $query),
            fn(OrderSummary $summary): bool => $this->matches($summary, $query),
        ));

        usort($summaries, static function (OrderSummary $left, OrderSummary $right): int {
            $createdAt = $right->createdAt()->getTimestamp() <=> $left->createdAt()->getTimestamp();

            // Persisted timestamps have second precision; UUIDs keep page boundaries stable when Orders share one second.
            return $createdAt !== 0
                ? $createdAt
                : strcmp($left->pageUuid(), $right->pageUuid());
        });

        $indexed = [];

        foreach ($summaries as $summary) {
            $indexed[$summary->pageUuid()] = $summary;
        }

        /** @var Collection<OrderSummary> $collection */
        $collection = new Collection($indexed);

        try {
            $page = $collection->paginate(self::LIMIT, $query->page());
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
        $query = OrderListQuery::successful();
        $summaries = array_filter(
            $summaries,
            fn(OrderSummary $summary): bool => $this->matches($summary, $query),
        );

        // Sort by confirmation so a delayed payment can bring an older order into the Overview.
        // The stored paidAt also covers checkouts that completed without requiring payment.
        usort($summaries, static function (OrderSummary $left, OrderSummary $right): int {
            $paidAtComparison = $right->paidAt() <=> $left->paidAt();

            return $paidAtComparison !== 0
                ? $paidAtComparison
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
        $query = OrderListQuery::requiringDisputeResponse();
        $summaries = array_filter(
            $summaries,
            fn(OrderSummary $summary): bool => $this->matches($summary, $query),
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
    private function summaries(array $overviewPeriods = [], ?OrderListQuery $query = null): array
    {
        PluginPermissions::require($this->kirby, 'orders.read');

        try {
            if (Uuids::enabled() === false) {
                throw new OrderStorageException(PersistenceErrorCode::UUID_UNAVAILABLE);
            }

            $pages = $this->orders->container()?->childrenAndDrafts() ?? new Pages();
            $search = $query?->search();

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
            $statusFilters = $search === null && $query !== null ? $this->statusFilters($query) : [];
            $successfulOrdersQuery = OrderListQuery::successful();
            $summaries = [];

            foreach ($pages as $page) {
                if ($statusFilters !== [] && $this->couldMatchStoredStatuses($page, $statusFilters) === false) {
                    continue;
                }

                try {
                    $data = $this->orders->data($page);
                } catch (OrderStorageException) {
                    // Match trusted Order queries: malformed children remain invisible but do not hide valid siblings.
                    error_log('Stripe Checkout: ' . PersistenceErrorCode::ORDER_INVALID);
                    continue;
                }

                /** @var OrderPage $page The store rejects every other Page model above. */
                $summary = $this->summary($page, $data);
                $summaries[] = $summary;

                if ($overviewPeriods === []) {
                    continue;
                }

                $confirmedAt = $this->matches($summary, $successfulOrdersQuery) ? $summary->paidAt() : null;
                $paidOrderTotal = $summary->paymentStatus() === PaymentStatus::Paid ? $summary->total() : null;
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
    private function statusFilters(OrderListQuery $query): array
    {
        return array_filter([
            'checkoutstatus' => array_column($query->checkoutStatuses(), 'value'),
            'paymentstatus' => array_column($query->paymentStatuses(), 'value'),
            'refundstatus' => array_column($query->refundStatuses(), 'value'),
            'disputestatus' => array_column($query->disputeStatuses(), 'value'),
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
    private function summary(OrderPage $page, array $data): OrderSummary
    {
        $customerEmail = null;

        if (isset($data['customer'])) {
            /** @var array{email: ?string} $customer */
            $customer = $data['customer'];
            $customerEmail = $customer['email'] === '' ? null : $customer['email'];
        }

        /** @var string $uuid */
        $uuid = $data['uuid'];
        /** @var string $orderNumber */
        $orderNumber = $data['orderNumber'];
        /** @var string $createdAt */
        $createdAt = $data['createdAt'];
        /** @var string|null $paidAt */
        $paidAt = $data['paidAt'] ?? null;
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
        $pageUuid = OrderData::pageUuid($uuid);

        return new OrderSummary(
            orderPage: $page,
            pageUuid: $pageUuid,
            orderNumber: $orderNumber,
            createdAt: OrderData::date($createdAt),
            paidAt: $paidAt === null ? null : OrderData::date($paidAt),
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

        return $this->currencyRegistry->toMoney($this->currencyRegistry->fromDecimal(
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

    private function matches(OrderSummary $summary, OrderListQuery $query): bool
    {
        if (
            $query->checkoutStatuses() !== []
            && in_array($summary->checkoutStatus(), $query->checkoutStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $query->paymentStatuses() !== []
            && in_array($summary->paymentStatus(), $query->paymentStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $query->refundStatuses() !== []
            && in_array($summary->refundStatus(), $query->refundStatuses(), true) === false
        ) {
            return false;
        }

        if (
            $query->disputeStatuses() !== []
            && in_array($summary->disputeStatus(), $query->disputeStatuses(), true) === false
        ) {
            return false;
        }

        if ($query->attentionFilters() === []) {
            return true;
        }

        foreach ($query->attentionFilters() as $attentionFilter) {
            $matches = match ($attentionFilter) {
                OrderAttentionFilter::FailedEvents => $summary->failedEvents(),
                OrderAttentionFilter::FailedHooks => $summary->failedHooks(),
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
            static fn(OrderSummary $summary): OrderPage => $summary->orderPage(),
            $summaries,
        ));
        $matches = $pages->search($search, ['fields' => self::SEARCH_FIELDS]);

        // Intersect with the validated summaries so a search override cannot introduce other Pages.
        return array_values(array_filter(
            $summaries,
            static fn(OrderSummary $summary): bool => $matches->has($summary->orderPage()->id()),
        ));
    }
}
