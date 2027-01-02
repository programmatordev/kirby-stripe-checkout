<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use DateTimeImmutable;
use InvalidArgumentException;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Data\Yaml;
use Kirby\Exception\PermissionException;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPagePanel;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\PaymentSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;
use ProgrammatorDev\StripeCheckout\Panel\OrderAttentionFilter;
use ProgrammatorDev\StripeCheckout\Panel\OrderListing;
use ProgrammatorDev\StripeCheckout\Panel\OrderListQuery;
use ProgrammatorDev\StripeCheckout\Panel\OrderListResult;
use ProgrammatorDev\StripeCheckout\Panel\OrdersPresenter;
use ProgrammatorDev\StripeCheckout\Panel\OrderViewController;
use ProgrammatorDev\StripeCheckout\Panel\OverviewPresenter;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;

/**
 * @phpstan-type OrdersFieldProps array{
 *     rows: list<array{title: array{text: string, href: string}}>,
 *     filters?: array<string, list<string>>,
 *     search?: string,
 *     pagination?: array<string, int|bool>,
 *     loadError?: string,
 *     resetSearchUrl?: string
 * }
 * @phpstan-type OverviewFieldProps array{
 *     type: string,
 *     stats: list<array{label: string, value: string}>,
 *     sections: array<string, array{rows: list<array{title: array{text: string}}>, viewAllUrl: string}>,
 *     loadError?: string
 * }
 */
final class OrderListingTest extends KirbyTestCase
{
    private int $sequence = 0;

    public function testOverviewShowsAtMostTenOrdersInSuccessOrder(): void
    {
        $this->startListing();
        // Once Orders exist, the Panel treats missing Settings as a configuration error.
        (new StripeCheckoutPageStore($this->kirby))->initialize();
        $delayed = $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-01T10:00:00Z')),
            PaymentStatus::Pending,
        );

        for ($day = 2; $day <= 12; $day++) {
            $orderPage = $this->createOrder(new DateTimeImmutable(sprintf('2026-10-%02dT10:00:00Z', $day)));
            $this->complete($orderPage, $day === 12 ? PaymentStatus::NoPaymentRequired : PaymentStatus::Paid);
        }

        $this->complete($this->createOrder(new DateTimeImmutable('2026-10-14T10:00:00Z')), PaymentStatus::Pending);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-10-15T10:00:00Z')), PaymentStatus::Failed);
        $this->complete($delayed, PaymentStatus::Paid, ['paidAt' => '2026-10-13T10:00:00Z']);

        $overview = $this->overviewTab();
        $this->assertSame('stripe-checkout-overview', $overview['type']);
        $this->assertArrayNotHasKey('disputesNeedingResponse', $overview['sections']);
        $successfulOrders = $overview['sections']['successfulOrders'];

        $this->assertSame(
            ['ORDER-1', 'ORDER-12', 'ORDER-11', 'ORDER-10', 'ORDER-9', 'ORDER-8', 'ORDER-7', 'ORDER-6', 'ORDER-5', 'ORDER-4'],
            array_column(array_column($successfulOrders['rows'], 'title'), 'text'),
        );
        parse_str((string) parse_url($successfulOrders['viewAllUrl'], PHP_URL_QUERY), $filters);
        $this->assertSame([
            'tab' => 'orders',
            'checkoutStatus' => 'complete',
            'payment' => 'paid,no_payment_required',
        ], $filters);
    }

    public function testOverviewShowsAnEmptyStoreWithoutReportingAnError(): void
    {
        $this->startListing(['tab' => 'overview']);
        $overview = $this->overviewTab();

        $this->assertArrayNotHasKey('loadError', $overview);
        $this->assertSame([], $overview['sections']['successfulOrders']['rows']);
        $stats = array_column($overview['stats'], 'value', 'label');
        $this->assertSame('0', $stats['Successful orders']);
        $this->assertSame('–', $stats['Paid order total']);
    }

    public function testOverviewReportsAnUnavailableStoreInsteadOfZeroSales(): void
    {
        $this->startListing(options: ['content.uuid' => false]);
        $overview = $this->overviewTab();

        $this->assertSame('Order data could not be loaded.', $overview['loadError'] ?? null);
        $this->assertSame([], $overview['stats']);
        $this->assertSame([], $overview['sections']);
    }

    public function testOverviewKeepsSalesRefundsAndDisputesWhenUnrelatedHistoryIsUnreadable(): void
    {
        $orderPage = $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-10-01T10:00:00Z')),
            refundAmount: '16.00',
            disputes: [['status' => 'needs_response', 'evidenceDueBy' => null]],
        );
        $orderPage->version('latest')->update([
            'subtotal' => 'invalid',
            'createdAt' => 'invalid',
        ]);

        $overview = (new OrderListing($this->kirby))->overview(new DateTimeImmutable('2026-10-15'));

        $this->assertSame(1, $overview->currentPeriod->successfulOrders());
        $this->assertTrue($overview->currentPeriod->paidOrderTotal('EUR')->isEqualTo(Money::of('32', 'EUR')));
        $this->assertTrue($overview->currentPeriod->refundTotal('EUR')->isEqualTo(Money::of('16', 'EUR')));
        $this->assertSame('ORDER-1', $overview->recentSuccessful()[0]->orderNumber());
        $this->assertSame('ORDER-1', $overview->requiringDisputeResponse()[0]->orderNumber());

        // The Orders index still needs the creation date to sort its rows.
        $this->expectException(OrderQueryException::class);
        (new OrderListing($this->kirby))->query(new OrderListQuery());
    }

    #[DataProvider('unreadableReportingFields')]
    public function testOverviewDoesNotShowPartialResultsWhenReportingDataIsUnreadable(string $field, string $value): void
    {
        $createdAt = new DateTimeImmutable('2026-10-01T10:00:00Z');
        $this->complete($this->createOrder($createdAt), PaymentStatus::Paid);
        $orderPage = $this->completeFinancial(
            $this->createOrder($createdAt),
            refundAmount: '16.00',
            disputes: [['status' => 'needs_response', 'evidenceDueBy' => null]],
        );
        $orderPage->version('latest')->update([$field => $value]);

        $overview = OverviewPresenter::present($this->kirby, new DateTimeImmutable('2026-10-15'));

        $this->assertSame('Order data could not be loaded.', $overview['loadError'] ?? null);
        $this->assertSame([], $overview['stats']);
        $this->assertSame([], $overview['sections']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableReportingFields(): iterable
    {
        yield 'unknown payment status' => ['paymentStatus', 'unknown'];
        yield 'invalid confirmation date' => ['paidAt', 'invalid'];
        yield 'invalid paid amount' => ['total', 'invalid'];
        yield 'missing refund records' => ['refunds', '[]'];
        yield 'unreadable refund records' => ['refunds', '[private-invalid-yaml'];
        yield 'unknown refund status' => ['refunds', '- {status: unknown}'];
        yield 'invalid response deadline' => ['disputes', '- {status: needs_response, evidenceDueBy: invalid}'];
        yield 'unknown dispute status alongside an active dispute' => ['disputes', Yaml::encode([
            ['status' => 'unknown', 'evidenceDueBy' => 1791021600],
            ['status' => 'needs_response', 'evidenceDueBy' => null],
        ])];
    }

    public function testOverviewCountsOnlySuccessfulRefundsWhenAnotherRefundIsPending(): void
    {
        $orderPage = $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-10-01T10:00:00Z')),
            refundAmount: '16.00',
        );
        $refunds = $orderPage->content()->get('refunds')->yaml();
        $refunds[] = [
            ...OrderData::map($refunds[0]),
            'stripeRefundId' => 're_pending',
            'status' => 'pending',
        ];
        $orderPage->version('latest')->update([
            'refunds' => Yaml::encode($refunds),
            'refundStatus' => 'pending',
            'refundHasActive' => 'true',
        ]);

        $overview = (new OrderListing($this->kirby))->overview(new DateTimeImmutable('2026-10-15'));
        $this->assertTrue($overview->currentPeriod->refundTotal('EUR')->isEqualTo(Money::of('16', 'EUR')));
    }

    public function testOverviewReadsCustomerDetailsOnlyForVisibleRows(): void
    {
        $createdAt = new DateTimeImmutable('2026-10-01T10:00:00Z');
        $oldest = $this->complete($this->createOrder($createdAt), PaymentStatus::Paid);
        $oldest->version('latest')->update(['customer' => '[private-invalid-yaml']);

        for ($day = 1; $day <= 10; $day++) {
            $this->complete($this->createOrder($createdAt->modify("+$day days")), PaymentStatus::Paid);
        }

        $overview = (new OrderListing($this->kirby))->overview(new DateTimeImmutable('2026-10-15'));
        $this->assertSame(11, $overview->currentPeriod->successfulOrders());
        $this->assertSame('ORDER-2', $overview->recentSuccessful()[9]->orderNumber());
    }

    public function testOverviewComparesCompleteDaysAndCountsRefundsByTheirOwnDate(): void
    {
        $this->completeFinancial($this->createOrder(new DateTimeImmutable('2026-03-15T23:59:59Z')), refundAmount: '8.00');
        $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-02-13T10:00:00Z')),
            refundAmount: '16.00',
            refundCreatedAt: new DateTimeImmutable('2026-03-16T00:00:00Z'),
        );
        $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-03-15T10:00:00Z')),
            PaymentStatus::Paid,
            ['paidAt' => '2026-03-16T00:00:00Z', 'total' => '48.00'],
        );
        $this->complete($this->createOrder(new DateTimeImmutable('2026-04-14T22:59:59Z')), PaymentStatus::Paid);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-04-01T10:00:00Z')), PaymentStatus::NoPaymentRequired);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-04-02T10:00:00Z')), PaymentStatus::Pending);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-04-14T23:00:00Z')), PaymentStatus::Paid);
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Europe/Lisbon');
            $stats = OverviewPresenter::present($this->kirby, new DateTimeImmutable('2026-04-15T12:00:00Z'))['stats'];
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $stats = array_column($stats, null, 'label');
        $this->assertSame('3', $stats['Successful orders']['value']);
        $this->assertSame('+200%', $stats['Successful orders']['info'] ?? null);
        $this->assertSame('€80.00', $stats['Paid order total']['value']);
        $this->assertSame('+150%', $stats['Paid order total']['info'] ?? null);
        $this->assertSame('€40.00', $stats['Average paid order value']['value']);
        $this->assertSame('+25%', $stats['Average paid order value']['info'] ?? null);
        $this->assertSame('€16.00', $stats['Refunds']['value']);
        $this->assertSame('+100%', $stats['Refunds']['info'] ?? null);
        $this->assertArrayNotHasKey('theme', $stats['Refunds']);
    }

    public function testOverviewKeepsMoneyInItsOwnCurrencyAndHandlesNoPreviousActivity(): void
    {
        $createdAt = new DateTimeImmutable('2026-04-01T12:00:00Z');
        $this->complete($this->createOrder($createdAt), PaymentStatus::Paid);
        $this->complete(
            $this->createOrder($createdAt, currency: 'USD'),
            PaymentStatus::Paid,
            ['total' => '56.00'],
        );

        $stats = OverviewPresenter::present($this->kirby, new DateTimeImmutable('2026-04-15T12:00:00Z'))['stats'];
        $stats = array_column($stats, null, 'label');
        $this->assertSame('2', $stats['Successful orders']['value']);
        $this->assertSame('€32.00', $stats['Paid order total (EUR)']['value']);
        $this->assertSame('$56.00', $stats['Paid order total (USD)']['value']);
        $this->assertSame('No previous activity', $stats['Paid order total (USD)']['info'] ?? null);
    }

    public function testOverviewStartsEachComparisonPeriodAtTheBeginningOfItsLocalDay(): void
    {
        $this->complete($this->createOrder(new DateTimeImmutable('2026-01-07T05:30:00Z')), PaymentStatus::Paid);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-02-06T05:30:00Z')), PaymentStatus::Paid);
        $previousTimezone = date_default_timezone_get();

        try {
            // Havana skips midnight on this date. The earlier cutoffs still start at 00:00 local time.
            date_default_timezone_set('America/Havana');
            $stats = OverviewPresenter::present($this->kirby, new DateTimeImmutable('2026-03-08T12:00:00Z'))['stats'];
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $stats = array_column($stats, null, 'label');
        $this->assertSame('1', $stats['Successful orders']['value']);
        $this->assertSame('0%', $stats['Successful orders']['info'] ?? null);
    }

    public function testOverviewUsesTheFirstMidnightWhenTheLocalDayStartsTwice(): void
    {
        $this->complete($this->createOrder(new DateTimeImmutable('2026-10-24T23:59:59Z')), PaymentStatus::Paid);
        $this->complete($this->createOrder(new DateTimeImmutable('2026-10-25T00:30:00Z')), PaymentStatus::Paid);
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Atlantic/Azores');
            $orderListing = new OrderListing($this->kirby);
            $onTransitionDay = $orderListing->overview(new DateTimeImmutable('2026-10-25T12:00:00Z'));
            $thirtyDaysLater = $orderListing->overview(new DateTimeImmutable('2026-11-24T12:00:00Z'));
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $this->assertSame(1, $onTransitionDay->currentPeriod->successfulOrders());
        $this->assertSame(1, $thirtyDaysLater->currentPeriod->successfulOrders());
        $this->assertSame(1, $thirtyDaysLater->previousPeriod->successfulOrders());
    }

    public function testOverviewComparesAverageOrderValuesBeforeRoundingForDisplay(): void
    {
        $previousPeriod = new DateTimeImmutable('2026-03-10T12:00:00Z');
        $currentPeriod = new DateTimeImmutable('2026-04-01T12:00:00Z');
        $this->complete($this->createOrder($previousPeriod), PaymentStatus::Paid, ['total' => '1.00']);
        $this->complete($this->createOrder($previousPeriod), PaymentStatus::Paid, ['total' => '1.01']);
        $this->complete($this->createOrder($currentPeriod), PaymentStatus::Paid, ['total' => '1.00']);

        $stats = OverviewPresenter::present($this->kirby, new DateTimeImmutable('2026-04-15T12:00:00Z'))['stats'];
        $stats = array_column($stats, null, 'label');
        $this->assertSame('€1.00', $stats['Average paid order value']['value']);
        $this->assertSame('-0.5%', $stats['Average paid order value']['info'] ?? null);
    }

    public function testOverviewShowsAtMostFiveOrdersByTheirEarliestDisputeResponseDeadline(): void
    {
        $dispute = static fn(string $disputeStatus, string|int|null $evidenceDueBy = null): array => [
            'status' => $disputeStatus,
            'evidenceDueBy' => $evidenceDueBy,
        ];
        $disputesByOrder = [
            [$dispute('needs_response', 0)],
            [
                $dispute('warning_needs_response', '2026-10-20T10:00:00Z'),
                $dispute('needs_response', '2026-10-12T10:00:00Z'),
                $dispute('needs_response', 0),
                $dispute('under_review', '2026-10-08T10:00:00Z'),
            ],
            [$dispute('appeal_needs_response', '2026-10-11T10:00:00Z')],
            [$dispute('needs_response', '2026-10-13T10:00:00Z')],
            [$dispute('needs_response', '2026-10-13T10:00:00Z')],
            [$dispute('needs_response')],
            [$dispute('under_review', '2026-10-07T10:00:00Z')],
        ];
        $createdAt = new DateTimeImmutable('2026-10-01T10:00:00Z');

        foreach ($disputesByOrder as $disputes) {
            $this->completeFinancial($this->createOrder($createdAt), refundAmount: '16.00', disputes: $disputes);
        }

        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('UTC');
            $sections = OverviewPresenter::present($this->kirby)['sections'];
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $disputesNeedingResponse = $sections['disputesNeedingResponse'];
        $this->assertSame(['successfulOrders', 'disputesNeedingResponse'], array_keys($sections));
        $this->assertSame(
            ['ORDER-3', 'ORDER-2', 'ORDER-4', 'ORDER-5', 'ORDER-1'],
            array_column(array_column($disputesNeedingResponse['rows'], 'title'), 'text'),
        );
        $this->assertSame('12 Oct 2026 10:00', $disputesNeedingResponse['rows'][1]['evidenceDueBy'] ?? null);
        $this->assertSame('–', $disputesNeedingResponse['rows'][4]['evidenceDueBy'] ?? null);
        $this->assertSame(['title', 'evidenceDueBy'], self::mobileColumnNames($disputesNeedingResponse['columns']));
        $this->assertStringStartsWith('/stripe-checkout?', $disputesNeedingResponse['viewAllUrl']);
        parse_str((string) parse_url($disputesNeedingResponse['viewAllUrl'], PHP_URL_QUERY), $filters);
        $this->assertSame([
            'tab' => 'orders',
            'dispute' => 'needs_response',
        ], $filters);
    }

    public function testPanelOrderDatesUseTheStoreTimezoneAndOperatorsLocale(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.test',
                'language' => 'pt_PT',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
        );
        $this->kirby = $this->environment->app();
        $orderPage = $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-07-01T22:30:00Z')),
            PaymentStatus::Paid,
            ['paidAt' => '2026-07-01T23:59:48Z'],
        );
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Europe/Lisbon');
            $orders = OrdersPresenter::present($this->kirby);
            $overview = OverviewPresenter::present($this->kirby)['sections']['successfulOrders'];
            $detail = (new OrderViewController($orderPage))->versions()['latest'];
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $this->assertSame('01 jul. 2026 23:30', $orders['rows'][0]['createdAt']);
        $this->assertSame('02 jul. 2026 00:59', $overview['rows'][0]['confirmedAt'] ?? null);
        $this->assertSame('02 jul. 2026 00:59:48', $detail[strtolower(OrderPagePanel::handle('formattedPaidAt'))] ?? null);
    }

    public function testDefaultLedgerAndNativePartialSearchUseSavedOrderFields(): void
    {
        $older = $this->createOrder(new DateTimeImmutable('2026-10-01T10:00:00Z'));
        $completed = $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
            PaymentStatus::Paid,
            [
                'stripeCheckoutSessionId' => 'cs_listing',
                'stripeCustomerId' => 'cus_listing',
                'customer' => [
                    'email' => 'Buyer@Example.test',
                    'individualName' => 'Ana Silva',
                    'businessName' => null,
                    'phone' => null,
                    'taxIds' => [],
                ],
            ],
        );
        $orderListing = new OrderListing($this->kirby);

        $default = $orderListing->query(new OrderListQuery());
        $this->assertSame(
            [self::uuidString($completed), self::uuidString($older)],
            self::orderPageUuids($default),
        );
        $orderSummary = $default->summaries()[0];
        $this->assertSame('Buyer@Example.test', $orderSummary->customerEmail());
        $this->assertSame(PaymentStatus::Paid, $orderSummary->paymentStatus());
        $this->assertSame('32.00', (string) $orderSummary->total()?->getAmount());

        $this->assertSame(
            [self::uuidString($older)],
            self::orderPageUuids($orderListing->query(new OrderListQuery(
                checkoutStatuses: [CheckoutStatus::Creating],
                paymentStatuses: [],
            ))),
        );

        $searches = [
            $orderSummary->orderNumber(),
            substr($orderSummary->orderNumber(), 4, 8),
            substr(self::uuidString($completed), -8),
            'cs_list',
            'CUS_LIST',
            'buyer@EXAMPLE',
            'ana sil',
        ];

        foreach ($searches as $search) {
            $orderListResult = $orderListing->query(new OrderListQuery(search: $search));
            $this->assertSame([self::uuidString($completed)], self::orderPageUuids($orderListResult));
        }

        $this->assertSame([], $orderListing->query(new OrderListQuery(search: 'unavailable'))->summaries());
        $this->assertSame([], $orderListing->query(new OrderListQuery(search: 'missing'))->summaries());
    }

    #[DataProvider('unreadableOrderDetails')]
    public function testReadableRowCanLeadToASafeOrderDetailError(string $field, string $value): void
    {
        $this->startListing(['tab' => 'technical']);
        $orderPage = $this->createOrder(new DateTimeImmutable('2026-10-03'));
        $orderPage->version('latest')->update([$field => $value]);

        /** @var OrdersFieldProps $orders */
        $orders = OrdersPresenter::present($this->kirby);
        $this->assertSame('ORDER-1', $orders['rows'][0]['title']['text'] ?? null);
        $kirby = $this->kirby->clone();
        $kirby->impersonate('panel-admin');
        $response = $kirby->panel()->router()?->call(ltrim($orders['rows'][0]['title']['href'], '/'));
        $this->assertNotNull($response);
        $this->assertSame(500, $response->code());
        $this->assertStringNotContainsString($value, $response->body());
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        $this->assertSame('This order could not be opened.', $body['message'] ?? null);
        $this->assertArrayNotHasKey('view', $body);
    }

    /** @return iterable<string, array{string, string}> */
    public static function unreadableOrderDetails(): iterable
    {
        yield 'invalid purchase amount' => ['subtotal', 'private-invalid-value'];
        yield 'unreadable structure' => ['initiatingLineItems', '[private-invalid-yaml'];
    }

    public function testCustomSearchReceivesTheInventoryOnceAndCannotReplaceOrAddOrders(): void
    {
        $calls = [];
        /**
         * @param Pages<Page> $pages
         * @return Pages<Page>
         */
        $search = static function (App $kirby, Pages $pages) use (&$calls): Pages {
            $calls[] = $pages->keys();
            $paid = $pages->get(OrderSchema::ORDERS_PAGE_ID . '/listing-order-01') ?? self::fail('Expected a searchable Order.');
            $pages->add(new Page([
                'slug' => 'foreign',
                'content' => ['paymentStatus' => 'paid'],
            ]));
            $pages->add(new Page([
                'parent' => $paid->parent(),
                'slug' => $paid->uid(),
            ]));

            return $pages;
        };
        $this->startListing(options: [
            'extensions' => ['components' => ['search' => $search]],
        ]);
        $createdAt = new DateTimeImmutable('2026-10-01T10:00:00Z');
        $paid = $this->complete($this->createOrder($createdAt), PaymentStatus::Paid);
        $unpaid = $this->createOrder($createdAt);
        $unpaid->version('latest')->update(['subtotal' => 'invalid']);
        $this->createOrder($createdAt)->version('latest')->update(['uuid' => 'mismatched']);

        $orderListResult = (new OrderListing($this->kirby))->query(new OrderListQuery(
            search: 'custom search',
            paymentStatuses: [PaymentStatus::Paid],
        ));

        $this->assertCount(1, $calls);
        $this->assertEqualsCanonicalizing([$paid->id(), $unpaid->id()], $calls[0]);
        $this->assertSame([self::uuidString($paid)], self::orderPageUuids($orderListResult));
    }

    public function testStatusAndAttentionFiltersRemainIndependent(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(hooks: [
            'programmatordev.stripe-checkout.order.created' => function (OrderPage $order): void {
                if ($order->slug() === 'listing-order-03') {
                    throw new \RuntimeException('Expected listener failure.');
                }
            },
        ]);
        $this->kirby = $this->environment->app();

        $partial = $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-10-01T10:00:00Z')),
            refundAmount: '16.00',
            disputes: [[
                'status' => 'needs_response',
                'evidenceDueBy' => '2026-10-02T10:00:00Z',
            ]],
        );
        $full = $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
            refundAmount: '32.00',
        );
        $pending = $this->complete($this->createOrder(new DateTimeImmutable('2026-10-03T10:00:00Z')), PaymentStatus::Pending);
        $failed = $this->complete($this->createOrder(new DateTimeImmutable('2026-10-04T10:00:00Z')), PaymentStatus::Failed);
        $free = $this->complete($this->createOrder(new DateTimeImmutable('2026-10-05T10:00:00Z')), PaymentStatus::NoPaymentRequired);
        $this->addFailedEvent($partial);
        $orderListing = new OrderListing($this->kirby);

        $cases = [
            [new OrderListQuery(paymentStatuses: [PaymentStatus::Pending]), $pending],
            [new OrderListQuery(paymentStatuses: [PaymentStatus::Failed]), $failed],
            [new OrderListQuery(paymentStatuses: [PaymentStatus::NoPaymentRequired]), $free],
            [new OrderListQuery(refundStatuses: [RefundStatus::Partial]), $partial],
            [new OrderListQuery(refundStatuses: [RefundStatus::Full]), $full],
            [new OrderListQuery(disputeStatuses: [DisputeStatus::NeedsResponse]), $partial],
            [new OrderListQuery(attentionFilters: [OrderAttentionFilter::FailedEvents]), $partial],
            [new OrderListQuery(attentionFilters: [OrderAttentionFilter::FailedHooks]), $pending],
            [new OrderListQuery(paymentStatuses: [PaymentStatus::Paid], attentionFilters: OrderAttentionFilter::cases()), $partial],
        ];

        foreach ($cases as [$orderListQuery, $expected]) {
            $orderListResult = $orderListing->query($orderListQuery);
            $this->assertSame([self::uuidString($expected)], self::orderPageUuids($orderListResult));
        }

        $attention = $orderListing->query(new OrderListQuery(attentionFilters: OrderAttentionFilter::cases()));
        $this->assertSame(
            [self::uuidString($pending), self::uuidString($partial)],
            self::orderPageUuids($attention),
        );

        $this->assertSame(
            [self::uuidString($full), self::uuidString($partial)],
            self::orderPageUuids($orderListing->query(new OrderListQuery(
                paymentStatuses: [PaymentStatus::Paid],
            ))),
        );
        $this->assertSame(
            [self::uuidString($free), self::uuidString($full), self::uuidString($partial)],
            self::orderPageUuids($orderListing->query(new OrderListQuery(paymentStatuses: [
                PaymentStatus::Paid,
                PaymentStatus::NoPaymentRequired,
            ]))),
        );

        foreach (['pi_listing-order-01', 'pm_listing-order-01', 're_listing-order-01', 'du_listing-order-01', 'evt_listing'] as $search) {
            $orderListResult = $orderListing->query(new OrderListQuery(search: $search));
            $this->assertSame([self::uuidString($partial)], self::orderPageUuids($orderListResult));
        }

        $search = 're_listing-order-01';
        $paidSearch = $orderListing->query(new OrderListQuery(
            search: $search,
            paymentStatuses: [PaymentStatus::Paid],
        ));
        $pendingSearch = $orderListing->query(new OrderListQuery(
            search: $search,
            paymentStatuses: [PaymentStatus::Pending],
        ));

        $this->assertSame([self::uuidString($partial)], self::orderPageUuids($paidSearch));
        $this->assertSame([], $pendingSearch->summaries());
    }

    public function testOrdersPresenterShowsNativeOrderRowsWithoutProviderReads(): void
    {
        $orderPage = $this->completeFinancial(
            $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
            refundAmount: '16.00',
            disputes: [[
                'status' => 'needs_response',
                'evidenceDueBy' => '2026-10-03T10:00:00Z',
            ]],
        );
        $orderPage = (new OrderPageStore($this->kirby))->update(self::uuidString($orderPage), static fn(array $data): array => [
            ...$data,
            'customer' => [
                'email' => 'buyer@example.test',
                'individualName' => 'Ana Silva',
                'businessName' => null,
                'phone' => null,
                'taxIds' => [],
            ],
        ]);
        $response = OrdersPresenter::present($this->kirby);

        $this->assertArrayNotHasKey('loadError', $response);
        $this->assertSame([
            'limit' => 25,
            'page' => 1,
            'total' => 1,
            'details' => true,
        ], $response['pagination'] ?? null);
        $this->assertCount(1, $response['rows']);
        $row = $response['rows'][0];
        $this->assertSame([
            'href' => '/stripe-checkout/orders/' . $orderPage->slug(),
            'text' => $orderPage->title()->value(),
        ], $row['title']);
        $this->assertSame('buyer@example.test', $row['customer']);
        $this->assertSame([[
            'key' => 'payment-paid',
            'text' => 'Paid',
            'theme' => 'positive',
        ], [
            'key' => 'refund-partial',
            'text' => 'Partially refunded',
            'theme' => 'notice',
        ], [
            'key' => 'dispute-needs_response',
            'text' => 'Dispute needs response',
            'theme' => 'negative',
        ]], $row['status']);
        $this->assertArrayNotHasKey('attention', $row);

        $columns = $response['columns'] ?? null;
        $this->assertIsArray($columns);
        $this->assertContainsOnlyArray($columns);
        $this->assertSame('stripe-checkout-order-state', $columns['status']['type'] ?? null);
        $this->assertSame(['title', 'status'], self::mobileColumnNames($columns));
        $this->assertSame('right', $columns['total']['align'] ?? null);
        $this->assertArrayNotHasKey('width', $columns['title']);
        $this->assertArrayNotHasKey('attention', $columns);

        $overview = OverviewPresenter::present($this->kirby)['sections']['successfulOrders'];
        $this->assertSame(['title', 'confirmedAt', 'customer', 'status', 'total'], array_keys($overview['columns']));
        $this->assertSame(['title', 'total'], self::mobileColumnNames($overview['columns']));
        $this->assertSame($row['total'], $overview['rows'][0]['total']);
        $this->assertSame($row['status'], $overview['rows'][0]['status']);
    }

    public function testOrdersPresenterShowsADashForUnavailableCustomerAndTotal(): void
    {
        $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z'));
        $response = OrdersPresenter::present($this->kirby);

        $this->assertSame('–', $response['rows'][0]['customer']);
        $this->assertSame([[
            'key' => 'checkout-creating',
            'text' => 'Creating',
            'theme' => 'info',
        ]], $response['rows'][0]['status']);
        $this->assertSame('–', $response['rows'][0]['total']);
    }

    public function testOrdersPresenterShowsIncompleteCheckoutStates(): void
    {
        $states = [
            [CheckoutStatus::CreationUncertain, 'Creation uncertain', 'notice'],
            [CheckoutStatus::CreationFailed, 'Creation failed', 'negative'],
            [CheckoutStatus::Open, 'Open', 'info'],
            [CheckoutStatus::Expired, 'Expired', 'notice'],
        ];
        $expected = [];

        foreach ($states as [$checkoutStatus, $label, $theme]) {
            $orderPage = $this->withCheckoutStatus(
                orderPage: $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
                checkoutStatus: $checkoutStatus,
            );
            $orderNumber = OrderData::string($orderPage->title()->value());
            $expected[$orderNumber] = [[
                'key' => 'checkout-' . $checkoutStatus->value,
                'text' => $label,
                'theme' => $theme,
            ]];
        }

        foreach (OrdersPresenter::present($this->kirby)['rows'] as $row) {
            $title = OrderData::map($row['title'] ?? null);
            $orderNumber = OrderData::string($title['text'] ?? null);

            $this->assertSame($expected[$orderNumber] ?? null, $row['status'] ?? null);
        }
    }

    public function testOrdersPresenterFormatsMoneyForThePanelUserInsteadOfTheContentLanguage(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            languages: [[
                'code' => 'en',
                'default' => true,
                'locale' => 'en_US',
                'name' => 'English',
            ], [
                'code' => 'pt',
                'locale' => 'pt_PT',
                'name' => 'Português',
            ]],
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.com',
                'language' => 'pt_PT',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
        );
        $this->kirby = $this->environment->app();
        $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
            PaymentStatus::Paid,
        );
        $expected = Money::of('32.00', 'EUR')->formatToLocale('pt_PT');

        $this->assertSame($expected, OrdersPresenter::present($this->kirby)['rows'][0]['total']);

        $this->kirby->setCurrentLanguage('pt');

        $this->assertSame($expected, OrdersPresenter::present($this->kirby)['rows'][0]['total']);
    }

    public function testOrdersTabRestoresSearchAndFiltersAndRecoversFromAStalePage(): void
    {
        $this->startListing([
            'tab' => 'orders',
            'payment' => 'paid,no_payment_required',
            'search' => 'matching',
            'page' => '9',
        ]);
        $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-01')),
            PaymentStatus::Paid,
            ['stripeCheckoutSessionId' => 'cs_matching_1'],
        );
        $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-02')),
            PaymentStatus::NoPaymentRequired,
            ['stripeCheckoutSessionId' => 'cs_matching_2'],
        );
        $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-03')),
            PaymentStatus::Pending,
            ['stripeCheckoutSessionId' => 'cs_matching_3'],
        );
        $this->complete($this->createOrder(new DateTimeImmutable('2026-10-04')), PaymentStatus::Paid);

        $orders = $this->ordersTab();

        $this->assertSame(['paid', 'no_payment_required'], $orders['filters']['payment'] ?? null);
        $this->assertSame('matching', $orders['search'] ?? null);
        $this->assertSame(1, $orders['pagination']['page'] ?? null);
        $this->assertSame(['ORDER-2', 'ORDER-1'], array_column(array_column($orders['rows'], 'title'), 'text'));
    }

    public function testInvalidSearchCanBeResetWithoutDiscardingFilters(): void
    {
        $this->startListing([
            'tab' => 'orders',
            'payment' => 'paid,no_payment_required',
            'search' => "batch\n36",
            'page' => '3',
        ]);

        $orders = $this->ordersTab();

        $this->assertSame('Orders could not be searched.', $orders['loadError'] ?? null);
        $this->assertSame('/stripe-checkout?tab=orders&payment=paid%2Cno_payment_required', $orders['resetSearchUrl'] ?? null);
    }

    public function testOrdersTabDoesNotExposeCustomSearchErrors(): void
    {
        $this->startListing(['tab' => 'orders', 'search' => 'buyer'], [
            'extensions' => ['components' => [
                'search' => static fn(): never => throw new \RuntimeException('Private search details'),
            ]],
        ]);
        $this->createOrder(new DateTimeImmutable('2026-10-01'));

        $orders = $this->ordersTab();

        $this->assertSame('Orders could not be searched.', $orders['loadError'] ?? null);
        $this->assertSame('/stripe-checkout?tab=orders', $orders['resetSearchUrl'] ?? null);
        $this->assertSame([], $orders['rows']);
    }

    public function testOrdersReportsAnUnavailableStoreInsteadOfAnEmptyList(): void
    {
        $this->startListing(['tab' => 'orders', 'search' => 'buyer'], ['content.uuid' => false]);

        $response = OrdersPresenter::present($this->kirby);

        $this->assertSame('Order data could not be loaded.', $response['loadError'] ?? null);
        $this->assertArrayNotHasKey('resetSearchUrl', $response);
        $this->assertSame([], $response['rows']);
    }

    public function testOnlyTheRequestedAttentionFilterReadsItsLedger(): void
    {
        $this->startListing(['tab' => 'orders', 'attention' => 'failed_events']);
        $orderPage = $this->createOrder(new DateTimeImmutable('2026-10-01'));
        $orderPage->version('latest')->update(['events' => '[private-invalid-yaml']);
        $orderListing = new OrderListing($this->kirby);

        $this->assertSame(1, $orderListing->query(new OrderListQuery())->pagination()->total());
        $this->assertSame([], $orderListing->query(new OrderListQuery(
            attentionFilters: [OrderAttentionFilter::FailedHooks],
        ))->summaries());

        $response = OrdersPresenter::present($this->kirby);
        $this->assertSame('Order data could not be loaded.', $response['loadError'] ?? null);
        $this->assertArrayNotHasKey('resetSearchUrl', $response);
        $this->assertSame([], $response['rows']);
    }

    public function testNativePaginationUsesTwentyFiveNewestOrdersPerPage(): void
    {
        // Both Orders share a second at the page boundary. UUIDs sort lexically, not numerically.
        $createdAt = new DateTimeImmutable('2026-10-01T10:00:00Z');
        $oldest = $this->createOrder($createdAt, orderUuid: 'boundary-2');
        $this->createOrder($createdAt, orderUuid: 'boundary-10');

        for ($day = 3; $day <= 26; $day++) {
            $this->createOrder(new DateTimeImmutable(sprintf('2026-10-%02dT10:00:00Z', $day)));
        }

        $orderListing = new OrderListing($this->kirby);
        $first = $orderListing->query(new OrderListQuery());
        $second = $orderListing->query(new OrderListQuery(
            page: 2,
            search: 'ORDER-',
            checkoutStatuses: [CheckoutStatus::Creating],
        ));

        $this->assertCount(OrderListing::LIMIT, $first->summaries());
        $this->assertCount(1, $second->summaries());
        $this->assertSame(26, $first->pagination()->total());
        $this->assertSame(2, $first->pagination()->pages());
        $this->assertSame(1, $first->pagination()->page());
        $this->assertSame(26, $second->pagination()->total());
        $this->assertSame(2, $second->pagination()->page());
        $this->assertSame([self::uuidString($oldest)], self::orderPageUuids($second));

        $oldest->version('latest')->update(['customer' => '[private-invalid-yaml']);
        $this->assertSame(26, $orderListing->query(new OrderListQuery())->pagination()->total());
        $this->expectException(OrderQueryException::class);
        $orderListing->query(new OrderListQuery(page: 2));
    }

    public function testListingReturnsToTheFirstPageWhenASharedPageIsStale(): void
    {
        $orderPage = $this->complete(
            $this->createOrder(new DateTimeImmutable('2026-10-02T10:00:00Z')),
            PaymentStatus::Paid,
        );
        $orderListResult = (new OrderListing($this->kirby))->query(new OrderListQuery(page: 2));

        $this->assertSame(1, $orderListResult->pagination()->page());
        $this->assertSame([self::uuidString($orderPage)], self::orderPageUuids($orderListResult));
    }

    public function testQueryRejectsUnsupportedOrUnboundedInputs(): void
    {
        foreach ([
            static fn(): OrderListQuery => new OrderListQuery(page: 0),
            static fn(): OrderListQuery => new OrderListQuery(search: str_repeat('a', 2049)),
        ] as $createQuery) {
            try {
                $createQuery();
                $this->fail('Expected an invalid Order list query.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testListingRequiresOrdersReadPermission(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            roles: [[
                'name' => 'operator',
                'permissions' => ['programmatordev.stripe-checkout' => [
                    'orders.read' => false,
                ]],
            ]],
            users: [[
                'id' => 'operator',
                'email' => 'operator@example.test',
                'role' => 'operator',
            ]],
            impersonate: 'operator',
        );
        $this->kirby = $this->environment->app();

        $this->expectException(PermissionException::class);
        (new OrderListing($this->kirby))->query(new OrderListQuery());
    }

    /** @return list<string> */
    private static function orderPageUuids(OrderListResult $orderListResult): array
    {
        return array_map(static fn($orderSummary): string => self::uuidString($orderSummary->orderPage()), $orderListResult->summaries());
    }

    /**
     * @param array<string, string> $query
     * @param array<string, mixed> $options
     */
    private function startListing(array $query = [], array $options = []): void
    {
        $this->environment->close();
        $query = [
            '_json' => '1',
            ...$query,
        ];
        $this->environment = KirbyTestEnvironment::start(
            options: $options,
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.test',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
            request: [
                'method' => 'GET',
                'query' => $query,
                'url' => 'https://kirby-stripe-checkout.test/panel/stripe-checkout?' . http_build_query($query),
            ],
        );
        $this->kirby = $this->environment->app();
    }

    /**
     * @param array<array-key, array<array-key, mixed>> $columns
     * @return list<array-key>
     */
    private static function mobileColumnNames(array $columns): array
    {
        return array_keys(array_filter(
            $columns,
            static fn(array $column): bool => ($column['mobile'] ?? false) === true,
        ));
    }

    /** @return OverviewFieldProps */
    private function overviewTab(): array
    {
        return $this->listingFields()['overview'] ?? self::fail('Expected the Overview field.');
    }

    /** @return OrdersFieldProps */
    private function ordersTab(): array
    {
        return $this->listingFields()['orders'] ?? self::fail('Expected the Orders field.');
    }

    /** @return array{orders?: OrdersFieldProps, overview?: OverviewFieldProps} */
    private function listingFields(): array
    {
        $response = $this->kirby->panel()->router()?->call('stripe-checkout');
        $this->assertNotNull($response);
        /** @var array{view: array{props: array{tab: array{columns: array<array{fields: array<string, mixed>}>}}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        /** @var array{orders?: OrdersFieldProps, overview?: OverviewFieldProps} $fields */
        $fields = array_merge(...array_column($body['view']['props']['tab']['columns'], 'fields'));

        return $fields;
    }

    private function createOrder(DateTimeImmutable $createdAt, string $currency = 'EUR', ?string $orderUuid = null): OrderPage
    {
        $this->sequence++;
        $orderUuid ??= sprintf('listing-order-%02d', $this->sequence);
        $orderCreationContext = new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: 'ORDER-' . $this->sequence,
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: 'en',
            uiMode: UiMode::Hosted,
            currency: $currency,
            lineItems: [InitiatingLineItemSnapshot::fromArray([
                ...OrderFixture::lineItemData(),
                'currency' => $currency,
            ])],
        );

        return (new OrderPageStore($this->kirby))->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create($orderCreationContext, $createdAt),
            createdAt: $createdAt,
        );
    }

    private function withCheckoutStatus(OrderPage $orderPage, CheckoutStatus $checkoutStatus): OrderPage
    {
        return (new OrderPageStore($this->kirby))->update(
            self::uuidString($orderPage),
            static function (array $data) use ($checkoutStatus, $orderPage): array {
                $timestamp = match ($checkoutStatus) {
                    CheckoutStatus::CreationUncertain => 'creationUncertainAt',
                    CheckoutStatus::CreationFailed => 'creationFailedAt',
                    CheckoutStatus::Open => 'checkoutOpenedAt',
                    CheckoutStatus::Expired => 'checkoutExpiredAt',
                    default => throw new \LogicException('Expected an incomplete Checkout state.'),
                };
                $data['checkoutStatus'] = $checkoutStatus->value;
                $data[$timestamp] = $data['createdAt'];

                if (in_array($checkoutStatus, [CheckoutStatus::Open, CheckoutStatus::Expired], true)) {
                    $data['stripeCheckoutSessionId'] = 'cs_' . $orderPage->slug();
                    $data['stripeShippingRateIds'] = [];
                }

                return $data;
            },
        );
    }

    /** @param array<string, mixed> $facts */
    private function complete(OrderPage $orderPage, PaymentStatus $paymentStatus, array $facts = []): OrderPage
    {
        $stripeCheckoutSessionId = $facts['stripeCheckoutSessionId'] ?? 'cs_' . $orderPage->slug();

        return (new OrderPageStore($this->kirby))->update(self::uuidString($orderPage), static function (array $data) use ($paymentStatus, $facts, $stripeCheckoutSessionId): array {
            $completed = [
                ...$data,
                'checkoutStatus' => CheckoutStatus::Complete->value,
                'paymentStatus' => $paymentStatus->value,
                'stripeCheckoutSessionId' => $stripeCheckoutSessionId,
                'stripeShippingRateIds' => [],
                'checkoutCompletedAt' => $data['createdAt'],
                'discountTotal' => '0',
                'customFields' => [],
                'discounts' => [],
                'shippingTotal' => '0',
                'taxTotal' => '0',
                'total' => $paymentStatus === PaymentStatus::NoPaymentRequired ? '0' : '32.00',
                ...$facts,
            ];

            if (in_array($paymentStatus, [PaymentStatus::Paid, PaymentStatus::NoPaymentRequired], true)) {
                $completed['paidAt'] ??= $data['createdAt'];
            }

            if ($paymentStatus === PaymentStatus::Failed) {
                $completed['paymentFailedAt'] = $data['createdAt'];
            }

            return $completed;
        });
    }

    /** @param list<array{status: string, evidenceDueBy: string|int|null}> $disputes */
    private function completeFinancial(
        OrderPage $orderPage,
        string $refundAmount,
        array $disputes = [],
        ?DateTimeImmutable $refundCreatedAt = null,
    ): OrderPage {
        $orderPageStore = new OrderPageStore($this->kirby);
        $createdAt = OrderData::date($orderPageStore->data($orderPage)['createdAt']);
        $refundCreatedAt ??= $createdAt;
        $paymentIntentId = 'pi_' . $orderPage->slug();
        $chargeId = 'ch_' . $orderPage->slug();
        $payment = Payment::fromSnapshot(new PaymentSnapshot(
            amount: Money::of('32.00', 'EUR'),
            amountReceived: Money::of('32.00', 'EUR'),
            stripePaymentIntentId: $paymentIntentId,
            stripeChargeId: $chargeId,
            stripePaymentMethodId: 'pm_' . $orderPage->slug(),
            paymentIntentStatus: 'succeeded',
            chargeStatus: 'succeeded',
            methodType: 'card',
            createdAt: $createdAt->getTimestamp(),
            chargeCreatedAt: $createdAt->getTimestamp(),
            chargePaid: true,
            chargeCaptured: true,
            amountCaptured: Money::of('32.00', 'EUR'),
        ), PaymentStatus::Paid, 'EUR');
        $refund = RefundSnapshot::fromStripe([
            'id' => 're_' . $orderPage->slug(),
            'object' => 'refund',
            'amount' => (int) Money::of($refundAmount, 'EUR')->getMinorAmount()->toInt(),
            'currency' => 'EUR',
            'payment_intent' => $paymentIntentId,
            'charge' => $chargeId,
            'created' => $refundCreatedAt->getTimestamp(),
            'status' => 'succeeded',
        ], $paymentIntentId)->observed(null, $refundCreatedAt);
        $facts = [
            'stripePaymentIntentId' => $paymentIntentId,
            'stripeChargeId' => $chargeId,
            'payment' => $payment->toArray(),
            'refundStatus' => $refundAmount === '32.00' ? RefundStatus::Full->value : RefundStatus::Partial->value,
            'refundedTotal' => $refundAmount,
            'refundUpdatedAt' => OrderData::timestamp($refundCreatedAt),
            'refunds' => [$refund->toArray()],
        ];

        $disputeSnapshots = [];

        foreach ($disputes as $index => $dispute) {
            $evidenceDueBy = $dispute['evidenceDueBy'];
            $disputeSnapshots[] = DisputeSnapshot::fromStripe([
                'id' => 'du_' . $orderPage->slug() . '-' . ($index + 1),
                'object' => 'dispute',
                'amount' => 1600,
                'currency' => 'EUR',
                'payment_intent' => $paymentIntentId,
                'charge' => $chargeId,
                'created' => $createdAt->getTimestamp(),
                'status' => $dispute['status'],
                'reason' => 'fraudulent',
                'evidence_details' => [
                    'due_by' => is_string($evidenceDueBy) ? (new DateTimeImmutable($evidenceDueBy))->getTimestamp() : $evidenceDueBy,
                    'has_evidence' => false,
                    'past_due' => false,
                    'submission_count' => 0,
                ],
                'balance_transactions' => [],
            ], $paymentIntentId)->observed(null, $createdAt);
        }

        if ($disputeSnapshots !== []) {
            $disputeCollection = DisputeCollection::fromSnapshots($disputeSnapshots, $paymentIntentId, Money::of('32.00', 'EUR'));
            $facts = [
                ...$facts,
                'disputeStatus' => $disputeCollection->disputeStatus()->value,
                'disputeRequiresResponse' => $disputeCollection->disputeRequiresResponse(),
                'disputeUpdatedAt' => OrderData::timestamp($createdAt),
                'disputes' => $disputeCollection->toArray(),
            ];
        }

        return $this->complete($orderPage, PaymentStatus::Paid, $facts);
    }

    private function addFailedEvent(OrderPage $orderPage): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->update(self::uuidString($orderPage), static function (array $data): array {
            $data['events'] = [[
                'id' => 'evt_listing',
                'type' => 'checkout.session.completed',
                'createdAt' => OrderData::date($data['createdAt'])->getTimestamp(),
                'resourceId' => $data['stripeCheckoutSessionId'],
                'status' => 'failed',
                'attempts' => 1,
                'lastAttemptAt' => $data['createdAt'],
                'errorCode' => CheckoutErrorCode::SESSION_UNAVAILABLE,
            ]];

            return $data;
        });
    }
}
