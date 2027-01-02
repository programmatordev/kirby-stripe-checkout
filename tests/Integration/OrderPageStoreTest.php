<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Kirby\Api\Controller\Changes;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\User;
use Kirby\Content\LockedContentException;
use Kirby\Exception\LogicException;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Form\Field\StatsField;
use Kirby\Form\Fields;
use Kirby\Form\Form;
use Kirby\Toolkit\I18n;
use Kirby\Uuid\Uri;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Diagnostics\LocalDiagnostics;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPagePanel;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrdersPage;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\PaymentSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Panel\OrderViewController;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;
use RuntimeException;
use Stripe\Charge;
use Stripe\Dispute;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\ShippingRate;

final class OrderPageStoreTest extends KirbyTestCase
{
    #[DataProvider('storageFailureRetryability')]
    public function testStorageFailuresClassifyWhetherAnotherExplicitAttemptCanHelp(string $errorCode, bool $retryable): void
    {
        $this->assertSame($retryable, (new OrderStorageException($errorCode))->isRetryable());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function storageFailureRetryability(): iterable
    {
        yield 'busy lock' => [PersistenceErrorCode::BUSY, true];
        yield 'write failure' => [PersistenceErrorCode::WRITE_FAILED, true];
        yield 'verification failure' => [PersistenceErrorCode::VERIFY_FAILED, true];
        yield 'invalid content' => [PersistenceErrorCode::CONTENT_INVALID, false];
    }

    public function testBootCreatesOnlyTheOwnedContainerAndSetupIsIdempotent(): void
    {
        $store = new OrderPageStore($this->kirby);
        $container = $store->container();
        $this->assertInstanceOf(OrdersPage::class, $container);
        $this->assertTrue($container->isDraft());
        $this->assertSame($container->id(), $store->initialize()->id());
        $this->assertCount(0, $store->orders());
        $this->assertNull($store->order(self::uuidString($container)));
    }

    public function testCreatesAndQueriesNativeDraftPages(): void
    {
        $page = $this->createOrder();
        $uuid = $page->uuid();
        $this->assertNotNull($uuid);
        $api = new StripeCheckout($this->kirby);
        $this->assertTrue($page->isDraft());
        $this->assertSame($uuid->id(), $page->slug());
        $this->assertSame('ORD-' . strtoupper($page->slug()), $this->value($page, 'orderNumber'));
        $this->assertSame('creating', $this->value($page, 'checkoutStatus'));
        $this->assertSame('32.00', $this->value($page, 'subtotal'));
        $this->assertCount(1, $api->orders()->filterBy('paymentStatus', 'unpaid'));
        $this->assertSame($page->id(), $api->order($uuid->toString())?->id());
        $this->assertNull($api->order($page->id()));
        $this->assertNull($api->order($page->slug()));
        $this->assertNull($api->order('page://missing'));
    }

    public function testOrderQueriesRequireTheExactPageUuid(): void
    {
        $user = new User([
            'id' => 'buyer',
            'email' => 'buyer@example.test',
        ]);
        $page = $this->createOrder(self::uuidString($user), orderUuid: 'order123');
        $api = new StripeCheckout($this->kirby);

        $this->assertSame($page->id(), $api->orderFor($user, 'page://order123')?->id());
        $this->assertNull($api->order('page://ORDER123'));
        $this->assertNull($api->orderFor($user, 'page://order123.json'));
    }

    public function testUpdateRejectsAnAliasBeforeRunningTheReducer(): void
    {
        $page = $this->createOrder();
        $orderPageStore = new OrderPageStore($this->kirby);

        try {
            $orderPageStore->update(self::uuidString($page) . '.json', static fn() => self::fail('An alias reached the reducer.'));
            $this->fail('Expected the Order alias to be rejected.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::ORDER_UNAVAILABLE, $error->errorCode());
        }
    }

    public function testDeletionRequiresTheExactPageUuid(): void
    {
        $this->createOrder(orderUuid: 'order123');
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->update('page://order123', static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_failed',
            'creationFailedAt' => $data['createdAt'],
        ]);
        $checkedAt = new DateTimeImmutable('+2 days');

        try {
            $orderPageStore->deleteManually('page://ORDER123', $checkedAt);
            $this->fail('Expected the Order alias to be rejected.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::ORDER_UNAVAILABLE, $error->errorCode());
        }

        $this->assertTrue($orderPageStore->deleteManually('page://order123', $checkedAt));
    }

    public function testNativeOrderApiProtectsLifecyclePayloadsAndRestrictedCustomerAccounts(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['api.allowImpersonation' => true],
            roles: [[
                'name' => 'reader',
                'permissions' => [
                    'access' => ['site' => false],
                    'programmatordev.stripe-checkout' => ['orders.read' => true],
                    'users' => ['list' => false],
                ],
            ]],
            users: [[
                'id' => 'reader',
                'email' => 'reader@example.test',
                'role' => 'reader',
            ], [
                'id' => 'member',
                'email' => 'member@example.test',
                'role' => 'admin',
            ]],
            request: ['query' => ['items' => 'user://member']],
        );
        $this->kirby = $this->environment->app();
        $page = $this->createOrder(userUuid: 'user://member');
        $this->assertNotEmpty($page->version('latest')->read('default')['lifecycledeliveries'] ?? null);

        // A separate request loads the newly created draft from disk.
        $kirby = $this->kirby->clone();
        $kirby->impersonate('reader');
        /** @var array{data: array{id: string, content: array<string, mixed>}} $response */
        $response = $kirby->api()->call('pages/' . str_replace('/', '+', $page->id()), 'GET');

        $this->assertSame($page->id(), $response['data']['id']);
        $this->assertArrayNotHasKey('lifecycledeliveries', $response['data']['content']);

        /** @var list<array{uuid: string, link: string|false, text: string}> $accounts */
        $accounts = $kirby->api()->call($page->panel()->path() . '/fields/orderviewcustomeraccount/items', 'GET');
        $this->assertSame('user://member', $accounts[0]['uuid']);
        $this->assertFalse($accounts[0]['link']);
        $this->assertNotSame('member@example.test', $accounts[0]['text']);
    }

    public function testPanelProjectionExposesNestedOrderFactsWithoutChangingContent(): void
    {
        $page = $this->createOrder(createdAt: new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $pageUuid = self::uuidString($page);
        $storedDeliveries = OrderData::list(
            (new OrderPageStore($this->kirby))->data($page)['lifecycleDeliveries'] ?? null,
        );
        $storedDelivery = OrderData::map($storedDeliveries[0] ?? null);
        $applicationTimezone = new DateTimeZone(date_default_timezone_get());
        $expectedDeliveryCreatedAt = OrderData::date($storedDelivery['createdAt'] ?? null)
            ->setTimezone($applicationTimezone)
            ->format('d M Y H:i:s');
        $expectedDeliveryExpiresAt = OrderData::date($storedDelivery['expiresAt'] ?? null)
            ->setTimezone($applicationTimezone)
            ->format('d M Y H:i:s');

        Changes::save($page, ['note' => 'Pending note']);
        $versions = (new OrderViewController($page))->versions();

        $requestHandle = strtolower(OrderPagePanel::handle('checkoutSessionRequest'));
        $tokenHandle = strtolower(OrderPagePanel::handle('checkoutAttemptTokenHash'));
        $retryUntilHandle = strtolower(OrderPagePanel::handle('checkoutAttemptRetryUntil'));
        $sourceHandle = strtolower(OrderPagePanel::handle('checkoutAttemptSource'));
        $uiModeHandle = strtolower(OrderPagePanel::handle('checkoutAttemptUiMode'));
        $orderItemsHandle = strtolower(OrderPagePanel::handle('orderItems'));
        $lifecycleDeliveriesHandle = strtolower(OrderPagePanel::handle('lifecycleDeliveries'));
        $expectedNotes = [
            'latest' => null,
            'changes' => 'Pending note',
        ];

        foreach ($expectedNotes as $version => $expectedNote) {
            $values = $versions[$version];
            $this->assertSame($expectedNote, $values['note'] ?? null);
            $this->assertArrayNotHasKey('lifecycledeliveries', $values);
            $this->assertSame($page->title()->value(), $values['title'] ?? null);
            $this->assertNotEmpty($values[$tokenHandle] ?? null);
            $this->assertSame('02 Jan 2026 11:00:00', $values[$retryUntilHandle] ?? null);
            $this->assertSame('Direct checkout', $values[$sourceHandle] ?? null);
            $this->assertSame('Stripe-hosted page', $values[$uiModeHandle] ?? null);
            $request = $values[$requestHandle] ?? null;
            $this->assertIsArray($request);
            $this->assertContains(['path' => 'client_reference_id', 'value' => $pageUuid], $request);
            $this->assertContains(['path' => 'mode', 'value' => 'payment'], $request);
            $orderItems = $values[$orderItemsHandle] ?? null;
            $this->assertIsArray($orderItems);
            $this->assertCount(1, $orderItems);
            $orderItem = $orderItems[0] ?? null;
            $this->assertIsArray($orderItem);
            $this->assertSame('Product', $orderItem['name'] ?? null);
            $this->assertSame(2.0, $orderItem['quantity'] ?? null);
            $this->assertSame('€32.00', $orderItem['subtotal'] ?? null);
            $this->assertSame('€32.00', $orderItem['total'] ?? null);
            $this->assertArrayNotHasKey('confirmed', $orderItem);
            $this->assertArrayNotHasKey('stripepriceid', $orderItem);
            $initiatingLineItems = $values['initiatinglineitems'] ?? null;
            $this->assertIsArray($initiatingLineItems);
            $initiatingLineItem = $initiatingLineItems[0] ?? null;
            $this->assertIsArray($initiatingLineItem);
            $this->assertSame('€16.00', $initiatingLineItem['price'] ?? null);
            $this->assertSame(1600.0, $initiatingLineItem['providerprice'] ?? null);
            $this->assertSame('€32.00', $initiatingLineItem['subtotal'] ?? null);
            $this->assertSame(3200.0, $initiatingLineItem['providersubtotal'] ?? null);
            $deliveries = $values[$lifecycleDeliveriesHandle] ?? null;
            $this->assertIsArray($deliveries);
            $this->assertCount(1, $deliveries);
            $delivery = $deliveries[0] ?? null;
            $this->assertIsArray($delivery);
            $this->assertSame('order.created', $delivery['type'] ?? null);
            $this->assertNotEmpty($delivery['deliveryid'] ?? null);
            $this->assertSame($pageUuid, $delivery['pageuuid'] ?? null);
            $this->assertSame('01 Jan 2026 12:00:00', $delivery['occurredat'] ?? null);
            $this->assertSame($expectedDeliveryCreatedAt, $delivery['createdat'] ?? null);
            $this->assertSame($expectedDeliveryExpiresAt, $delivery['expiresat'] ?? null);
            $this->assertTrue($delivery['payloadretained'] ?? false);
            $this->assertSame('', $delivery['nextactiontype'] ?? null);
            $this->assertArrayNotHasKey('event', $delivery);
            $this->assertArrayNotHasKey('payload', $delivery);
            $this->assertArrayNotHasKey('ordersnapshot', $delivery);
            $this->assertArrayNotHasKey('nextaction', $delivery);
        }

        $content = $page->content('default')->toArray();
        $this->assertArrayNotHasKey($requestHandle, $content);
        $this->assertArrayNotHasKey($tokenHandle, $content);
        $this->assertArrayNotHasKey($lifecycleDeliveriesHandle, $content);
    }

    public function testPanelPresentsSelectedOptionsAsOperatorTags(): void
    {
        $createdAt = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $page = $this->createOrder(
            createdAt: $createdAt,
            selectedOptions: [new SelectedOption(
                optionId: 'size',
                optionName: 'Size',
                valueId: 'large',
                valueName: 'Large',
            )],
        );
        $values = (new OrderViewController($page))->versions()['latest'];
        $orderItems = $values[strtolower(OrderPagePanel::handle('orderItems'))] ?? null;
        $this->assertIsArray($orderItems);
        $orderItem = $orderItems[0] ?? null;
        $this->assertIsArray($orderItem);
        $this->assertSame(['Size: Large'], $orderItem['optionsummary'] ?? null);
        $this->assertArrayNotHasKey('options', $orderItem);
        $initiatingLineItems = $values['initiatinglineitems'] ?? null;
        $this->assertIsArray($initiatingLineItems);
        $initiatingLineItem = $initiatingLineItems[0] ?? null;
        $this->assertIsArray($initiatingLineItem);
        $this->assertArrayNotHasKey('options', $initiatingLineItem);
        $selectedOptions = $initiatingLineItem['selectedoptions'] ?? null;
        $this->assertIsArray($selectedOptions);
        $selectedOption = $selectedOptions[0] ?? null;
        $this->assertIsArray($selectedOption);
        $this->assertSame('Size', $selectedOption['optionname'] ?? null);
        $this->assertSame('Large', $selectedOption['valuename'] ?? null);
    }

    public function testPanelFormatsKeyDatesInTheApplicationTimezone(): void
    {
        $page = $this->createOrder(createdAt: new DateTimeImmutable('2026-07-01T12:00:00Z'));
        $previousTimezone = date_default_timezone_get();

        try {
            date_default_timezone_set('Europe/Lisbon');
            $values = (new OrderViewController($page))->versions()['latest'];
        } finally {
            date_default_timezone_set($previousTimezone);
        }

        $this->assertSame(
            '01 Jul 2026 13:00:00',
            $values[strtolower(OrderPagePanel::handle('formattedCreatedAt'))] ?? null,
        );
        $this->assertSame(
            '01 Jul 2026 13:00:00',
            $values[strtolower(OrderPagePanel::handle('formattedUpdatedAt'))] ?? null,
        );
    }

    public function testPanelDatesFollowTheAuthenticatedUsersLocale(): void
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
        $page = $this->createOrder(createdAt: new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $values = (new OrderViewController($page))->versions()['latest'];

        $this->assertSame(
            '01 jan. 2026 12:00:00',
            $values[strtolower(OrderPagePanel::handle('formattedCreatedAt'))] ?? null,
        );
    }

    public function testPanelDoesNotPresentOpenSessionLinesAsACompletedPurchase(): void
    {
        $page = $this->createOrder(createdAt: new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $page = (new OrderPageStore($this->kirby))->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_open',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
            'lineItems' => [[
                'stripeLineItemId' => 'li_open',
                'initiatingIndex' => 0,
                'stripePriceId' => 'price_open',
                'stripeProductId' => 'prod_open',
                'quantity' => 2,
                'description' => 'Provider line',
                'currency' => 'EUR',
                'price' => '16.00',
                'subtotal' => '32.00',
                'discount' => '0',
                'tax' => '0',
                'total' => '32.00',
                'discounts' => [],
            ]],
        ]);
        $values = (new OrderViewController($page))->versions()['latest'];
        $orderItems = $values[strtolower(OrderPagePanel::handle('orderItems'))] ?? null;
        $this->assertIsArray($orderItems);
        $orderItem = $orderItems[0] ?? null;
        $this->assertIsArray($orderItem);
        $this->assertSame('', $orderItem['discount'] ?? null);
        $this->assertSame('', $orderItem['tax'] ?? null);
        $this->assertArrayNotHasKey('confirmed', $orderItem);
    }

    public function testPanelUsesFinalSessionAndTechnicalProviderFactsAfterCheckoutCompletes(): void
    {
        $createdAt = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $completedAt = $createdAt->modify('+5 minutes');
        $eventAttemptedAt = $completedAt->modify('+1 minute');
        $store = new OrderPageStore($this->kirby);
        $page = $this->createOrder(
            createdAt: $createdAt,
            requiresShipping: true,
        );
        $page = $store->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'complete',
            'paymentStatus' => 'paid',
            'stripeCheckoutSessionId' => 'cs_complete',
            'stripeShippingRateIds' => ['shr_complete'],
            'stripeShippingRateId' => 'shr_complete',
            'checkoutCompletedAt' => OrderData::timestamp($completedAt),
            'paidAt' => OrderData::timestamp($completedAt),
            'updatedAt' => OrderData::timestamp($eventAttemptedAt),
            'discountTotal' => '0',
            'shippingTotal' => '7.50',
            'taxTotal' => '4.00',
            'total' => '43.50',
            'customFields' => [],
            'discounts' => [],
            'customer' => [
                'email' => 'buyer@example.test',
                'individualName' => null,
                'businessName' => null,
                'phone' => null,
                'taxIds' => [[
                    'type' => 'eu_vat',
                    'value' => null,
                ]],
            ],
            'billingAddress' => [
                'name' => null,
                'line1' => null,
                'line2' => null,
                'postalCode' => null,
                'city' => null,
                'state' => null,
                'country' => null,
            ],
            'lineItems' => [[
                'stripeLineItemId' => 'li_complete',
                'initiatingIndex' => 0,
                'stripePriceId' => 'price_complete',
                'stripeProductId' => 'prod_complete',
                'quantity' => 2,
                'description' => 'Provider line',
                'currency' => 'EUR',
                'price' => '16.00',
                'subtotal' => '32.00',
                'discount' => '0',
                'tax' => '4.00',
                'total' => '36.00',
                'discounts' => [],
            ]],
            'shipping' => [
                'optionKey' => 'standard',
                'quoteFingerprint' => hash('sha256', 'shipping-complete'),
                'label' => 'Standard delivery',
                'currency' => 'EUR',
                'subtotal' => '7.50',
                'providerSubtotal' => 750,
                'tax' => '0.00',
                'providerTax' => 0,
                'total' => '7.50',
                'providerTotal' => 750,
                'deliveryEstimate' => [
                    'minimum' => 2,
                    'maximum' => 4,
                    'unit' => 'business_day',
                ],
                'taxBehavior' => ShippingRate::TAX_BEHAVIOR_EXCLUSIVE,
                'taxCode' => null,
            ],
            'tax' => [
                'automaticTaxEnabled' => true,
                'calculationStatus' => 'complete',
                'provider' => 'stripe',
                'currency' => 'EUR',
                'amount' => '4.00',
                'providerAmount' => 400,
                'breakdown' => [[
                    'target' => 'order',
                    'targetId' => null,
                    'amount' => '4.00',
                    'providerAmount' => 400,
                    'currency' => 'EUR',
                    'taxableAmount' => '32.00',
                    'providerTaxableAmount' => 3200,
                    'rateId' => 'txr_complete',
                    'inclusive' => false,
                    'percentage' => '12.5',
                    'effectivePercentage' => '12.5',
                    'jurisdiction' => 'Portugal',
                    'jurisdictionLevel' => 'country',
                    'country' => 'PT',
                    'state' => null,
                    'taxType' => 'vat',
                    'rateType' => 'percentage',
                    'displayName' => 'VAT',
                    'taxabilityReason' => 'standard_rated',
                ]],
            ],
            'lastEventAt' => OrderData::timestamp($eventAttemptedAt),
            'events' => [[
                'id' => 'evt_complete',
                'type' => Event::CHECKOUT_SESSION_COMPLETED,
                'createdAt' => $completedAt->getTimestamp(),
                'resourceId' => 'cs_complete',
                'status' => 'processed',
                'attempts' => 1,
                'lastAttemptAt' => OrderData::timestamp($eventAttemptedAt),
                'errorCode' => null,
            ]],
        ]);
        $values = (new OrderViewController($page))->versions()['latest'];
        $orderItems = $values[strtolower(OrderPagePanel::handle('orderItems'))] ?? null;
        $this->assertIsArray($orderItems);
        $orderItem = $orderItems[0] ?? null;
        $this->assertIsArray($orderItem);
        $this->assertSame('€0.00', $orderItem['discount'] ?? null);
        $this->assertSame('€4.00', $orderItem['tax'] ?? null);
        $this->assertArrayNotHasKey('confirmed', $orderItem);
        $technicalLineItems = $values['lineitems'] ?? null;
        $this->assertIsArray($technicalLineItems);
        $technicalLineItem = $technicalLineItems[0] ?? null;
        $this->assertIsArray($technicalLineItem);
        $this->assertSame('Provider line', $technicalLineItem['description'] ?? null);
        $this->assertSame('€16.00', $technicalLineItem['price'] ?? null);
        $this->assertSame('€36.00', $technicalLineItem['total'] ?? null);
        $shippingValues = $values['shipping'] ?? null;
        $this->assertIsArray($shippingValues);
        $technicalShipping = $shippingValues;
        $this->assertSame('€7.50', $technicalShipping['subtotal'] ?? null);
        $this->assertSame('€0.00', $technicalShipping['tax'] ?? null);
        $this->assertSame('€7.50', $technicalShipping['total'] ?? null);
        $this->assertSame(2.0, $technicalShipping['deliveryestimateminimum'] ?? null);
        $this->assertSame(4.0, $technicalShipping['deliveryestimatemaximum'] ?? null);
        $this->assertSame('business_day', $technicalShipping['deliveryestimateunit'] ?? null);
        $technicalTax = $values['tax'] ?? null;
        $this->assertIsArray($technicalTax);
        $this->assertSame('€4.00', $technicalTax['amount'] ?? null);
        $this->assertArrayNotHasKey('breakdown', $technicalTax);
        $technicalTaxBreakdown = $values[strtolower(OrderPagePanel::handle('taxBreakdown'))] ?? null;
        $this->assertIsArray($technicalTaxBreakdown);
        $technicalTaxEntry = $technicalTaxBreakdown[0] ?? null;
        $this->assertIsArray($technicalTaxEntry);
        $this->assertSame('€4.00', $technicalTaxEntry['amount'] ?? null);
        $this->assertSame('€32.00', $technicalTaxEntry['taxableamount'] ?? null);
        $this->assertSame(OrderData::timestamp($eventAttemptedAt), $this->value($page, 'lastEventAt'));
        $technicalEvents = $values['events'] ?? null;
        $this->assertIsArray($technicalEvents);
        $technicalEvent = $technicalEvents[0] ?? null;
        $this->assertIsArray($technicalEvent);
        $this->assertSame(Event::CHECKOUT_SESSION_COMPLETED, $technicalEvent['type'] ?? null);
        $this->assertSame('01 Jan 2026 12:05:00', $technicalEvent['createdat'] ?? null);
        $this->assertSame('01 Jan 2026 12:06:00', $technicalEvent['lastattemptat'] ?? null);
        $this->assertFalse($values[strtolower(OrderPagePanel::handle('hasBillingAddress'))] ?? true);
        $this->assertFalse($values[strtolower(OrderPagePanel::handle('hasBillingTaxId'))] ?? true);
        $this->assertFalse($values[strtolower(OrderPagePanel::handle('hasBillingInformation'))] ?? true);
    }

    public function testPanelOpensTheOrderViewWithNativeVersionsAndNavigation(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            users: [[
                'id' => 'member',
                'email' => 'member@example.test',
                'role' => 'admin',
            ]],
            impersonate: 'member',
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writeDraftPage('ordinary', 'default', ['title' => 'Ordinary']);
                $workspace->writePageBlueprint('stripe-checkout-order', [
                    'extends' => 'programmatordev/stripe-checkout/pages/order',
                    'fields' => ['note' => ['type' => 'text']],
                    'tabs' => ['project' => ['fields' => ['note']]],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        $page = $this->createOrder(userUuid: 'user://member');
        $page = $page->update(['note' => 'Saved note']);
        Changes::save($page, ['note' => 'Pending note']);
        $path = 'stripe-checkout/orders/' . $page->slug();
        $kirby = $this->kirby->clone(['request' => [
            'query' => ['_json' => '1', 'tab' => 'payment'],
        ]]);
        $kirby->impersonate('member');
        $panel = $kirby->panel();
        $router = $panel->router();
        $this->assertNotNull($router);
        $this->assertSame(200, $router->call('pages/ordinary')?->code());
        $redirect = $router->call($page->panel()->path());
        $this->assertNotNull($redirect);
        $this->assertSame(302, $redirect->code());
        $this->assertSame($panel->url($path) . '?_json=1&tab=payment', $redirect->header('Location'));

        $response = $router->call($path);
        $this->assertNotNull($response);
        $this->assertSame(200, $response->code());
        /**
         * @var array{view: array{
         *     props: array{
         *         api: string,
         *         link: string,
         *         tab: array{name: string, link: string},
         *         tabs: list<array{name: string, link: string}>,
         *         versions: array<string, array<string, mixed>>
         *     },
         *     breadcrumbLabel: string,
         *     icon: string,
         *     breadcrumb: list<mixed>
         * }} $body
         */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $view = $body['view'];
        $props = $view['props'];
        $this->assertSame($page->panel()->url(true), $props['api']);
        $this->assertSame('/' . $path, $props['link']);
        $this->assertSame('payment', $props['tab']['name']);
        $this->assertSame('/' . $path . '?tab=payment', $props['tab']['link']);
        $tabLinks = array_column($props['tabs'], 'link', 'name');
        $this->assertSame('/' . $path . '?tab=project', $tabLinks['project']);

        $this->assertSame('Stripe Checkout', $view['breadcrumbLabel']);
        $this->assertSame('credit-card', $view['icon']);
        $this->assertSame([[
            'label' => 'Orders',
            'link' => '/stripe-checkout?tab=orders',
        ], [
            'label' => $page->title()->toString(),
            'link' => '/' . $path,
        ]], $view['breadcrumb']);

        $versions = $props['versions'];
        $this->assertSame('Saved note', $versions['latest']['note']);
        $this->assertSame('Pending note', $versions['changes']['note']);
        $this->assertSame('user://member', $this->value($page, 'userUuid'));

        foreach ($versions as $values) {
            $this->assertArrayNotHasKey('lifecycledeliveries', $values);
            $this->assertTrue($values['orderviewhascustomeraccount']);
            $this->assertSame(['user://member'], $values['orderviewcustomeraccount']);
            $this->assertNotEmpty($values['ordervieworderitems']);
            $this->assertNotEmpty($values['orderviewlifecycledeliveries']);
        }
    }

    #[DataProvider('orderViewPermissions')]
    public function testOrderViewRequiresStripeCheckoutAccessAndOrderReadPermission(
        bool $siteAccess,
        bool $areaAccess,
        bool $readOrders,
        int $orderViewStatus,
        int $nativePageStatus,
    ): void {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['api.allowImpersonation' => true],
            roles: [[
                'name' => 'editor',
                'permissions' => [
                    'access' => [
                        'site' => $siteAccess,
                        'stripe-checkout' => $areaAccess,
                    ],
                    'programmatordev.stripe-checkout' => [
                        'orders.read' => $readOrders,
                        'orders.update' => true,
                    ],
                ],
            ]],
            users: [[
                'id' => 'editor',
                'email' => 'editor@example.test',
                'role' => 'editor',
            ]],
            request: ['query' => ['_json' => '1']],
        );
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        $kirby = $this->kirby->clone();
        $kirby->impersonate('editor');
        $router = $kirby->panel()->router();
        $this->assertNotNull($router);
        $response = $router->call('stripe-checkout/orders/' . $page->slug());
        $this->assertNotNull($response);
        $this->assertSame($orderViewStatus, $response->code());

        $pagePath = $page->panel()->path();
        $this->assertSame($nativePageStatus, $router->call($pagePath)?->code());

        if ($orderViewStatus !== 200) {
            $order = (new OrderPageStore($kirby))->requirePage($page->id());
            $this->assertFalse($order->guards()->isAvailable('update'));
            $this->expectException(NotFoundException::class);
            $kirby->api()->call($pagePath, 'GET');

            return;
        }

        /** @var array{view: array{id: string, breadcrumb: list<array{label: string}>, props: array{versions: array<string, array<string, mixed>>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('stripe-checkout', $body['view']['id']);
        $this->assertSame(['Orders', $page->title()->toString()], array_column($body['view']['breadcrumb'], 'label'));

        foreach ($body['view']['props']['versions'] as $values) {
            $this->assertNotEmpty($values['ordervieworderitems']);
            $this->assertArrayNotHasKey('lifecycledeliveries', $values);
        }
    }

    /** @return iterable<string, array{bool, bool, bool, int, int}> */
    public static function orderViewPermissions(): iterable
    {
        yield 'Shop operator without Site access' => [false, true, true, 200, 403];
        yield 'Both Areas accessible' => [true, true, true, 200, 302];
        yield 'Site access alone cannot open Orders' => [true, false, true, 403, 404];
        yield 'Neither Area accessible' => [false, false, true, 403, 403];
        yield 'Order read permission denied' => [true, true, false, 404, 404];
    }

    private function restartWithLanguages(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(languages: [
            [
                'code' => 'en',
                'default' => true,
                'locale' => 'en_US',
                'name' => 'English',
            ],
            [
                'code' => 'pt',
                'locale' => 'pt_PT',
                'name' => 'Português',
            ],
        ]);
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('pt');
    }

    public function testOrderQueriesRejectATranslatedAliasForTheContainer(): void
    {
        $this->restartWithLanguages();
        $container = $this->createOrder()->parent() ?? self::fail('Missing Orders container');
        F::write($container->version('latest')->contentFile('pt'), \Kirby\Data\Txt::encode([
            'slug' => 'stripe-checkout-orders',
        ]));
        Dir::move($container->root(), dirname($container->root()) . '/copy');

        $this->expectException(OrderQueryException::class);
        (new StripeCheckout($this->kirby))->orders();
    }

    public function testUserQueriesDoNotDiscloseOtherUsersOrGuestOrders(): void
    {
        $this->restartWithLanguages();
        $first = new User([
            'id' => 'buyer-one',
            'email' => 'one@example.test',
        ]);
        $second = new User([
            'id' => 'buyer-two',
            'email' => 'two@example.test',
        ]);
        $firstUserUuid = self::uuidString($first);
        $secondUserUuid = self::uuidString($second);
        $owned = $this->createOrder($firstUserUuid);
        $ownedPageUuid = self::uuidString($owned);
        $other = $this->createOrder($secondUserUuid);
        $guest = $this->createOrder();
        $ambiguous = $this->createOrder();
        $ambiguous->version('latest')->update(['userUuid' => $firstUserUuid]);
        $missingGuestReference = $this->createOrder($firstUserUuid);
        $checkoutAttempt = $missingGuestReference->content('default')->get('checkoutAttempt')->yaml();
        unset($checkoutAttempt['guestReference']);
        $missingGuestReference->version('latest')->update(['checkoutAttempt' => $checkoutAttempt]);

        $translated = $this->createOrder($firstUserUuid);
        $translatedPageUuid = self::uuidString($translated);
        // Simulate imported content that bypassed the native protection of the owner field.
        F::write($translated->version('latest')->contentFile('pt'), \Kirby\Data\Txt::encode([
            'userUuid' => $secondUserUuid,
        ]));

        $api = new StripeCheckout($this->kirby);
        $this->assertSame([$owned->id()], $api->ordersFor($first)->keys());
        $this->assertSame([$other->id()], $api->ordersFor($second)->keys());

        $this->assertSame($owned->id(), $api->orderFor($first, $ownedPageUuid)?->id());
        $this->assertNull($api->orderFor($second, $ownedPageUuid));
        $this->assertNull($api->orderFor($first, self::uuidString($guest)));
        $this->assertNull($api->orderFor($first, self::uuidString($ambiguous)));
        $this->assertNull($api->orderFor($first, self::uuidString($missingGuestReference)));
        $this->assertNull($api->orderFor($first, $translatedPageUuid));
        $this->assertNull($api->orderFor($second, $translatedPageUuid));
    }

    public function testCanonicalWritesPreserveCustomFieldsAndRejectRegressions(): void
    {
        $page = $this->createOrder()->update(['internalNote' => 'Keep me']);
        $pageUuid = self::uuidString($page);
        $store = new OrderPageStore($this->kirby);
        $opened = $store->updateStoredOrder($pageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ]);
        $this->assertSame('Keep me', $this->value($opened->orderPage, 'internalNote'));
        $this->assertSame('open', $this->value($opened->orderPage, 'checkoutStatus'));
        $this->assertSame($store->orderData($pageUuid), $opened->data);
        $this->expectException(OrderDataException::class);
        $store->update($pageUuid, static function (array $data): array {
            $data['checkoutStatus'] = 'creating';
            unset($data['stripeCheckoutSessionId'], $data['stripeShippingRateIds'], $data['checkoutOpenedAt']);

            return $data;
        });
    }

    public function testPersistsAndRehydratesCollectionAndDiscountSnapshots(): void
    {
        $page = $this->createOrder();
        $pageUuid = self::uuidString($page);
        $panel = $page->panel();
        $this->assertInstanceOf(OrderPagePanel::class, $panel);
        $reports = $panel->statusReports();
        $this->assertSame('Checkout status', $reports[0]['value']);
        $this->assertSame('Creating', $reports[0]['label']);
        $this->assertSame('info', $reports[0]['theme']);
        $this->assertSame('Unpaid', $reports[1]['label']);
        $this->assertSame('info', $reports[1]['theme']);
        $this->assertSame('Not applicable', $reports[2]['label']);
        $this->assertSame('passive', $reports[2]['theme']);
        $this->assertSame('Not applicable', $reports[3]['label']);
        $this->assertSame('passive', $reports[3]['theme']);

        $store = new OrderPageStore($this->kirby);
        $updated = $store->update($pageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'complete',
            'paymentStatus' => 'paid',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'stripeCustomerId' => 'cus_test',
            'checkoutCompletedAt' => $data['createdAt'],
            'paidAt' => $data['createdAt'],
            'discountTotal' => '5.00',
            'shippingTotal' => '0',
            'taxTotal' => '0',
            'tax' => [
                'automaticTaxEnabled' => true,
                'calculationStatus' => 'complete',
                'provider' => 'stripe',
                'currency' => 'EUR',
                'amount' => '0.00',
                'providerAmount' => 0,
                'breakdown' => [],
            ],
            'total' => '27.00',
            'customer' => [
                'email' => 'buyer@example.test',
                'individualName' => 'Ana Silva',
                'businessName' => null,
                'phone' => null,
                'taxIds' => [
                    [
                        'type' => 'eu_vat',
                        'value' => 'PT123456789',
                    ],
                ],
            ],
            'billingAddress' => [
                'name' => 'Ana Silva',
                'line1' => 'Rua Um, 10',
                'line2' => null,
                'postalCode' => '1000-001',
                'city' => 'Lisboa',
                'state' => null,
                'country' => 'PT',
            ],
            'customFields' => [
                [
                    'key' => 'note',
                    'type' => 'text',
                    'label' => 'Order note',
                    'required' => false,
                    'configured' => true,
                    'answered' => false,
                    'value' => null,
                ],
                [
                    'key' => 'deliveryslot',
                    'type' => 'dropdown',
                    'label' => 'Delivery slot',
                    'required' => true,
                    'configured' => true,
                    'answered' => true,
                    'value' => 'morning',
                ],
            ],
            'consent' => [
                'termsOfService' => 'accepted',
                'promotions' => 'opt_in',
            ],
            'discounts' => [[
                'discountId' => 'di_test',
                'couponId' => 'coupon-test',
                'promotionCodeId' => null,
                'couponName' => 'Five euros',
                'promotionCode' => null,
                'amount' => '5.00',
                'currency' => 'EUR',
                'providerAmount' => 500,
                'percentOff' => '15',
                'appliesToProducts' => [],
                'firstTimeTransaction' => null,
                'minimumAmount' => null,
                'minimumAmountCurrency' => null,
                'providerMinimumAmount' => null,
            ]],
        ]);
        $data = $store->data($updated);
        $customer = OrderData::map($data['customer']);
        $billingAddress = OrderData::map($data['billingAddress']);
        $customFields = OrderData::list($data['customFields']);
        $customField = OrderData::map($customFields[0]);
        $consent = OrderData::map($data['consent']);
        $discounts = OrderData::list($data['discounts']);
        $discount = OrderData::map($discounts[0]);

        $this->assertSame('buyer@example.test', $customer['email'] ?? null);
        $this->assertSame('PT', $billingAddress['country'] ?? null);
        $this->assertFalse($customField['answered'] ?? true);
        $this->assertSame('accepted', $consent['termsOfService'] ?? null);
        $this->assertSame('5.00', $discount['amount'] ?? null);
        $this->assertSame('cus_test', $data['stripeCustomerId']);
        $tax = OrderData::map($data['tax']);
        $this->assertTrue($tax['automaticTaxEnabled']);
        $this->assertSame('complete', $tax['calculationStatus']);
        $this->assertSame('0.00', $tax['amount']);

        $values = (new OrderViewController($updated))->versions()['latest'];
        $customerSummary = OrderData::map(
            $values[strtolower(OrderPagePanel::handle('customerSummary'))] ?? null,
        );
        $this->assertSame('buyer@example.test', $customerSummary['email'] ?? null);
        $this->assertSame('Ana Silva', $customerSummary['individualname'] ?? null);
        $this->assertSame(
            'Accepted',
            $values[strtolower(OrderPagePanel::handle('termsOfServiceConsent'))] ?? null,
        );
        $this->assertSame(
            'Opted in',
            $values[strtolower(OrderPagePanel::handle('promotionalEmailConsent'))] ?? null,
        );

        $billingAddressSummary = OrderData::map(
            $values[strtolower(OrderPagePanel::handle('billingAddressSummary'))] ?? null,
        );
        $this->assertSame('Rua Um, 10', $billingAddressSummary['line1'] ?? null);
        $this->assertSame('1000-001', $billingAddressSummary['postalcode'] ?? null);
        $this->assertSame(
            'eu_vat',
            $values[strtolower(OrderPagePanel::handle('billingTaxIdType'))] ?? null,
        );
        $this->assertSame(
            'PT123456789',
            $values[strtolower(OrderPagePanel::handle('billingTaxId'))] ?? null,
        );
        $this->assertFalse(
            $values[strtolower(OrderPagePanel::handle('requiresShipping'))] ?? true,
        );
        $this->assertSame(
            '€32.00',
            $values[strtolower(OrderPagePanel::handle('formattedSubtotal'))] ?? null,
        );
        $this->assertSame(
            '€27.00',
            $values[strtolower(OrderPagePanel::handle('formattedTotal'))] ?? null,
        );
        $orderDiscounts = OrderData::list(
            $values[strtolower(OrderPagePanel::handle('orderDiscounts'))] ?? null,
        );
        $orderDiscount = OrderData::map($orderDiscounts[0] ?? null);
        $this->assertSame('€5.00', $orderDiscount['amount'] ?? null);
        $this->assertSame('15%', $orderDiscount['percentoff'] ?? null);
        $this->assertArrayNotHasKey('currency', $orderDiscount);
        $checkoutCustomFields = OrderData::list(
            $values[strtolower(OrderPagePanel::handle('checkoutCustomFields'))] ?? null,
        );
        $this->assertSame([
            [
                'label' => 'Order note',
                'value' => '–',
            ],
            [
                'label' => 'Delivery slot',
                'value' => 'morning',
            ],
        ], $checkoutCustomFields);
        $this->assertTrue(
            $values[strtolower(OrderPagePanel::handle('hasCheckoutCustomFields'))] ?? false,
        );
        $this->assertFalse(
            $values[strtolower(OrderPagePanel::handle('hasRefundedAmount'))] ?? true,
        );
        $this->assertIsString($values[strtolower(OrderPagePanel::handle('formattedCreatedAt'))] ?? null);

        $panel = $updated->panel();
        $this->assertInstanceOf(OrderPagePanel::class, $panel);
        $reports = $panel->statusReports();
        $this->assertSame('Complete', $reports[0]['label']);
        $this->assertSame('positive', $reports[0]['theme']);
        $this->assertSame('Paid', $reports[1]['label']);
        $this->assertSame('positive', $reports[1]['theme']);

        $this->expectException(OrderDataException::class);
        $store->update($pageUuid, static fn(array $data): array => [
            ...$data,
            'taxTotal' => '1.00',
        ]);
    }

    public function testPanelPresentsFailedPaymentDetailsAndFallback(): void
    {
        $createdAt = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $page = $this->createOrder(createdAt: $createdAt);
        $pageUuid = self::uuidString($page);
        $amount = Money::of('32.00', 'EUR');
        $payment = Payment::fromSnapshot(new PaymentSnapshot(
            amount: $amount,
            amountReceived: Money::zero('EUR'),
            stripePaymentIntentId: 'pi_failed',
            stripeChargeId: 'ch_failed',
            stripePaymentMethodId: 'pm_failed',
            paymentIntentStatus: PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
            chargeStatus: Charge::STATUS_FAILED,
            methodType: 'card',
            createdAt: $createdAt->getTimestamp(),
            chargeCreatedAt: $createdAt->getTimestamp(),
            chargePaid: false,
            chargeCaptured: false,
            amountCaptured: Money::zero('EUR'),
            failureCode: 'card_declined',
            failureMessage: 'The card was declined.',
        ), PaymentStatus::Failed, 'EUR');
        $store = new OrderPageStore($this->kirby);
        $page = $store->update($pageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'complete',
            'paymentStatus' => 'failed',
            'stripeCheckoutSessionId' => 'cs_failed',
            'stripeShippingRateIds' => [],
            'stripePaymentIntentId' => 'pi_failed',
            'stripeChargeId' => 'ch_failed',
            'checkoutCompletedAt' => $data['createdAt'],
            'paymentFailedAt' => $data['createdAt'],
            'discountTotal' => '0',
            'shippingTotal' => '0',
            'taxTotal' => '0',
            'total' => '32.00',
            'customFields' => [],
            'discounts' => [],
            'payment' => $payment->toArray(),
        ]);
        $panel = $page->panel();
        $this->assertInstanceOf(OrderPagePanel::class, $panel);
        $values = (new OrderViewController($page))->versions()['latest'];
        $this->assertSame(
            'The card was declined.',
            $values[strtolower(OrderPagePanel::handle('paymentFailureMessage'))] ?? null,
        );
        $this->assertSame(
            '01 Jan 2026 12:00:00',
            $values[strtolower(OrderPagePanel::handle('paymentFailedAt'))] ?? null,
        );
        $reports = $panel->financialStatusReports();
        $this->assertSame('Failed', $reports[0]['label']);
        $this->assertSame('negative', $reports[0]['theme']);
        $this->assertSame('Not applicable', $reports[1]['label']);
        $this->assertSame('Not applicable', $reports[2]['label']);

        $paymentData = $payment->toArray();
        $paymentData['failureMessage'] = null;
        $paymentWithoutMessage = Payment::fromArray($paymentData);
        $page = $store->update($pageUuid, static fn(array $data): array => [
            ...$data,
            'payment' => $paymentWithoutMessage->toArray(),
        ]);
        $values = (new OrderViewController($page))->versions()['latest'];
        $this->assertSame(
            'Not provided',
            $values[strtolower(OrderPagePanel::handle('paymentFailureMessage'))] ?? null,
        );
    }

    public function testPanelStatusAndNoticesDoNotDependOnUnrelatedPurchaseHistory(): void
    {
        $page = $this->createOrder();
        $page->version('latest')->update(['subtotal' => 'incorrect']);
        $panel = $page->panel();
        $this->assertInstanceOf(OrderPagePanel::class, $panel);

        $this->assertContains('Unpaid', array_column($panel->statusReports(), 'label'));
        $this->assertSame('', $panel->refundRequiresActionNotice());
        $this->assertSame('', $panel->refundFailureNotice());
        $this->assertSame('', $panel->disputeResponseNotice());
    }

    public function testPanelExplainsPaymentIssuesThatNeedAttention(): void
    {
        $createdAt = new DateTimeImmutable('2026-01-01T12:00:00Z');
        $page = $this->createOrder(createdAt: $createdAt);
        $paymentIntentId = 'pi_action';
        $chargeId = 'ch_action';
        $amount = Money::of('32.00', 'EUR');
        $payment = Payment::fromSnapshot(new PaymentSnapshot(
            amount: $amount,
            amountReceived: $amount,
            stripePaymentIntentId: $paymentIntentId,
            stripeChargeId: $chargeId,
            stripePaymentMethodId: 'pm_action',
            paymentIntentStatus: PaymentIntent::STATUS_SUCCEEDED,
            chargeStatus: Charge::STATUS_SUCCEEDED,
            methodType: 'card',
            createdAt: $createdAt->getTimestamp(),
            chargeCreatedAt: $createdAt->getTimestamp(),
            chargePaid: true,
            chargeCaptured: true,
            amountCaptured: $amount,
        ), PaymentStatus::Paid, 'EUR');
        $refund = RefundSnapshot::fromStripe([
            'id' => 're_action',
            'object' => Refund::OBJECT_NAME,
            'amount' => 1600,
            'currency' => 'eur',
            'payment_intent' => $paymentIntentId,
            'charge' => $chargeId,
            'created' => $createdAt->getTimestamp(),
            'status' => Refund::STATUS_REQUIRES_ACTION,
            'reason' => 'future_refund_reason',
        ], $paymentIntentId);
        $failedRefund = RefundSnapshot::fromStripe([
            'id' => 're_failed',
            'object' => Refund::OBJECT_NAME,
            'amount' => 800,
            'currency' => 'eur',
            'payment_intent' => $paymentIntentId,
            'charge' => $chargeId,
            'created' => $createdAt->getTimestamp(),
            'status' => Refund::STATUS_FAILED,
            'failure_reason' => 'declined',
        ], $paymentIntentId);
        $refunds = RefundCollection::fromSnapshots([$refund, $failedRefund], $paymentIntentId, $amount)
            ->observed(null, $createdAt);
        $stripeDispute = [
            'id' => 'dp_response',
            'object' => Dispute::OBJECT_NAME,
            'amount' => 1600,
            'currency' => 'eur',
            'payment_intent' => $paymentIntentId,
            'charge' => $chargeId,
            'created' => $createdAt->getTimestamp(),
            'status' => Dispute::STATUS_NEEDS_RESPONSE,
            'reason' => 'fraudulent',
            'evidence_details' => [
                'due_by' => $createdAt->modify('+7 days')->getTimestamp(),
                'has_evidence' => false,
                'past_due' => false,
                'submission_count' => 0,
            ],
            'balance_transactions' => [],
        ];
        $dispute = DisputeSnapshot::fromStripe($stripeDispute, $paymentIntentId);
        $unchallengeableDispute = DisputeSnapshot::fromStripe([
            ...$stripeDispute,
            'id' => 'dp_unchallengeable',
            'status' => Dispute::STATUS_LOST,
            'evidence_details' => [
                ...$stripeDispute['evidence_details'],
                'due_by' => 0,
            ],
        ], $paymentIntentId);
        $disputes = DisputeCollection::fromSnapshots([$dispute, $unchallengeableDispute], $paymentIntentId, $amount)
            ->observed(null, $createdAt);
        $page = (new OrderPageStore($this->kirby))->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'complete',
            'paymentStatus' => 'paid',
            'stripeCheckoutSessionId' => 'cs_action',
            'stripeShippingRateIds' => [],
            'stripePaymentIntentId' => $paymentIntentId,
            'stripeChargeId' => $chargeId,
            'checkoutCompletedAt' => $data['createdAt'],
            'paidAt' => $data['createdAt'],
            'discountTotal' => '0',
            'shippingTotal' => '0',
            'taxTotal' => '0',
            'total' => '32.00',
            'customFields' => [],
            'discounts' => [],
            'payment' => $payment->toArray(),
            'refundStatus' => $refunds->refundStatus()->value,
            'refundHasActive' => $refunds->refundHasActive(),
            'refundRequiresAction' => $refunds->refundRequiresAction(),
            'refundHasFailed' => $refunds->refundHasFailed(),
            'refundedTotal' => '0',
            'refundUpdatedAt' => $data['createdAt'],
            'refunds' => $refunds->toArray(),
            'disputeStatus' => $disputes->disputeStatus()->value,
            'disputeRequiresResponse' => $disputes->disputeRequiresResponse(),
            'disputeHasLost' => $disputes->disputeHasLost(),
            'disputeUpdatedAt' => $data['createdAt'],
            'disputes' => $disputes->toArray(),
        ]);
        $panel = $page->panel();
        $this->assertInstanceOf(OrderPagePanel::class, $panel);
        $fields = Fields::for($page, 'current');
        $overviewStats = $fields->field('orderviewstatusreports');
        $paymentStats = $fields->field('orderviewfinancialstatusreports');
        $this->assertInstanceOf(StatsField::class, $overviewStats);
        $this->assertInstanceOf(StatsField::class, $paymentStats);
        $this->assertSame('', $overviewStats->props()['label']);
        $this->assertSame('', $paymentStats->props()['label']);
        $this->assertSame(
            ['Complete', 'Paid', 'Refund requires action', 'Needs response'],
            array_column($overviewStats->reports(), 'label'),
        );
        $this->assertSame(
            ['Paid', 'Refund requires action', 'Needs response'],
            array_column($paymentStats->reports(), 'label'),
        );
        $this->assertSame(['positive', 'positive', 'negative', 'negative'], array_column($overviewStats->reports(), 'theme'));

        $values = (new OrderViewController($page))->versions()['latest'];
        $this->assertSame(
            '€32.00',
            $values[strtolower(OrderPagePanel::handle('formattedPaymentAmount'))] ?? null,
        );
        $this->assertSame(
            '€32.00',
            $values[strtolower(OrderPagePanel::handle('formattedPaymentAmountReceived'))] ?? null,
        );
        $this->assertSame(
            '€32.00',
            $values[strtolower(OrderPagePanel::handle('formattedPaymentAmountCaptured'))] ?? null,
        );
        $this->assertSame('Card', $values[strtolower(OrderPagePanel::handle('paymentMethod'))] ?? null);
        $this->assertSame(
            '01 Jan 2026 12:00:00',
            $values[strtolower(OrderPagePanel::handle('paymentPaidAt'))] ?? null,
        );
        $technicalPayment = OrderData::map($values['payment'] ?? null);
        $this->assertSame('€32.00', $technicalPayment['amount'] ?? null);
        $this->assertSame('Card', $technicalPayment['methodtype'] ?? null);
        $this->assertSame('01 Jan 2026 12:00:00', $technicalPayment['createdat'] ?? null);
        $this->assertTrue($values[strtolower(OrderPagePanel::handle('hasRefunds'))] ?? false);
        $refundSummaries = OrderData::list(
            $values[strtolower(OrderPagePanel::handle('refundSummaries'))] ?? null,
        );
        $firstRefund = OrderData::map($refundSummaries[0] ?? null);
        $secondRefund = OrderData::map($refundSummaries[1] ?? null);
        $this->assertSame('€16.00', $firstRefund['amount'] ?? null);
        $this->assertSame('Needs action', $firstRefund['status'] ?? null);
        $this->assertSame('future_refund_reason', $firstRefund['reason'] ?? null);
        $this->assertSame('01 Jan 2026 12:00:00', $firstRefund['createdat'] ?? null);
        $this->assertSame('€8.00', $secondRefund['amount'] ?? null);
        $this->assertSame('Failed', $secondRefund['status'] ?? null);
        $this->assertSame('Declined', $secondRefund['reason'] ?? null);
        $technicalRefunds = OrderData::list($values['refunds'] ?? null);
        $technicalRefund = OrderData::map($technicalRefunds[0] ?? null);
        $this->assertSame('€16.00', $technicalRefund['amount'] ?? null);
        $this->assertSame('01 Jan 2026 12:00:00', $technicalRefund['createdat'] ?? null);
        $this->assertSame('01 Jan 2026 12:00:00', $technicalRefund['firstobservedat'] ?? null);
        $this->assertTrue($values[strtolower(OrderPagePanel::handle('hasDisputes'))] ?? false);
        $disputeSummaries = OrderData::list(
            $values[strtolower(OrderPagePanel::handle('disputeSummaries'))] ?? null,
        );
        $disputeSummary = OrderData::map($disputeSummaries[0] ?? null);
        $this->assertSame('€16.00', $disputeSummary['amount'] ?? null);
        $this->assertSame('Needs response', $disputeSummary['status'] ?? null);
        $this->assertSame('Fraudulent payment', $disputeSummary['reason'] ?? null);
        $this->assertSame('08 Jan 2026 12:00:00', $disputeSummary['evidencedueby'] ?? null);
        $technicalDisputes = OrderData::list($values['disputes'] ?? null);
        $technicalDispute = OrderData::map($technicalDisputes[0] ?? null);
        $this->assertSame('€16.00', $technicalDispute['amount'] ?? null);
        $this->assertSame('08 Jan 2026 12:00:00', $technicalDispute['evidencedueby'] ?? null);
        $this->assertSame('–', OrderData::map($disputeSummaries[1] ?? null)['evidencedueby'] ?? null);
        $this->assertSame('', OrderData::map($technicalDisputes[1] ?? null)['evidencedueby'] ?? null);

        $this->assertSame(
            'Refunds requiring action in Stripe: €16.00. Review the Payment tab',
            $panel->refundRequiresActionNotice(),
        );
        $this->assertSame(
            'Failed refunds: €8.00 (Declined). Review the Payment tab',
            $panel->refundFailureNotice(),
        );
        $this->assertSame(
            'Disputes requiring a response: €16.00 (respond by 08 Jan 2026 12:00:00). Review the Payment tab',
            $panel->disputeResponseNotice(),
        );
        $this->assertSame(
            $panel->disputeResponseNotice(),
            $page->toSafeString('{{ page.panel.disputeResponseNotice }}'),
        );
    }

    public function testStaleOrderPageDoesNotOverwriteCanonicalUpdates(): void
    {
        $old = $this->createOrder();
        (new OrderPageStore($this->kirby))->update(self::uuidString($old), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ]);
        $updated = $old->update(['note' => 'A later project edit']);
        $this->assertSame('open', $this->value($updated, 'checkoutStatus'));
        $this->assertSame('A later project edit', $this->value($updated, 'note'));
    }

    public function testOrderCollectionReadsCannotInvokeProtectedPageActions(): void
    {
        $this->createOrder();
        $orders = (new StripeCheckout($this->kirby))->orders();
        $actions = ['copy', 'createChild', 'save', 'render', 'update', 'persistOrderContent', 'deleteStoredOrder'];

        foreach ($actions as $action) {
            $this->assertSame([null], $orders->pluck($action), $action);
        }
    }

    #[DataProvider('protectedActions')]
    public function testInternalKirbyUserCannotChangeStructureOrCanonicalFields(string $action, bool $container): void
    {
        $page = $container ? (new OrderPageStore($this->kirby))->initialize() : $this->createOrder();
        $this->expectException($action === 'sort' ? LogicException::class : PermissionException::class);

        match ($action) {
            'title' => $page->changeTitle('Other'),
            'slug' => $page->changeSlug('other'),
            'status' => $page->changeStatus('unlisted'),
            'publish' => $page->publish(),
            'delete' => $page->delete(),
            'copy' => $page->copy(),
            'duplicate' => $page->duplicate('duplicate'),
            'sort' => $page->changeNum(1),
            'child' => $page->createChild(['slug' => 'child']),
            'canonical' => $page->update(['paymentStatus' => 'paid']),
            'save' => $page->save(['paymentStatus' => 'paid']),
            default => $this->fail('Unknown action'),
        };
    }

    /** @return iterable<string, array{string, bool}> */
    public static function protectedActions(): iterable
    {
        $actions = ['title', 'slug', 'status', 'publish', 'delete', 'copy', 'duplicate', 'sort', 'child', 'canonical', 'save'];

        foreach ($actions as $action) {
            yield 'order ' . $action => [$action, false];
            yield 'container ' . $action => [$action, true];
        }
    }

    #[DataProvider('protectedBlueprintActions')]
    public function testCustomBlueprintsCannotRemoveOrderProtection(string $user, string $action): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            users: [[
                'id' => 'admin',
                'email' => 'admin@example.test',
                'role' => 'admin',
            ]],
            impersonate: $user,
            beforeApp: static function (TestWorkspace $workspace): void {
                // Allow both templates and a real move destination so unrelated Kirby rules cannot mask a missing guard.
                $templates = ['stripe-checkout-order', 'stripe-checkout-orders'];
                $workspace->writePageBlueprint('default', ['title' => 'Default']);
                $workspace->writePageBlueprint('destination', ['fields' => ['orders' => [
                    'type' => 'pagelist',
                    'templates' => $templates,
                ]]]);

                foreach ($templates as $template) {
                    $workspace->writePageBlueprint($template, ['options' => [
                        'create' => true,
                        'changeSlug' => true,
                        'changeStatus' => true,
                        'changeTemplate' => ['default'],
                        'delete' => true,
                        'move' => true,
                    ]]);
                }
            },
        );
        $this->kirby = $this->environment->app();
        $destination = Page::create([
            'slug' => 'destination',
            'template' => 'destination',
            'isDraft' => true,
        ]);
        $pages = [$this->createOrder(), (new OrderPageStore($this->kirby))->initialize()];

        foreach ($pages as $page) {
            $contentFile = $page->version()->contentFile();

            try {
                match ($action) {
                    'create' => Page::create([
                        'slug' => 'manual',
                        'template' => $page->intendedTemplate()->name(),
                        'parent' => $page->parent(),
                        'isDraft' => true,
                    ]),
                    'template' => $page->changeTemplate('default'),
                    'move' => $page->move($destination),
                    'delete' => $page->delete(true),
                    'status' => $page->changeStatus('unlisted'),
                    'slug' => $page->changeSlug('other'),
                    default => $this->fail('Unknown action'),
                };
                $this->fail('A custom blueprint allowed ' . $action);
            } catch (PermissionException) {
                if ($action === 'create') {
                    $this->assertNull($page->parentModel()->clone()->findPageOrDraft('manual'));
                } else {
                    $this->assertFileExists($contentFile);
                }
            }
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function protectedBlueprintActions(): iterable
    {
        yield 'Panel administrator create' => ['admin', 'create'];
        yield 'Panel administrator status' => ['admin', 'status'];
        yield 'Panel administrator slug' => ['admin', 'slug'];

        $actions = ['template', 'move', 'delete'];

        foreach ($actions as $action) {
            yield 'Panel administrator ' . $action => ['admin', $action];
            yield 'internal impersonation ' . $action => ['kirby', $action];
        }
    }

    public function testOrderCannotRender(): void
    {
        $this->expectException(NotFoundException::class);
        $this->createOrder()->render();
    }

    public function testCustomBlueprintAndTranslationsDoNotDuplicateCanonicalFields(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            languages: [
                [
                    'code' => 'en',
                    'default' => true,
                    'locale' => 'en_US',
                    'name' => 'English',
                ],
                [
                    'code' => 'pt',
                    'locale' => 'pt_PT',
                    'name' => 'Português',
                ],
            ],
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writePageBlueprint('stripe-checkout-order', [
                    'extends' => 'programmatordev/stripe-checkout/pages/order',
                    'fields' => [
                        'note' => [
                            'type' => 'textarea',
                            'default' => 'New order',
                        ],
                        'stripeCheckoutSessionId' => ['default' => 'cs_blueprint_default'],
                    ],
                    'tabs' => [
                        'project' => [
                            'label' => 'Project',
                            'fields' => ['note'],
                        ],
                    ],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('pt');
        $page = $this->createOrder();
        $pageUuid = self::uuidString($page);
        $sessionIdField = $page->blueprint()->field('stripeCheckoutSessionId');
        $this->assertSame('cs_blueprint_default', $sessionIdField['default'] ?? null);
        $this->assertTrue($sessionIdField['disabled'] ?? false);
        $this->assertFalse($sessionIdField['translate'] ?? true);
        $this->assertSame('pt', $this->value($page, 'languageCode'));
        $this->assertSame('New order', $this->value($page, 'note'));
        $this->assertNull($this->value($page, 'stripeCheckoutSessionId'));
        $page = $page->update(['note' => 'Português'], 'pt');
        $page = $page->update(['note' => 'English'], 'en');
        $this->assertSame('Português', $page->version('latest')->read('pt')['note'] ?? null);
        $this->assertSame('English', $page->version('latest')->read('en')['note'] ?? null);
        $this->assertArrayNotHasKey('uuid', $page->version('latest')->read('pt'));
        $this->assertArrayNotHasKey('paymentstatus', $page->version('latest')->read('pt'));
        $this->assertArrayHasKey('note', $page->blueprint()->fields());

        $page = (new OrderPageStore($this->kirby))->update($pageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_uncertain',
            'creationUncertainAt' => $data['createdAt'],
        ]);
        $this->assertSame('Português', $page->version('latest')->read('pt')['note'] ?? null);
        $this->assertSame('English', $this->value($page, 'note'));
        $this->assertSame('creation_uncertain', $this->value($page, 'checkoutStatus'));
        // Native writes already strip untranslatable fields.
        // Simulate corrupt imported content to verify queries cannot expose a translated state.
        F::write($page->root() . '/stripe-checkout-order.pt.txt', \Kirby\Data\Txt::encode([
            'note' => 'Português',
            'paymentstatus' => 'paid',
        ]));
        $this->assertNull((new StripeCheckout($this->kirby))->order($pageUuid));
    }

    public function testFormatterAndCustomFieldsFilterRunBeforeCreationWithoutImpersonation(): void
    {
        $seen = [];
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout.orders.numberFormatter' => static fn(string $orderPageUuid): string => 'WEB-' . (new Uri($orderPageUuid))->host()],
            hooks: ['programmatordev.stripe-checkout.order.fields' => function (array $fields, OrderCreationContext $context) use (&$seen): array {
                $seen[] = [
                    'user' => App::instance()->user()?->id(),
                    'orders' => (new OrderPageStore(App::instance()))->orders()->count(),
                ];

                return [...$fields, 'salesChannel' => 'website'];
            }],
            impersonate: null,
        );
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        $this->assertSame([[
            'user' => null,
            'orders' => 0,
        ]], $seen);
        $this->assertNull($this->kirby->user());
        $this->assertSame('WEB-' . $page->slug(), $this->value($page, 'orderNumber'));
        $this->assertSame('website', $this->value($page, 'salesChannel'));
    }

    public function testFilterCannotOverrideCanonicalFieldsOrLeaveAnOrderBehind(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(hooks: [
            'programmatordev.stripe-checkout.order.fields' => fn(): array => ['total' => '1'],
        ]);
        $this->kirby = $this->environment->app();

        try {
            $this->createOrder();
            $this->fail('Expected invalid custom fields.');
        } catch (OrderDataException $error) {
            $this->assertSame('order.custom_fields_invalid', $error->errorCode());
            $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        }
    }

    public function testUnownedContainerIsNotAdoptedOrOverwritten(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(beforeApp: static function (TestWorkspace $workspace): void {
            $workspace->writeDraftPage('stripe-checkout-orders', 'default', ['title' => 'Mine']);
        });
        $this->kirby = $this->environment->app();
        $file = $this->environment->workspace()->roots()['content'] . '/_drafts/stripe-checkout-orders/default.txt';
        $before = F::read($file);

        try {
            (new OrderPageStore($this->kirby))->initialize();
            $this->fail('Expected a collision.');
        } catch (OrderStorageException) {
            $this->assertSame($before, F::read($file));
        }

        $this->expectException(OrderQueryException::class);
        (new StripeCheckout($this->kirby))->orders();
    }

    public function testReadsDoNotRecreateMissingStorage(): void
    {
        $root = $this->environment->workspace()->roots()['content'] . '/_drafts/stripe-checkout-orders';
        Dir::remove($root);
        $api = new StripeCheckout($this->kirby);
        $this->assertCount(0, $api->orders());
        $this->assertNull($api->order('page://missing'));
        $this->assertDirectoryDoesNotExist($root);
        $this->createOrder();
        $this->assertCount(1, $api->orders());
    }

    public function testOrderQueriesReturnIdentifiablePagesWithoutValidatingPurchaseHistory(): void
    {
        $user = new User(['id' => 'buyer']);
        $page = $this->createOrder(self::uuidString($user));
        $uuid = self::uuidString($page);
        $page->version('latest')->update(['subtotal' => 'incorrect']);
        $api = new StripeCheckout($this->kirby);

        $this->assertSame([$page->id()], $api->orders()->filterBy('paymentStatus', 'unpaid')->keys());
        $this->assertSame($page->id(), $api->order($uuid)?->id());
        $this->assertSame([$page->id()], $api->ordersFor($user)->keys());
        $this->assertSame($page->id(), $api->orderFor($user, $uuid)?->id());
        $this->assertNull((new OrderPageStore($this->kirby))->readOrder($uuid));
    }

    public function testOrderQueriesExcludeUnrecognizedDraftsWithoutLosingValidOrders(): void
    {
        $valid = $this->createOrder();
        $mismatched = $this->createOrder();
        $mismatchedUuid = self::uuidString($mismatched);
        $mismatched->version('latest')->update(['uuid' => 'different']);
        $malformed = $this->createOrder();
        $malformed->version('latest')->update(['uuid' => 'order#fragment']);
        Dir::move($malformed->root(), dirname($malformed->root()) . '/order#fragment');
        $unsupported = $this->createOrder();
        $unsupported->version('latest')->update(['stripeCheckout' => [
            'owner' => 'programmatordev/stripe-checkout',
            'schemaVersion' => 99,
        ]]);

        $api = new StripeCheckout($this->kirby);
        $this->assertSame([$valid->id()], $api->orders()->keys());
        $this->assertNull($api->order($mismatchedUuid));
        $this->assertNull($api->order('page://order#fragment'));
        $this->assertNull($api->order(self::uuidString($unsupported)));
    }

    public function testFailedNativeCreationIsNotReturnedAsAnOrder(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(hooks: [
            'page.create:before' => function (Page $page): void {
                if ($page instanceof OrderPage) {
                    throw new RuntimeException('Injected write failure');
                }
            },
        ]);
        $this->kirby = $this->environment->app();

        try {
            $this->createOrder();
            $this->fail('Expected failed creation.');
        } catch (OrderStorageException $error) {
            $this->assertSame('persistence.write_failed', $error->errorCode());
            $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        }
    }

    public function testNativePageApiRequiresOrderReadPermission(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['api.allowImpersonation' => true],
            roles: [['name' => 'staff']],
            users: [[
                'id' => 'staff',
                'email' => 'staff@example.test',
                'role' => 'staff',
            ]],
        );
        $this->kirby = $this->environment->app();
        $order = $this->createOrder();
        $kirby = $this->kirby->clone();
        $kirby->impersonate('staff');
        $store = new OrderPageStore($kirby);
        $this->assertFalse($store->initialize()->isAccessible());
        $this->assertFalse($store->requirePage($order->id())->isListable());

        $this->expectException(NotFoundException::class);
        $kirby->api()->call('pages/' . str_replace('/', '+', $order->id()), 'GET');
    }

    public function testPermissionsDoNotRestrictTrustedQueriesButDoRestrictEdits(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            roles: [[
                'name' => 'reader',
                'permissions' => ['programmatordev.stripe-checkout' => [
                    'orders.read' => true,
                    'orders.update' => false,
                ]],
            ]],
            users: [[
                'id' => 'reader',
                'email' => 'reader@example.test',
                'role' => 'reader',
            ]],
            impersonate: 'reader',
        );
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        $this->assertTrue($page->isAccessible());
        $this->assertSame('reader', $this->kirby->user()?->id());

        try {
            Changes::save($page, ['note' => 'Denied']);
            $this->fail('Read-only users cannot save pending edits.');
        } catch (PermissionException) {
            $this->assertFalse($page->version('changes')->exists());
        }

        $this->kirby->impersonate(null);
        $this->assertFalse($page->isReadable());
        $this->assertCount(1, (new StripeCheckout($this->kirby))->orders());
        $this->expectException(PermissionException::class);
        $page->update(['note' => 'Denied']);
    }

    #[DataProvider('orderEditorPermissions')]
    public function testPublishingCustomFieldsRequiresOrderAndPagePermissions(
        bool $canReadOrders,
        bool $canUpdatePages,
        bool $canPublish,
    ): void {
        $page = $this->createOrderAsEditor($canReadOrders, $canUpdatePages);

        try {
            Changes::publish($page, ['note' => 'Gift wrap']);
            $published = true;
        } catch (PermissionException) {
            $published = false;
        }

        $this->assertSame($canPublish, $published);
        $saved = (new OrderPageStore($this->kirby))->requirePage($page->id());
        $this->assertSame($canPublish ? 'Gift wrap' : null, $this->value($saved, 'note'));
        $this->assertFalse($saved->version('changes')->exists());
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function orderEditorPermissions(): iterable
    {
        yield 'authorized editor' => [true, true, true];
        yield 'order update without order read' => [false, true, false];
        yield 'native Page updates disabled' => [true, false, false];
    }

    public function testDirectUpdateDeniesPageEditsBeforeReloadingMissingContent(): void
    {
        $page = $this->createOrderAsEditor(canReadOrders: true, canUpdatePages: false);
        F::remove($page->version()->contentFile());

        $this->expectException(PermissionException::class);
        $page->update(['note' => 'Denied']);
    }

    public function testConcurrentCanonicalWritesReloadAfterTheFirstCommit(): void
    {
        $page = $this->createOrder();
        $uuid = self::uuidString($page);
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/Support/Order/concurrent-update.php'], [
            ['pipe', 'r'],
            ['pipe', 'w'],
            ['pipe', 'w'],
        ], $pipes);
        $this->assertIsResource($process);

        try {
            fwrite($pipes[0], json_encode([
                'roots' => $this->environment->workspace()->roots(),
                'uuid' => $uuid,
            ], JSON_THROW_ON_ERROR) . "\n");
            stream_set_timeout($pipes[1], 5);
            $this->assertSame("ready\n", fgets($pipes[1]));
            (new OrderPageStore($this->kirby))->update($uuid, function (array $data) use ($pipes): array {
                fwrite($pipes[0], "go\n");
                $read = [$pipes[1]];
                $write = $except = [];
                $ready = stream_select($read, $write, $except, 0, 200000);
                $earlyResult = $ready === 1 ? fgets($pipes[1]) : '';
                $this->assertSame(0, $ready, 'The second writer must wait; early result: ' . $earlyResult);

                return [
                    ...$data,
                    'checkoutStatus' => 'open',
                    'stripeCheckoutSessionId' => 'cs_test',
                    'stripeShippingRateIds' => [],
                    'checkoutOpenedAt' => $data['createdAt'],
                ];
            });
            $this->assertSame("rejected\n", fgets($pipes[1]));
            $this->assertSame('open', $this->value((new OrderPageStore($this->kirby))->order($uuid), 'checkoutStatus'));
        } finally {
            proc_terminate($process);

            foreach ($pipes as $pipe) {
                fclose($pipe);
            }

            proc_close($process);
        }
    }

    public function testNativePanelChangesPreserveCompleteSnapshots(): void
    {
        $page = $this->createOrder();
        $store = new OrderPageStore($this->kirby);
        $before = $store->data($page);
        $form = Form::for($page);
        /** @var array<string, mixed> $input */
        $input = [...$form->toFormValues(), 'note' => 'Panel note'];
        $page->update($input);
        $updated = $store->requirePage($page->id());
        $this->assertSame($before, $store->data($updated));
        $this->assertSame('Panel note', $this->value($updated, 'note'));
        $changes = $updated->version('changes');
        $changes->save([...($updated->version('latest')->read('default') ?? []), 'note' => 'Published note'], 'default');
        $changes->publish('default');
        $published = $store->requirePage($page->id());
        $this->assertSame($before, $store->data($published));
        $this->assertSame('Published note', $this->value($published, 'note'));
    }

    #[DataProvider('editingContexts')]
    public function testPanelCustomEditsSurviveCanonicalUpdates(?string $languageCode, bool $reload): void
    {
        if ($languageCode !== null) {
            $this->environment->close();
            $this->environment = KirbyTestEnvironment::start(languages: [
                [
                    'code' => 'en',
                    'default' => true,
                    'locale' => 'en_US',
                    'name' => 'English',
                ],
                [
                    'code' => 'pt',
                    'locale' => 'pt_PT',
                    'name' => 'Português',
                ],
            ]);
            $this->kirby = $this->environment->app();
            $this->kirby->setCurrentLanguage($languageCode);
        }

        $page = $this->createOrder();
        $store = new OrderPageStore($this->kirby);
        $input = [...Form::for($page)->toFormValues(), 'note' => 'Pending note'];
        Changes::save($page, $input);
        $updated = $store->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ]);
        $expected = $store->data($updated);

        // Cover both a later Panel request and native publication through a retained Page whose latest-version cache predates the canonical write.
        $editingPage = $reload ? $store->requirePage($page->id()) : $page;
        Changes::publish($editingPage, $input);
        $saved = $store->requirePage($page->id());
        $this->assertSame($expected, $store->data($saved));
        $this->assertSame('Pending note', $saved->content($languageCode ?? 'default')->data()['note'] ?? null);
        $this->assertFalse($saved->version('changes')->exists($languageCode ?? 'default'));

        if ($languageCode === 'pt') {
            $translation = $saved->version('latest')->read('pt');
            $this->assertIsArray($translation);
            $this->assertArrayNotHasKey('checkoutstatus', $translation);
            $this->assertArrayNotHasKey('uuid', $translation);
        }
    }

    /** @return iterable<string, array{?string, bool}> */
    public static function editingContexts(): iterable
    {
        yield 'fresh, single language' => [null, true];
        yield 'fresh, default language' => ['en', true];
        yield 'fresh, translated custom fields' => ['pt', true];
        yield 'retained, single language' => [null, false];
        yield 'retained, default language' => ['en', false];
        yield 'retained, translated custom fields' => ['pt', false];
    }

    public function testInvalidPurchaseHistoryAllowsPendingEditsButBlocksPublication(): void
    {
        $page = $this->createOrder()->update(['note' => 'Saved']);
        Changes::save($page, ['note' => 'Pending']);
        $page->version('latest')->update(['subtotal' => 'incorrect']);

        try {
            Changes::publish($page, ['note' => 'Revised']);
            $this->fail('Invalid Order data must prevent publication.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::CONTENT_INVALID, $error->errorCode());
        }

        $saved = (new OrderPageStore($this->kirby))->order(self::uuidString($page));
        $this->assertNotNull($saved);
        $this->assertSame('Revised', $saved->version('changes')->read()['note'] ?? null);
        $this->assertSame('Saved', $this->value($saved, 'note'));
        Changes::discard($saved);
        $this->assertFalse($saved->version('changes')->exists());
    }

    public function testEditorCanDiscardPendingChangesWithoutReadingAnUnrecognizedOrder(): void
    {
        $page = $this->createOrder();
        Changes::save($page, ['note' => 'Pending']);
        $page->version('latest')->update(['uuid' => 'different']);

        try {
            $page->version('changes')->read();
            $this->fail('Pending fields must not be merged with a different Order.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::ORDER_UNAVAILABLE, $error->errorCode());
        }

        Changes::discard($page);
        $this->assertFalse($page->version('changes')->exists());
    }

    public function testNativeVersionPublishIgnoresProtectedChangesButDirectUpdatesRejectThem(): void
    {
        $page = $this->createOrder();
        $store = new OrderPageStore($this->kirby);
        $expected = $store->data($page);
        $page->version('changes')->save([
            ...($page->version('latest')->read('default') ?? []),
            'paymentStatus' => 'paid',
            'note' => 'Custom note',
        ]);
        $page->version('changes')->publish();
        $saved = $store->requirePage($page->id());
        $this->assertSame($expected, $store->data($saved));
        $this->assertSame('Custom note', $this->value($saved, 'note'));

        $this->expectException(PermissionException::class);
        $saved->update(['paymentStatus' => 'paid']);
    }

    public function testCanonicalUpdatesInvalidatePageCacheOnlyWhenCommitted(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'cache' => ['pages' => ['active' => true]],
        ]);
        $this->kirby = $this->environment->app();
        $page = $this->createOrder(createdAt: new DateTimeImmutable('2025-01-01T00:00:00Z'));
        $uuid = self::uuidString($page);
        $store = new OrderPageStore($this->kirby);
        $cache = $this->kirby->cache('pages');
        $cache->set('order-summary', 'creating');
        $this->assertSame('creating', $cache->get('order-summary'));
        $store->update($uuid, static fn(array $data): array => $data);
        $this->assertSame('creating', $cache->get('order-summary'));
        $before = $store->data($store->requirePage($page->id()));
        $unchanged = $store->update($uuid, static fn(array $data): array => [
            ...$data,
            'stripePaymentIntentId' => null,
            'refundedTotal' => '0.00',
        ]);
        $this->assertSame($before, $store->data($unchanged));
        $this->assertSame('creating', $cache->get('order-summary'));

        try {
            $store->update($uuid, static fn(array $data): array => [...$data, 'uuid' => 'changed']);
            $this->fail('Expected immutable identity rejection.');
        } catch (OrderDataException) {
            $this->assertSame('creating', $cache->get('order-summary'));
        }

        $store->update($uuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_uncertain',
            'creationUncertainAt' => $data['createdAt'],
        ]);
        $this->assertNull($cache->get('order-summary'));
    }

    public function testOrderChangesRetainNativeEditorLocks(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(users: [
            [
                'id' => 'first-editor',
                'email' => 'first@example.test',
                'role' => 'admin',
            ],
            [
                'id' => 'second-editor',
                'email' => 'second@example.test',
                'role' => 'admin',
            ],
        ], impersonate: 'first-editor');
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        Changes::save($page, ['note' => 'First editor']);
        $this->assertSame('first-editor', $page->version('changes')->read()['lock'] ?? null);
        $this->kirby->impersonate('second-editor');
        $this->assertTrue($page->version('changes')->isLocked());
        $this->expectException(LockedContentException::class);
        Changes::publish($page, ['note' => 'Second editor']);
    }

    #[DataProvider('translatedPermissionActions')]
    public function testOrderPermissionErrorsUseThePanelTranslation(string $action, string $suffix): void
    {
        $this->kirby->setCurrentTranslation('pt_PT');
        $page = $this->createOrder();
        $this->expectException(PermissionException::class);
        $this->expectExceptionMessage(I18n::template('programmatordev.stripe-checkout.orders.errors.' . $suffix));

        match ($action) {
            'update' => $page->update(['paymentStatus' => 'paid']),
            'createChild' => $page->createChild(['slug' => 'child']),
            'copy' => $page->copy(),
            'save' => $page->save(['note' => 'Bypass']),
            default => $this->fail('Unknown action'),
        };
    }

    /** @return iterable<string, array{string, string}> */
    public static function translatedPermissionActions(): iterable
    {
        yield 'protected facts' => ['update', 'protectedFields'];
        yield 'manual creation' => ['createChild', 'manualCreation'];
        yield 'structure' => ['copy', 'protectedStructure'];
        yield 'low-level save' => ['save', 'directSave'];
    }

    public function testNativeUuidConfigurationIsUsedForStoredOrders(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: ['content.uuid' => 'uuid-v4']);
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        $uuid = $page->uuid();
        $this->assertNotNull($uuid);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $uuid->id());
        $this->assertSame($uuid->id(), $page->slug());
    }

    public function testDisabledUuidsReportUnavailableUserQueries(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: ['content.uuid' => false]);
        $this->kirby = $this->environment->app();
        $this->expectException(OrderQueryException::class);
        $this->expectExceptionMessage('persistence.user_uuid_unavailable');
        (new StripeCheckout($this->kirby))->ordersFor(new User(['id' => 'buyer']));
    }

    public function testFailedReducerReleasesItsLockAndReentrantWritesFail(): void
    {
        $page = $this->createOrder();
        $store = new OrderPageStore($this->kirby);
        $uuid = self::uuidString($page);

        try {
            $store->update($uuid, static fn(array $data): array => $store->data($store->update($uuid, static fn(array $data): array => $data)));
            $this->fail('Expected reentrant write rejection.');
        } catch (OrderStorageException $error) {
            $this->assertSame('persistence.reentrant_write', $error->errorCode());
        }

        $updated = $page->update(['note' => 'Recovered']);
        $this->assertSame('Recovered', $this->value($updated, 'note'));
    }

    public function testCanonicalUpdateAdvancesTimeBeforeValidatingObservations(): void
    {
        $earlier = '2025-01-01T00:00:00Z';
        $page = $this->createOrder(createdAt: new DateTimeImmutable($earlier));
        $now = OrderData::timestamp(new DateTimeImmutable());
        $updated = (new OrderPageStore($this->kirby))->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $now,
        ]);
        $this->assertSame($now, $this->value($updated, 'checkoutOpenedAt'));
        $this->assertGreaterThanOrEqual($now, $this->value($updated, 'updatedAt'));
    }

    public function testDiagnosticsExposeInvalidRecordsWithoutCustomerData(): void
    {
        $page = $this->createOrder();
        $page->version('latest')->update(['subtotal' => 'private-invalid-value'], 'default');
        $report = (new LocalDiagnostics($this->kirby))->report();
        $check = $report->check('orders');

        $this->assertNotNull($check);
        $this->assertSame('fail', $check->status()->value);
        $this->assertSame(['count' => '1'], $check->context());
        $this->assertStringNotContainsString('private-invalid-value', json_encode($report->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testCustomFieldHooksSeeTheirNativeBeforeAndAfterValuesOnly(): void
    {
        $seen = [];
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(hooks: [
            'page.update:before' => function (Page $page) use (&$seen): void {
                $seen[] = ['before', $page->content()->data()['note'] ?? null];
            },
            'page.update:after' => function (Page $newPage, Page $oldPage) use (&$seen): void {
                $seen[] = ['after', $oldPage->content()->data()['note'] ?? null, $newPage->content()->data()['note'] ?? null];
            },
        ]);
        $this->kirby = $this->environment->app();
        $page = $this->createOrder();
        $page->update(['note' => 'Updated']);
        (new OrderPageStore($this->kirby))->update(self::uuidString($page), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_uncertain',
            'creationUncertainAt' => $data['createdAt'],
        ]);
        $this->assertSame([['before', null], ['after', null, 'Updated']], $seen);
    }

    public function testMissingCanonicalContentCannotBeRecreatedByAnUpdate(): void
    {
        $page = $this->createOrder();
        $pageUuid = self::uuidString($page);
        $file = $page->root() . '/stripe-checkout-order.txt';
        F::remove($file);

        try {
            $page->update(['note' => 'Must not recreate']);
            $this->fail('Expected unavailable canonical content.');
        } catch (OrderStorageException) {
            $this->assertFileDoesNotExist($file);
            $this->assertNull((new StripeCheckout($this->kirby))->order($pageUuid));
        }
    }

    private function value(?Page $page, string $field): mixed
    {
        return $page?->content('default')->data()[strtolower($field)] ?? null;
    }

    private function createOrderAsEditor(bool $canReadOrders, bool $canUpdatePages): OrderPage
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            roles: [[
                'name' => 'editor',
                'permissions' => [
                    'programmatordev.stripe-checkout' => [
                        'orders.read' => $canReadOrders,
                        'orders.update' => true,
                    ],
                    'pages' => ['update' => $canUpdatePages],
                ],
            ]],
            users: [[
                'id' => 'editor',
                'email' => 'editor@example.test',
                'role' => 'editor',
            ]],
            impersonate: 'editor',
        );
        $this->kirby = $this->environment->app();

        return $this->createOrder();
    }

    /** @param list<SelectedOption> $selectedOptions */
    private function createOrder(
        ?string $userUuid = null,
        ?DateTimeImmutable $createdAt = null,
        array $selectedOptions = [],
        bool $requiresShipping = false,
        ?string $orderUuid = null,
    ): OrderPage {
        $price = Money::of('16', 'EUR');
        $requestedOptions = [];

        foreach ($selectedOptions as $selectedOption) {
            $requestedOptions[$selectedOption->optionId()] = $selectedOption->valueId();
        }

        $product = new Product(
            reference: 'product',
            name: 'Product',
            requiresShipping: $requiresShipping,
            price: new Price($price),
            productOptions: $selectedOptions === [] ? new ProductOptions([], []) : ProductFixture::singleVariant(
                options: $selectedOptions,
                price: new Price($price),
                requiresShipping: $requiresShipping,
                id: 'selected-variant',
            ),
        );
        $checkoutContext = new CheckoutContext(
            items: [ProductFixture::lineItem($product, quantity: 2, selectedOptions: $requestedOptions)],
            languageCode: $this->kirby->languageCode(),
            locale: 'en_US',
            userUuid: $userUuid,
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
        );
        $orderCreationContext = (new RuntimeFactory($this->kirby))->checkoutPreparationFactory()->orderCreationContext(
            orderUuid: $orderUuid ?? Uuid::generate(),
            checkoutContext: $checkoutContext,
        );
        $createdAt ??= new DateTimeImmutable();
        $sessionRequest = $requiresShipping
            ? new SessionRequest([
                'client_reference_id' => $orderCreationContext->pageUuid(),
                'currency' => strtolower($orderCreationContext->currency()),
                'expires_at' => $createdAt->add(new DateInterval(CheckoutAttempt::SESSION_LIFETIME))->getTimestamp(),
                'mode' => 'payment',
                'shipping_options' => [[
                    'shipping_rate' => 'shr_complete',
                ]],
            ])
            : null;

        return (new OrderPageStore($this->kirby))->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: $userUuid === null ? 'guest' : null,
                sessionRequest: $sessionRequest,
            ),
            createdAt: $createdAt,
        );
    }
}
