<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Language;
use Kirby\Cms\ModelWithContent;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\Storage;
use Kirby\Content\VersionId;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionReconciler;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DisputeRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ReconciliationOutcome;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\RefundRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunner;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\OrderReferenceSelector;
use ProgrammatorDev\StripeCheckout\Kirby\OrderHookDispatcher;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderWriteLock;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEvent;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailure;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionReconciliationRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\Exception\CheckoutSessionGatewayException;
use ProgrammatorDev\StripeCheckout\Stripe\Dispute\DisputeGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Refund\RefundGatewayInterface;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\FakeCheckoutSessionGateway;
use RuntimeException;
use Stripe\Event;

final class CheckoutSessionReconcilerTest extends KirbyTestCase
{
    private OrderPageStore $orderPageStore;
    private OrderCreationContext $orderCreationContext;
    private SessionRequest $sessionRequest;
    private DateTimeImmutable $createdAt;
    /** @var list<LifecycleEvent> */
    private array $delivered = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->orderPageStore = new OrderPageStore($this->kirby);
        $this->createdAt = new DateTimeImmutable('2026-10-01T12:00:00Z');
        $line = OrderFixture::lineItemData();
        $line['requiresShipping'] = false;
        $this->orderCreationContext = new OrderCreationContext(
            uuid: 'reconciliation001',
            orderNumber: 'ORD-RECONCILIATION001',
            checkoutSource: \ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource::Cart,
            cartRevision: 'revision',
            userUuid: null,
            languageCode: null,
            uiMode: \ProgrammatorDev\StripeCheckout\Checkout\UiMode::Hosted,
            currency: 'EUR',
            lineItems: [InitiatingLineItemSnapshot::fromArray($line)],
        );
        $this->sessionRequest = new SessionRequest([
            'mode' => 'payment',
            'currency' => 'eur',
            'client_reference_id' => $this->orderCreationContext->pageUuid(),
            'expires_at' => $this->createdAt->getTimestamp() + 86400,
            'integration_identifier' => 'kirby_stripe_checkout_abcdefgh',
            'metadata' => $this->metadata(),
            'payment_intent_data' => ['metadata' => $this->metadata()],
            'line_items' => [[
                'quantity' => 2,
                'metadata' => [
                    ...$this->metadata(),
                    PluginMetadata::LINE_KEY => 'line_0',
                ],
            ]],
        ]);
        $attempt = CheckoutAttemptFactory::create($this->orderCreationContext, $this->createdAt, sessionRequest: $this->sessionRequest);
        $this->orderPageStore->create($this->orderCreationContext, $attempt, $this->createdAt);
        $delivered = &$this->delivered;
        $hooks = [];
        $names = ['session.created', 'payment.pending', 'payment.requiresAction', 'payment.succeeded', 'payment.failed', 'checkout.expired'];

        foreach ($names as $name) {
            $hooks['programmatordev.stripe-checkout.' . $name] = function (OrderPage $order, LifecycleEvent $lifecycleEvent) use (&$delivered): void {
                // Read the committed Page inside the observer; delivery must follow persistence and lock release.
                $order->version('latest')->read('default');
                $delivered[] = $lifecycleEvent;
            };
        }

        $this->kirby->extend(['hooks' => $hooks]);
    }

    #[DataProvider('outcomes')]
    public function testCommitsAuthoritativeOutcomesRegardlessOfTriggerAge(
        string $eventType,
        string $sessionStatus,
        string $sessionPaymentStatus,
        string $paymentIntentStatus,
        string $expectedPaymentStatus,
        string $expectedLifecycleEventType,
    ): void {
        $record = $this->record($sessionStatus, $sessionPaymentStatus, $paymentIntentStatus);
        $gateway = $this->gateway($record);
        $orderPage = $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event($eventType));
        $data = $this->data($orderPage);

        $this->assertSame($expectedPaymentStatus, $data['paymentStatus']);
        $this->assertSame($sessionStatus, $data['checkoutStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(1, $this->entries('events')[0]['attempts']);
        $this->assertSame('in_current', $data['stripeInvoiceId']);
        $this->assertSame(['session.created', $expectedLifecycleEventType], $this->deliveredEventTypes());
        $this->assertSame($eventType, $this->deliveries()[1]->triggerType());
        $this->assertSame('evt_first', $this->deliveries()[1]->triggerId());
        $this->assertSame($expectedPaymentStatus, $this->deliveries()[1]->payment()?->status()->value);
        $this->assertCount(1, $gateway->reconciliationRetrievals);
        $this->assertSame([], $gateway->requests);

        if ($sessionStatus === 'complete') {
            $this->assertSame('32.00', $data['total']);
            $this->assertSame([], $data['customFields']);
            $this->assertSame([], $data['discounts']);
            $this->assertSame('li_first', $this->entries('lineItems')[0]['stripeLineItemId']);
        }
    }

    /** @return iterable<string, array{string, string, string, string, string, string}> */
    public static function outcomes(): iterable
    {
        yield 'immediate payment' => ['checkout.session.completed', 'complete', 'paid', 'succeeded', 'paid', 'payment.succeeded'];
        yield 'delayed payment' => ['checkout.session.completed', 'complete', 'unpaid', 'processing', 'pending', 'payment.pending'];
        yield 'delayed success' => ['checkout.session.async_payment_succeeded', 'complete', 'paid', 'succeeded', 'paid', 'payment.succeeded'];
        yield 'delayed failure' => ['checkout.session.async_payment_failed', 'complete', 'unpaid', 'requires_payment_method', 'failed', 'payment.failed'];
        yield 'expired checkout' => ['checkout.session.expired', 'expired', 'unpaid', 'canceled', 'unpaid', 'checkout.expired'];
    }

    public function testCapturesActionsAfterPendingAndPreservesTheOriginalFactsAfterPayment(): void
    {
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $pending = $this->deliveries()[1];
        $this->assertNull($pending->payment()?->nextAction());

        $stripeEvent = $this->actionEvent();
        $orderPage = $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
        $this->assertSame('pending', $this->orderPageStore->data($orderPage)['paymentStatus']);
        $actionEvent = $this->deliveries()[2];
        $payment = $actionEvent->payment() ?? $this->fail('Captured actions require payment facts.');
        $nextAction = $payment->nextAction() ?? $this->fail('Provider action was not captured.');
        $this->assertSame('payment.requiresAction', $actionEvent->type()->value);
        $this->assertSame('payment_intent.requires_action', $actionEvent->triggerType());
        $this->assertSame('123456789', $nextAction->details()['reference']);
        $this->assertNull($nextAction->toPaymentIntent()->client_secret ?? null);
        $this->assertNull(Payment::fromArray(OrderData::map($this->data()['payment']))->nextAction());
        $this->assertArrayNotHasKey('nextAction', OrderData::map($actionEvent->orderSnapshot()['payment']));

        $gateway = $this->gateway($this->record('complete', 'paid', 'succeeded'));
        $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event('checkout.session.async_payment_succeeded', 'evt_paid'));
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame('payment.succeeded', $this->deliveries()[3]->type()->value);
        $this->assertSame('pending', $payment->status()->value);
        $this->assertSame('123456789', $nextAction->details()['reference']);
        $this->assertNull($this->deliveries()[3]->payment()?->nextAction());
        $this->assertNull(Payment::fromArray(OrderData::map($this->data()['payment']))->nextAction());

        $details = $nextAction->details();
        $details['reference'] = 'MUTATED';
        $this->assertSame('123456789', $nextAction->details()['reference']);
        $entries = $this->entries('lifecycleDeliveries');
        $restored = HookDeliveryLedger::restoreEvent(OrderData::map(OrderData::map($entries[3])['event']));
        $this->assertSame('123456789', $restored->payment()?->nextAction()?->details()['reference']);

        $serialized = json_encode($this->data(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('SECRET_CANARY', $serialized);
        $this->assertStringNotContainsString('client_secret', $serialized);
    }

    public function testDuplicatesDoNotReadStripeOrDispatchAgainAndOtherEventsDoNotRepeatTransitions(): void
    {
        $gateway = $this->gateway($this->record('complete', 'paid', 'succeeded'));
        $checkoutSessionReconciler = $this->reconciler($gateway);
        $stripeEvent = $this->event();
        $orderPage = $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
        $before = $this->data();

        // A processed Event needs no new write, even if another writer holds the lock.
        OrderWriteLock::run($this->kirby, $orderPage->id(), fn() => $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent));

        $this->assertSame($before, $this->data());
        $this->assertCount(1, $gateway->reconciliationRetrievals);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event('checkout.session.async_payment_succeeded', 'evt_other'));
        $this->assertCount(2, $this->deliveries());
        $this->assertCount(2, $this->entries('events'));
    }

    public function testOutOfOrderPendingReadDoesNotOverwritePaidStateOrCapabilities(): void
    {
        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $after = $this->data();
        unset($after['events']);
        $this->assertSame($before, $after);
        $this->assertCount(2, $this->deliveries());
    }

    public function testLateActionsAreNotRetainedOrNotifiedAfterPayment(): void
    {
        $gateway = $this->gateway($this->record('complete', 'paid', 'succeeded'));
        $checkoutSessionReconciler = $this->reconciler($gateway);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->actionEvent());
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertNull(Payment::fromArray(OrderData::map($this->data()['payment']))->nextAction());
        $this->assertCount(2, $this->deliveries());
    }

    /** @param array<string, mixed> $action */
    #[DataProvider('genericActions')]
    public function testRetainsTheActiveProviderBranchWithoutAnActionAllowlist(array $action): void
    {
        $raw = $this->actionEvent()->toArray();
        $object = OrderData::map(OrderData::map($raw['data'])['object']);
        $object['next_action'] = $action;
        $raw['data'] = ['object' => $object];
        $orderPage = $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $payment = Payment::fromArray(OrderData::map($this->data($orderPage)['payment']));
        $this->assertNull($payment->nextAction());
        $this->assertEquals($action, $this->deliveries()[2]->payment()?->nextAction()?->toArray());
        $this->assertStringNotContainsString('SECRET_CANARY', json_encode($this->data($orderPage), JSON_THROW_ON_ERROR));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function genericActions(): iterable
    {
        yield 'unfamiliar provider data' => [[
            'type' => 'future_action',
            'future_action' => [
                'nested' => ['values' => [1.25, null, false]],
                'unmapped_key' => 'original provider value',
            ],
        ]];
        yield 'SDK directive' => [[
            'type' => 'use_stripe_sdk',
            'use_stripe_sdk' => [],
        ]];
    }

    public function testActionOnlyReadsCreateDeliveriesWithoutChangingCanonicalPaymentFacts(): void
    {
        $action = PaymentAction::fromArray([
            'type' => 'future_action',
            'future_action' => ['reference' => 'example'],
        ]);
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        unset($before['lifecycleDeliveries']);
        $checkoutSessionReconciler = $this->reconciler($this->gateway($this->record(action: $action)));
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $captured = $this->data();
        $after = $captured;
        unset($after['lifecycleDeliveries']);
        $this->assertSame($before, $after);
        $this->assertCount(3, $this->deliveries());
        $this->assertSame('example', $this->deliveries()[2]->payment()?->nextAction()?->details()['reference']);

        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertSame($captured, $this->data());
        $this->assertCount(3, $this->deliveries());
    }

    public function testActionsBeforeCompletionNotifyImmediatelyAndPendingDoesNotRepeatThem(): void
    {
        $gateway = $this->gateway($this->record('open'));
        $checkoutSessionReconciler = $this->reconciler($gateway);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->actionEvent());
        $this->assertCount(1, $gateway->reconciliationRetrievals);
        $this->assertSame('unpaid', $this->data()['paymentStatus']);
        $this->assertSame(['session.created', 'payment.requiresAction'], $this->deliveredEventTypes());
        $this->assertSame('unpaid', $this->deliveries()[1]->paymentStatus()->value);
        $this->assertSame('open', $this->deliveries()[1]->checkoutStatus()->value);
        $this->assertSame('123456789', $this->deliveries()[1]->payment()?->nextAction()?->details()['reference']);
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame(['session.created', 'payment.requiresAction', 'payment.pending'], $this->deliveredEventTypes());
        $this->assertNull($this->deliveries()[2]->payment()?->nextAction());
    }

    public function testActionDeduplicationUsesEventIdentityAndFingerprintNotTimestampOrdering(): void
    {
        $checkoutSessionReconciler = $this->reconciler($this->gateway($this->record()));
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->actionEvent());
        $raw = $this->actionEvent()->toArray();
        $raw['id'] = 'evt_identical';
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(3, $this->deliveries());
        $raw['id'] = 'evt_changed';
        $object = OrderData::map(OrderData::map($raw['data'])['object']);
        $object['next_action'] = [
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => ['reference' => 'CHANGED'],
        ];
        $raw['data'] = ['object' => $object];
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $payment = Payment::fromArray(OrderData::map($this->data()['payment']));
        $this->assertNull($payment->nextAction());
        $this->assertSame('123456789', $this->deliveries()[2]->payment()?->nextAction()?->details()['reference']);
        $this->assertSame('CHANGED', $this->deliveries()[3]->payment()?->nextAction()?->details()['reference']);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(4, $this->deliveries());
        $this->assertSame('payment.requiresAction', $this->deliveries()[3]->type()->value);

        $raw = $this->actionEvent()->toArray();
        $raw['id'] = 'evt_same_evidence_late';
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(4, $this->deliveries());
    }

    public function testPrunedActionEvidenceStillSuppressesDuplicatesAndAllowsADifferentAction(): void
    {
        $gateway = $this->gateway($this->record());
        $checkoutSessionReconciler = $this->reconciler($gateway);
        $stripeEvent = $this->actionEvent();
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
        $before = $this->data();
        $actionDelivery = OrderData::map($this->entries('lifecycleDeliveries')[3]);
        $this->orderPageStore->pruneLifecycleDeliveryPayloads($this->orderCreationContext->pageUuid(), OrderData::date($actionDelivery['expiresAt']));
        $after = $this->data();
        unset($before['lifecycleDeliveries'], $after['lifecycleDeliveries']);
        $this->assertSame($before, $after);
        $this->assertStringNotContainsString('123456789', OrderData::json($this->data()));
        $this->assertCount(3, $this->deliveries());

        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
        $this->assertCount(1, $gateway->reconciliationRetrievals);
        $raw = $stripeEvent->toArray();
        $raw['id'] = 'evt_identical_after_pruning';
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(3, $this->deliveries());
        $raw['id'] = 'evt_changed_after_pruning';
        $object = OrderData::map(OrderData::map($raw['data'])['object']);
        $object['next_action'] = [
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => ['reference' => 'CHANGED'],
        ];
        $raw['data'] = ['object' => $object];
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(4, $this->delivered);
        $this->assertSame(3, $this->deliveries()[3]->revision());
        $this->assertSame('CHANGED', $this->deliveries()[3]->payment()?->nextAction()?->details()['reference']);
        $changedDelivery = OrderData::map($this->entries('lifecycleDeliveries')[4]);
        $this->orderPageStore->pruneLifecycleDeliveryPayloads($this->orderCreationContext->pageUuid(), OrderData::date($changedDelivery['expiresAt']));
        $raw = $stripeEvent->toArray();
        $raw['id'] = 'evt_old_evidence_after_second_pruning';
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', Event::constructFrom($raw));
        $this->assertCount(4, $this->deliveries());
    }

    public function testActionDeliveryRetryUsesTheOriginalSnapshotAfterPayment(): void
    {
        $observed = [];
        $orderStatuses = [];
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.payment.requiresAction' => function (OrderPage $order, LifecycleEvent $lifecycleEvent) use (&$observed, &$orderStatuses): void {
                $observed[] = $lifecycleEvent;
                $orderStatuses[] = $order->content()->toArray()['paymentstatus'];

                if (count($observed) === 1) {
                    throw new RuntimeException('SECRET_CANARY');
                }

            },
        ]]);
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->actionEvent());
        $entry = $this->entries('lifecycleDeliveries')[3];
        $this->assertSame('failed', $entry['status']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertNull(Payment::fromArray(OrderData::map($this->data()['payment']))->nextAction());

        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $result = (new OrderHookDispatcher($this->kirby))->retryFailed($this->orderCreationContext->pageUuid(), $observed[0]->deliveryId());
        $this->assertTrue($result->isDelivered());
        $after = $this->data();
        unset($before['lifecycleDeliveries'], $after['lifecycleDeliveries']);
        $this->assertSame($before, $after);
        $this->assertCount(2, $observed);
        $this->assertSame(['pending', 'paid'], $orderStatuses);
        $this->assertSame($observed[0]->toArray(), $observed[1]->toArray());
        $this->assertSame('pending', $observed[1]->paymentStatus()->value);
        $this->assertSame('123456789', $observed[1]->payment()?->nextAction()?->details()['reference']);
        $retried = $this->entries('lifecycleDeliveries')[3];
        $this->assertSame('delivered', $retried['status']);
        $this->assertSame($entry['expiresAt'], $retried['expiresAt']);
        $this->assertStringNotContainsString('SECRET_CANARY', json_encode($this->data(), JSON_THROW_ON_ERROR));
    }

    #[DataProvider('deliveryOnlyPaymentFields')]
    public function testCanonicalOrderPaymentRejectsDeliveryOnlyFields(string $field): void
    {
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $data = $this->data();
        $payment = OrderData::map($data['payment']);
        $payment[$field] = null;
        $data['payment'] = $payment;
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{string}> */
    public static function deliveryOnlyPaymentFields(): iterable
    {
        yield 'action' => ['nextAction'];
        yield 'observation watermark' => ['nextActionObservedAt'];
        yield 'action expiry' => ['nextActionExpiresAt'];
    }

    public function testCommitsReturnedCustomerCapabilitiesTogetherWithPaymentAndFrozenHookFacts(): void
    {
        $orderSnapshotSource = [
            'customer' => 'cus_buyer',
            'customer_details' => [
                'email' => 'buyer@example.com',
                'individual_name' => 'Buyer',
                'tax_ids' => [['type' => 'eu_vat', 'value' => 'PT123456789']],
                'address' => ['country' => 'PT', 'city' => 'Porto', 'line1' => 'Rua Um'],
            ],
            'consent' => ['terms_of_service' => 'accepted'],
            'custom_fields' => [[
                'key' => 'reference',
                'type' => 'text',
                'label' => ['type' => 'custom', 'custom' => 'Reference'],
                'optional' => false,
                'text' => ['value' => 'Buyer reference'],
            ]],
        ];
        $checkoutSessionReconciliationRecord = $this->record('complete', 'paid', 'succeeded', orderSnapshotSource: $orderSnapshotSource);
        $gateway = $this->gateway($checkoutSessionReconciliationRecord);
        $orderPage = $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $data = $this->data($orderPage);
        $snapshot = $this->deliveries()[1]->orderSnapshot();
        $this->assertSame('paid', $data['paymentStatus']);
        $this->assertSame('cus_buyer', $data['stripeCustomerId']);
        $this->assertSame('buyer@example.com', OrderData::map($data['customer'])['email']);
        $this->assertSame('PT', OrderData::map($data['billingAddress'])['country']);
        $this->assertSame('accepted', OrderData::map($data['consent'])['termsOfService']);
        $this->assertSame('Buyer reference', OrderData::map(OrderData::list($data['customFields'])[0])['value']);
        $this->assertEquals($data['customer'], $snapshot['customer']);
        $this->assertEquals($data['customFields'], $snapshot['customFields']);
        $this->assertEquals($data['lineItems'], $snapshot['lineItems']);
        $this->assertArrayNotHasKey('events', $snapshot);

        // Explicit provider absence replaces the previous capability facts in the same canonical commit.
        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertArrayNotHasKey('customer', $this->data());
        $this->assertSame([], $this->data()['customFields']);
        $this->assertSame('buyer@example.com', OrderData::map($this->deliveries()[1]->orderSnapshot()['customer'])['email']);
    }

    public function testInvalidCompleteObservationLeavesAllCanonicalFactsUnchanged(): void
    {
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $record = $this->record('complete', 'paid', 'succeeded', orderSnapshotSource: ['customer_details' => ['email' => 'changed@example.com']]);
        $broken = new CheckoutSessionReconciliationRecord($record->session, [], $record->paymentSource, null);

        try {
            $this->reconciler($this->gateway($broken))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
            $this->fail('Missing line items must prevent the entire canonical commit.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_INCOMPATIBLE, $error->errorCode());
        }

        $after = $this->data();
        unset($after['events']);
        $this->assertSame($before, $after);
        $this->assertSame('failed', $this->entries('events')[0]['status']);
        $this->assertCount(2, $this->deliveries());
    }

    public function testAuthoritativePaymentCanRepairFailureWithoutErasingItsHistory(): void
    {
        $this->reconciler($this->gateway($this->record('complete', 'unpaid', 'requires_payment_method')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $failedAt = $this->data()['paymentFailedAt'];
        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame($failedAt, $this->data()['paymentFailedAt']);
        $this->assertSame(['session.created', 'payment.failed', 'payment.succeeded'], $this->deliveredEventTypes());
    }

    public function testCorrelatedSessionRepairsClosedCreationWithoutAnotherPost(): void
    {
        $failedAt = OrderData::timestamp(new DateTimeImmutable());
        $this->orderPageStore->update($this->orderCreationContext->pageUuid(), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_failed',
            'creationFailedAt' => $failedAt,
        ]);
        $gateway = $this->gateway($this->record('complete', 'paid', 'succeeded'));
        $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame('complete', $this->data()['checkoutStatus']);
        $this->assertSame($failedAt, $this->data()['creationFailedAt']);
        $this->assertSame([], $gateway->requests);
    }

    public function testFailedNativeCommitLeavesTheEventRetryableAndDispatchesNoTransition(): void
    {
        $record = $this->record('complete', 'paid', 'succeeded');
        /** @var Closure(App, ModelWithContent): Storage $nativeStorage */
        $nativeStorage = $this->kirby->component('storage');
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->method('retrieveForReconciliation')->willReturnCallback(function () use ($record, $nativeStorage): CheckoutSessionReconciliationRecord {
            // Fail only the canonical write, after the Event attempt was persisted and the complete provider read succeeded.
            $this->kirby->extend(['components' => ['storage' => function (App $kirby, ModelWithContent $model) use ($nativeStorage): Storage {
                if ($model instanceof OrderPage === false) {
                    return $nativeStorage($kirby, $model);
                }

                return new class ($model) extends PlainTextStorage {
                    protected function write(VersionId $versionId, Language $language, array $fields): void
                    {
                        throw new RuntimeException('SECRET_CANARY');
                    }
                };
            }]]);

            return $record;
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);

        try {
            $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
            $this->fail('A failed native write cannot acknowledge canonical processing.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::WRITE_FAILED, $error->errorCode());
        } finally {
            $this->kirby->extend(['components' => ['storage' => $nativeStorage]]);
        }

        $this->assertSame('creating', $this->data()['checkoutStatus']);
        $this->assertSame('pending', $this->entries('events')[0]['status']);
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $this->assertFalse($this->orderPageStore->deleteEligible($this->orderCreationContext->pageUuid(), $policy, $this->createdAt->modify('+7 days')));
        $this->assertSame([], $this->deliveries());
        $this->reconciler($this->gateway($record))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(2, $this->entries('events')[0]['attempts']);
        $this->assertCount(2, $this->deliveries());
    }

    public function testFailureRecordsSanitizedEvidenceAndRetryUsesTheSameEventIdentity(): void
    {
        $gateway = $this->gateway($this->record());
        $gateway->retrievalFailure = new CheckoutSessionGatewayException(
            new CheckoutSessionFailure(CheckoutSessionFailureType::Unavailable, true),
            new RuntimeException('SECRET_CANARY'),
        );
        $checkoutSessionReconciler = $this->reconciler($gateway);

        try {
            $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
            $this->fail('Provider failure must not commit payment facts.');
        } catch (CheckoutSessionException $error) {
            $this->assertTrue($error->isRetryable());
        }

        $data = $this->data();
        $this->assertSame('creating', $data['checkoutStatus']);
        $this->assertArrayNotHasKey('payment', $data);
        $this->assertSame('failed', $this->entries('events')[0]['status']);
        $this->assertSame(CheckoutErrorCode::SESSION_UNAVAILABLE, $this->entries('events')[0]['errorCode']);
        $this->assertStringNotContainsString('SECRET_CANARY', json_encode($data, JSON_THROW_ON_ERROR));
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $checkedAt = $this->createdAt->modify('+7 days');
        $this->assertFalse($this->orderPageStore->deleteEligible($this->orderCreationContext->pageUuid(), $policy, $checkedAt));

        $gateway->retrievalFailure = null;
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(2, $this->entries('events')[0]['attempts']);
        $this->assertSame('pending', $this->data()['paymentStatus']);
    }

    public function testForeignEventsCannotWriteOrderEvidence(): void
    {
        $before = $this->data();
        $raw = $this->event()->toArray();
        $object = OrderData::map(OrderData::map($raw['data'])['object']);
        $object['metadata'] = [
            ...$this->metadata(),
            PluginMetadata::ORDER_KEY => 'page://other',
        ];
        $raw['data'] = ['object' => $object];
        $stripeEvent = Event::constructFrom($raw);

        try {
            $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
            $this->fail('Foreign Event must be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_INCOMPATIBLE, $error->errorCode());
        }

        $this->assertSame($before, $this->data());
    }

    public function testObserverFailureCannotRollbackPaymentOrTurnTheStripeEventIntoAFailure(): void
    {
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.payment.succeeded' => function (): void {
                throw new RuntimeException('SECRET_CANARY');
            },
        ]]);
        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $data = $this->data();
        $this->assertSame('paid', $data['paymentStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame('failed', $this->entries('lifecycleDeliveries')[2]['status']);
        $this->assertStringNotContainsString('SECRET_CANARY', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testRuntimeAssemblyDoesNotRequireCurrentStorefrontSettings(): void
    {
        $this->kirby->extend(['options' => [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => 'sk_test_reconciliation'],
                'settings' => ['currency' => 'INVALID'],
                'products' => ['resolver' => 'INVALID'],
            ],
        ]]);
        $before = $this->data();
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler();
        $this->assertSame($before, $this->data());
    }

    public function testRepeatsAReadWhenAnotherWriterCommittedDuringRetrieval(): void
    {
        $paid = $this->record('complete', 'paid', 'succeeded');
        $stale = $this->record();
        $reads = 0;
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->method('retrieveForReconciliation')->willReturnCallback(function () use (&$reads, $paid, $stale): CheckoutSessionReconciliationRecord {
            $reads++;

            if ($reads === 1) {
                $this->reconciler($this->gateway($paid))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');

                return $stale;
            }

            return $paid;
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame(2, $reads);
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertCount(2, $this->deliveries());
        $this->assertSame('processed', $this->entries('events')[0]['status']);
    }

    public function testBrowserReturnDropsStaleInstructionsAfterConcurrentPayment(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $this->reconciler($this->gateway($this->record()))->reconcile($orderPageUuid, 'cs_current');
        $storedOrder = $this->orderPageStore->readOrder($orderPageUuid);
        $this->assertNotNull($storedOrder);

        // The return has loaded the pending Order, but the webhook commits before the return can write.
        $paid = $this->record('complete', 'paid', 'succeeded');
        $this->reconciler($this->gateway($paid))->reconcile($orderPageUuid, 'cs_current', $this->event('checkout.session.async_payment_succeeded'));
        $action = PaymentAction::fromArray([
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => ['reference' => '123456789'],
        ]);
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->exactly(2))->method('retrieveForReconciliation')->willReturn(
            $this->record(paymentIntentStatus: 'requires_action', action: $action),
            $paid,
        );
        $result = $this->reconciler($gateway)->reconcileReturn($storedOrder, 'cs_current');

        $this->assertSame(ReconciliationOutcome::NoChange, $result->outcome());
        $this->assertSame('paid', $result->storedOrderOrFail()->data['paymentStatus']);
        $this->assertNull($result->nextAction());
        $this->assertSame(['session.created', 'payment.pending', 'payment.succeeded'], $this->deliveredEventTypes());
    }

    public function testBrowserReturnIncludesPaymentRecordedDuringPendingDelivery(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $open = $this->record('open', 'unpaid', 'requires_payment_method', invoiceId: null);
        $this->reconciler($this->gateway($open))->reconcile($orderPageUuid, 'cs_current');
        $storedOrder = $this->orderPageStore->readOrder($orderPageUuid);
        $this->assertNotNull($storedOrder);

        // The payment settles while the pending notification is being delivered.
        $webhook = $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')));
        $event = $this->event('checkout.session.async_payment_succeeded');
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.payment.pending' => function () use ($webhook, $orderPageUuid, $event): void {
                $webhook->reconcile($orderPageUuid, 'cs_current', $event);
            },
        ]]);

        $result = $this->reconciler($this->gateway($this->record()))->reconcileReturn($storedOrder, 'cs_current');

        $this->assertSame(ReconciliationOutcome::Updated, $result->outcome());
        $this->assertSame('paid', $result->storedOrderOrFail()->data['paymentStatus']);
        $this->assertSame($this->data(), $result->storedOrderOrFail()->data);
    }

    public function testBrowserReturnRetrievesCurrentPaymentInstructionsAfterConcurrentCheckoutCompletion(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $open = $this->record('open', 'unpaid', 'requires_payment_method', invoiceId: null);
        $this->reconciler($this->gateway($open))->reconcile($orderPageUuid, 'cs_current');
        $storedOrder = $this->orderPageStore->readOrder($orderPageUuid);
        $this->assertNotNull($storedOrder);

        $action = PaymentAction::fromArray([
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => ['reference' => '123456789'],
        ]);
        $pending = $this->record(paymentIntentStatus: 'requires_action', action: $action);
        $this->reconciler($this->gateway($pending))->reconcile($orderPageUuid, 'cs_current', $this->event());
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->exactly(2))->method('retrieveForReconciliation')->willReturn($open, $pending);

        $result = $this->reconciler($gateway)->reconcileReturn($storedOrder, 'cs_current');

        $data = $this->data($result->orderPageOrFail());
        $this->assertSame('complete', $data['checkoutStatus']);
        $this->assertSame('pending', $data['paymentStatus']);
        $this->assertSame('123456789', $result->nextAction()?->details()['reference']);
        $this->assertSame('pi_current', $result->paymentIntentId());
        $this->assertSame(['session.created', 'payment.pending', 'payment.requiresAction'], $this->deliveredEventTypes());
        $this->assertSame(1, $this->entries('events')[0]['attempts']);
    }

    public function testBrowserReturnPreservesTheCurrentPaymentIntentOnAnOpenSessionAfterAConflict(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $open = $this->record('open', 'unpaid', 'requires_payment_method', invoiceId: null);
        $withoutPaymentIntent = new CheckoutSessionReconciliationRecord($open->session, $open->lineItems, null, null);
        $this->reconciler($this->gateway($withoutPaymentIntent))->reconcile($orderPageUuid, 'cs_current');
        $storedOrder = $this->orderPageStore->readOrder($orderPageUuid);
        $this->assertNotNull($storedOrder);
        $this->reconciler($this->gateway($open))->reconcile($orderPageUuid, 'cs_current');
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->exactly(2))->method('retrieveForReconciliation')->willReturn($withoutPaymentIntent, $open);

        $result = $this->reconciler($gateway)->reconcileReturn($storedOrder, 'cs_current');

        $data = $this->data($result->orderPageOrFail());
        $this->assertSame('open', $data['checkoutStatus']);
        $this->assertSame('pi_current', $data['stripePaymentIntentId']);
    }

    public function testConcurrentProcessorCompletingTheSameEventSuppressesLateNotifications(): void
    {
        $stripeEvent = $this->event();
        $action = PaymentAction::fromArray([
            'type' => 'future_action',
            'future_action' => ['reference' => 'example'],
        ]);
        $record = $this->record(action: $action);
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->once())->method('retrieveForReconciliation')->willReturnCallback(function () use ($stripeEvent, $record): CheckoutSessionReconciliationRecord {
            // Another request processes this same Event while the first request is still retrieving provider data.
            $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);

            return $record;
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(['session.created', 'payment.pending'], $this->deliveredEventTypes());
    }

    public function testEarlyActionCorrelationReadIsRefetchedAfterAConcurrentOrderChange(): void
    {
        $paid = $this->record(sessionStatus: 'complete', sessionPaymentStatus: 'paid', paymentIntentStatus: 'succeeded');
        $open = $this->record(sessionStatus: 'open');
        $reads = 0;
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->exactly(2))->method('retrieveForReconciliation')->willReturnCallback(function () use ($paid, $open, &$reads): CheckoutSessionReconciliationRecord {
            $reads++;

            if ($reads === 1) {
                $this->reconciler($this->gateway($paid))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');

                return $open;
            }

            return $paid;
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->actionEvent());

        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(['session.created', 'payment.succeeded'], $this->deliveredEventTypes());
    }

    public function testThreeConflictingReadsPreserveCompetingWritesAndLeaveTheEventRetryable(): void
    {
        $this->reconciler($this->gateway($this->record()))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $paid = $this->record(sessionStatus: 'complete', sessionPaymentStatus: 'paid', paymentIntentStatus: 'succeeded');
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $reads = 0;
        $gateway->expects($this->exactly(3))->method('retrieveForReconciliation')->willReturnCallback(function () use ($paid, &$reads): CheckoutSessionReconciliationRecord {
            $reads++;
            // Each competing Order change invalidates the Stripe read, independently of Event bookkeeping.
            $this->orderPageStore->update($this->orderCreationContext->pageUuid(), static fn(array $data): array => [
                ...$data,
                'stripeInvoiceId' => 'in_concurrent_' . $reads,
            ]);

            return $paid;
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);

        try {
            $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
            $this->fail('Reconciliation must stop after three reads if the Order keeps changing.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::RECONCILIATION_CONFLICT, $error->errorCode());
            $this->assertTrue($error->isRetryable());
        }

        $this->assertSame('pending', $this->data()['paymentStatus']);
        $this->assertSame('in_concurrent_3', $this->data()['stripeInvoiceId']);
        $this->assertSame('failed', $this->entries('events')[0]['status']);
        $this->assertSame(CheckoutErrorCode::RECONCILIATION_CONFLICT, $this->entries('events')[0]['errorCode']);
        $this->assertCount(2, $this->deliveries());

        $this->reconciler($this->gateway($paid))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertSame(2, $this->entries('events')[0]['attempts']);
    }

    public function testLateRetrievalFailureCannotReplaceAConcurrentProcessedEvent(): void
    {
        $stripeEvent = $this->event();
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->once())->method('retrieveForReconciliation')->willReturnCallback(function () use ($stripeEvent): never {
            $paid = $this->record(sessionStatus: 'complete', sessionPaymentStatus: 'paid', paymentIntentStatus: 'succeeded');
            $this->reconciler($this->gateway($paid))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);

            throw new CheckoutSessionGatewayException(
                new CheckoutSessionFailure(CheckoutSessionFailureType::Unavailable, true),
                new RuntimeException('SECRET_CANARY'),
            );
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);

        try {
            $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $stripeEvent);
            $this->fail('The failed caller still receives its retrieval error.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_UNAVAILABLE, $error->errorCode());
        }

        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertSame('processed', $this->entries('events')[0]['status']);
        $this->assertNull($this->entries('events')[0]['errorCode']);
        $this->assertSame(2, $this->entries('events')[0]['attempts']);
        $this->assertSame(['session.created', 'payment.succeeded'], $this->deliveredEventTypes());
        $this->assertStringNotContainsString('SECRET_CANARY', OrderData::json($this->data()));
    }

    public function testCurrentReadThenWebhookUsesOneTransitionAndNoInventedTrigger(): void
    {
        $checkoutSessionReconciler = $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')));
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertNull($this->deliveries()[1]->triggerType());
        $this->assertArrayNotHasKey('events', $this->data());
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertCount(2, $this->deliveries());
        $this->assertCount(1, $this->entries('events'));
    }

    #[DataProvider('incompleteOrderRecoveryOutcomes')]
    public function testKnownSessionReadEstablishesIncompleteRetentionEligibility(
        string $sessionStatus,
        string $sessionPaymentStatus,
        string $paymentIntentStatus,
        string $expectedPaymentStatus,
        bool $eligible,
    ): void {
        $open = $this->record('open', 'unpaid');
        $this->reconciler($this->gateway(new CheckoutSessionReconciliationRecord($open->session, $open->lineItems, null, null)))
            ->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $sessionId = OrderData::string($before['stripeCheckoutSessionId']);
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $eligibleAt = $this->createdAt->modify('+7 days');
        $this->assertFalse($this->orderPageStore->deleteEligible(orderPageUuid: $this->orderCreationContext->pageUuid(), policy: $policy, now: $eligibleAt));

        $gateway = $this->gateway($this->record($sessionStatus, $sessionPaymentStatus, $paymentIntentStatus));
        $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), $sessionId);
        $after = $this->data();

        $this->assertSame($sessionStatus, $after['checkoutStatus']);
        $this->assertSame($expectedPaymentStatus, $after['paymentStatus']);
        $this->assertSame($before['createdAt'], $after['createdAt']);
        $this->assertSame($before['checkoutAttempt'], $after['checkoutAttempt']);
        $this->assertArrayNotHasKey('events', $after);
        $this->assertSame([$sessionId], $gateway->reconciliationRetrievals);
        $this->assertSame([], $gateway->requests);
        $this->assertSame($eligible, $policy->isEligible($after, $eligibleAt));
        $this->assertSame($eligible, $this->orderPageStore->deleteEligible(orderPageUuid: $this->orderCreationContext->pageUuid(), policy: $policy, now: $eligibleAt));
        $this->assertSame($eligible, $this->orderPageStore->order($this->orderCreationContext->pageUuid()) === null);
    }

    /** @return iterable<string, array{string, string, string, string, bool}> */
    public static function incompleteOrderRecoveryOutcomes(): iterable
    {
        yield 'confirmed expiry' => ['expired', 'unpaid', 'canceled', 'unpaid', true];
        yield 'missed payment success' => ['complete', 'paid', 'succeeded', 'paid', false];
        yield 'completed payment still pending' => ['complete', 'unpaid', 'processing', 'pending', false];
    }

    public function testFailedKnownSessionRecoveryPreservesUnresolvedOrderAndDeletionProtection(): void
    {
        $open = $this->record('open', 'unpaid');
        $this->reconciler($this->gateway(new CheckoutSessionReconciliationRecord($open->session, $open->lineItems, null, null)))
            ->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $gateway = new FakeCheckoutSessionGateway();
        $gateway->retrievalFailure = new CheckoutSessionGatewayException(
            new CheckoutSessionFailure(CheckoutSessionFailureType::Unavailable, true),
            new RuntimeException('SECRET_CANARY'),
        );

        try {
            $this->reconciler($gateway)->reconcile($this->orderCreationContext->pageUuid(), OrderData::string($before['stripeCheckoutSessionId']));
            $this->fail('An unavailable provider cannot establish the Checkout outcome.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_UNAVAILABLE, $error->errorCode());
        }

        $this->assertSame($before, $this->data());
        $this->assertSame([], $gateway->requests);
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $this->assertFalse($this->orderPageStore->deleteEligible(orderPageUuid: $this->orderCreationContext->pageUuid(), policy: $policy, now: $this->createdAt->modify('+40 days')));
    }

    public function testDeletionHookDoesNotPredateExpiryObservedAfterHousekeepingStarted(): void
    {
        $deletedAt = null;
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.order.deleted' => function (LifecycleEvent $lifecycleEvent) use (&$deletedAt): void {
                $deletedAt = $lifecycleEvent->occurredAt();
            },
        ]]);
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $batchStartedAt = new DateTimeImmutable('-1 minute');
        $gateway = $this->gateway($this->record('expired', 'unpaid', 'canceled'));
        $this->reconciler($gateway)->reconcile($orderPageUuid, 'cs_current');
        $expiredAt = OrderData::date($this->data()['checkoutExpiredAt']);

        $this->assertTrue($this->orderPageStore->deleteEligible($orderPageUuid, $policy, $batchStartedAt));
        $this->assertInstanceOf(DateTimeImmutable::class, $deletedAt);
        $this->assertGreaterThanOrEqual($expiredAt, $deletedAt);
    }

    public function testRefreshingPaymentDetailsOnAStillOpenSessionDoesNotCountAsRecovery(): void
    {
        $open = $this->record('open', 'unpaid', 'requires_payment_method');
        $withoutPayment = new CheckoutSessionReconciliationRecord($open->session, $open->lineItems, null, null);
        $this->reconciler($this->gateway($withoutPayment))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $this->assertArrayNotHasKey('stripePaymentIntentId', $this->data());

        $checkoutSessionReconciler = $this->reconciler($this->gateway($open));
        $outcome = $this->housekeepingRunner($checkoutSessionReconciler)->run()->toArray();

        $this->assertSame('pi_current', $this->data()['stripePaymentIntentId']);
        $this->assertSame('open', $this->data()['checkoutStatus']);
        $this->assertSame(0, $outcome['recoveredOrders']);
    }

    #[DataProvider('invoiceIdsAtWebhookProcessing')]
    public function testConcurrentWebhookPaymentDefeatsAnExpiredRecoveryRead(?string $invoiceIdAtWebhookProcessing): void
    {
        $open = $this->record('open', 'unpaid', invoiceId: null);
        $this->reconciler($this->gateway(new CheckoutSessionReconciliationRecord($open->session, $open->lineItems, null, null)))
            ->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $webhookRecord = $this->record('complete', 'paid', 'succeeded', invoiceId: $invoiceIdAtWebhookProcessing);
        $expired = $this->record('expired', 'unpaid', 'canceled', invoiceId: null);
        $reads = 0;
        $gateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $gateway->expects($this->never())->method('create');
        $gateway->expects($this->exactly(2))->method('retrieveForReconciliation')->willReturnCallback(function () use ($webhookRecord, $expired, &$reads): CheckoutSessionReconciliationRecord {
            $reads++;

            if ($reads === 1) {
                $this->reconciler($this->gateway($webhookRecord))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current', $this->event());

                return $expired;
            }

            // After the webhook wins, the fresh read may add an invoice without changing Checkout status.
            return $this->record('complete', 'paid', 'succeeded', invoiceId: 'in_current');
        });
        $checkoutSessionReconciler = new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);
        $outcome = $this->housekeepingRunner($checkoutSessionReconciler)->run()->toArray();

        $this->assertSame(0, $outcome['failedOrders']);
        $this->assertSame('in_current', $this->data()['stripeInvoiceId']);
        $this->assertSame(0, $outcome['recoveredOrders']);
        $this->assertSame('complete', $this->data()['checkoutStatus']);
        $this->assertSame('paid', $this->data()['paymentStatus']);
        $this->assertCount(1, $this->entries('events'));
        $this->assertSame(1, $this->entries('events')[0]['attempts']);
        $this->assertSame(['session.created', 'payment.succeeded'], $this->deliveredEventTypes());
    }

    /** @return iterable<string, array{?string}> */
    public static function invoiceIdsAtWebhookProcessing(): iterable
    {
        yield 'webhook already saved the invoice' => ['in_current'];
        yield 'housekeeping adds only the invoice' => [null];
    }

    public function testHousekeepingRecoversTheSessionWithoutAcknowledgingTheFailedWebhook(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $stripeEvent = $this->event('checkout.session.expired');
        $gateway = $this->gateway($this->record('expired', 'unpaid', 'canceled'));
        $gateway->retrievalFailure = new CheckoutSessionGatewayException(
            new CheckoutSessionFailure(CheckoutSessionFailureType::Unavailable, true),
            new RuntimeException(),
        );
        $checkoutSessionReconciler = $this->reconciler($gateway);

        try {
            $checkoutSessionReconciler->reconcile($orderPageUuid, 'cs_current', $stripeEvent);
            $this->fail('Expected the webhook read to fail.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_UNAVAILABLE, $error->errorCode());
        }

        $events = $this->entries('events');
        $this->assertArrayNotHasKey('stripeCheckoutSessionId', $this->data());
        $gateway->retrievalFailure = null;
        $housekeepingRunner = $this->housekeepingRunner($checkoutSessionReconciler);

        $outcome = $housekeepingRunner->run()->toArray();
        $this->assertSame(1, $outcome['recoveredOrders']);
        $this->assertSame(0, $outcome['deletedOrders']);
        $this->assertSame('cs_current', $this->data()['stripeCheckoutSessionId']);
        $this->assertSame('expired', $this->data()['checkoutStatus']);
        $this->assertSame($events, $this->entries('events'));

        $checkoutSessionReconciler->reconcile($orderPageUuid, 'cs_current', $stripeEvent);
        $this->assertSame(1, $housekeepingRunner->run()->toArray()['deletedOrders']);
        $this->assertNull($this->orderPageStore->order($orderPageUuid));
    }

    public function testPaymentRecordedAfterEligibilityCheckPreventsDeletion(): void
    {
        $orderPageUuid = $this->orderCreationContext->pageUuid();
        $checkedAt = $this->createdAt->modify('+7 days');
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $this->assertTrue($policy->isEligible($this->data(), $checkedAt));

        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))
            ->reconcile($orderPageUuid, 'cs_current', $this->event());

        $this->assertFalse($this->orderPageStore->deleteEligible($orderPageUuid, $policy, $checkedAt));
        $this->assertSame('paid', $this->data()['paymentStatus']);
    }

    public function testManualOpenCheckoutWithoutPaymentIntentMakesNoFinancialReads(): void
    {
        $record = $this->record('open', 'unpaid');
        $gateway = $this->gateway(new CheckoutSessionReconciliationRecord($record->session, $record->lineItems, null, null));
        $checkoutSessionReconciler = $this->reconciler($gateway);
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        // No financial retriever is supplied: absence of a PaymentIntent requires no list operation.
        $result = $checkoutSessionReconciler->syncOrder($this->orderCreationContext->pageUuid());
        $this->assertSame(ReconciliationOutcome::NoChange, $result->outcome());
        $this->assertSame($before, $this->data());
        $this->assertArrayNotHasKey('stripePaymentIntentId', $before);
        $this->assertArrayNotHasKey('events', $before);
    }

    public function testManualActionOnlyDeliveryCountsAsAnUpdateAndIsDeduplicated(): void
    {
        $checkoutSessionReconciler = $this->reconciler($this->gateway($this->record('open', 'unpaid', 'requires_action')));
        $checkoutSessionReconciler->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $action = PaymentAction::fromArray([
            'type' => 'future_action',
            'future_action' => ['instruction' => 'Follow provider instructions'],
        ]);
        $checkoutSessionReconciler = new CheckoutSessionReconciler(
            orderPageStore: $this->orderPageStore,
            checkoutSessionRetriever: new CheckoutSessionRetriever($this->gateway($this->record('open', 'unpaid', 'requires_action', $action))),
            credentialMode: CredentialMode::Test,
            refundRetriever: new RefundRetriever($this->createMock(RefundGatewayInterface::class)),
            disputeRetriever: new DisputeRetriever($this->createMock(DisputeGatewayInterface::class)),
        );
        $this->assertSame(ReconciliationOutcome::Updated, $checkoutSessionReconciler->syncOrder($this->orderCreationContext->pageUuid())->outcome());
        $after = $this->data();
        $this->assertSame($before['updatedAt'], $after['updatedAt']);
        $this->assertSame($before['payment'], $after['payment']);
        $this->assertArrayNotHasKey('events', $after);
        $this->assertCount(2, $this->deliveries());
        $this->assertSame(ReconciliationOutcome::NoChange, $checkoutSessionReconciler->syncOrder($this->orderCreationContext->pageUuid())->outcome());
        $this->assertSame($after, $this->data());
    }

    public function testManualStaleReadWithoutEstablishedPaymentCannotEraseFinancialFacts(): void
    {
        $this->reconciler($this->gateway($this->record('complete', 'paid', 'succeeded')))->reconcile($this->orderCreationContext->pageUuid(), 'cs_current');
        $before = $this->data();
        $record = $this->record('open', 'unpaid');
        $checkoutSessionReconciler = $this->reconciler($this->gateway(new CheckoutSessionReconciliationRecord($record->session, $record->lineItems, null, null)));
        $result = $checkoutSessionReconciler->syncOrder($this->orderCreationContext->pageUuid());
        $this->assertSame(CheckoutErrorCode::SESSION_INCOMPATIBLE, $result->errorCode());
        $this->assertSame($before, $this->data());
    }

    public function testCompletedFreeCheckoutHasNoInventedPaymentIntent(): void
    {
        // The saved purchase itself must be free, not just a contradictory zero returned by Stripe.
        $line = OrderFixture::lineItemData();
        $line['requiresShipping'] = false;
        $line['price'] = '0';
        $line['subtotal'] = '0';
        $line['providerAmounts'] = [
            'price' => 0,
            'subtotal' => 0,
        ];
        $freeOrder = new OrderCreationContext(
            uuid: 'reconciliationfree',
            orderNumber: 'ORD-FREE',
            checkoutSource: $this->orderCreationContext->checkoutSource(),
            cartRevision: 'revision',
            userUuid: null,
            languageCode: null,
            uiMode: $this->orderCreationContext->uiMode(),
            currency: 'EUR',
            lineItems: [InitiatingLineItemSnapshot::fromArray($line)],
        );
        $parameters = $this->sessionRequest->parameters();
        $metadata = [
            ...$this->metadata(),
            PluginMetadata::ORDER_KEY => $freeOrder->pageUuid(),
        ];
        $parameters = [
            ...$parameters,
            'client_reference_id' => $freeOrder->pageUuid(),
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'line_items' => [[
                'quantity' => 2,
                'metadata' => [
                    ...$metadata,
                    PluginMetadata::LINE_KEY => 'line_0',
                ],
            ]],
        ];
        $sessionRequest = new SessionRequest($parameters);
        $this->orderPageStore->create($freeOrder, CheckoutAttemptFactory::create($freeOrder, $this->createdAt, sessionRequest: $sessionRequest), $this->createdAt);
        $record = $this->record('complete', 'no_payment_required');
        $session = $record->session;
        $freeSession = new CheckoutSessionRecord(
            id: 'cs_current',
            createdAt: $session->createdAt,
            expiresAt: $session->expiresAt,
            status: 'complete',
            paymentStatus: 'no_payment_required',
            liveMode: false,
            mode: 'payment',
            uiMode: $session->uiMode,
            currency: 'eur',
            clientReferenceId: $freeOrder->pageUuid(),
            integrationIdentifier: $session->integrationIdentifier,
            metadata: $metadata,
            requestId: null,
            url: null,
            clientSecret: null,
            orderSnapshotSource: $session->orderSnapshotSource,
            shippingOptions: [],
            amountSubtotal: 0,
            amountTotal: 0,
        );
        $lines = $record->lineItems;
        $lines[0]['metadata'] = [
            ...$metadata,
            PluginMetadata::LINE_KEY => 'line_0',
        ];
        $lines[0]['price'] = array_replace(OrderData::map($lines[0]['price']), ['unit_amount' => 0]);
        $lines[0]['amount_subtotal'] = 0;
        $lines[0]['amount_total'] = 0;
        $checkoutSessionReconciler = $this->reconciler($this->gateway(new CheckoutSessionReconciliationRecord($freeSession, $lines, null, null)));
        $orderPage = $checkoutSessionReconciler->reconcile($freeOrder->pageUuid(), 'cs_current');
        $data = $this->data($orderPage);
        $this->assertSame('no_payment_required', $data['paymentStatus']);
        $this->assertSame('0', $data['total']);
        $this->assertNull(Payment::fromArray(OrderData::map($data['payment']))->stripePaymentIntentId());
        $this->assertNull(Payment::fromArray(OrderData::map($data['payment']))->amount());

        $storedOrder = $this->orderPageStore->readOrder($freeOrder->pageUuid());
        $this->assertNotNull($storedOrder);
        $gateway = new FakeCheckoutSessionGateway();
        $result = $this->reconciler($gateway)->reconcileReturn($storedOrder, 'cs_current');
        $this->assertSame('no_payment_required', $this->data($result->orderPageOrFail())['paymentStatus']);
        $this->assertSame([], $gateway->reconciliationRetrievals);

        $this->assertSame(ReconciliationOutcome::NoChange, $checkoutSessionReconciler->syncOrder($freeOrder->pageUuid())->outcome());
        $this->assertSame($data, $this->data($this->orderPageStore->order($freeOrder->pageUuid())));
    }

    /** @return array<string, mixed> */
    private function data(?OrderPage $orderPage = null): array
    {
        return $this->orderPageStore->data($orderPage ?? $this->orderPageStore->order($this->orderCreationContext->pageUuid()) ?? $this->fail('Order is missing.'));
    }

    /** @return list<array<string, mixed>> */
    private function entries(string $field): array
    {
        /** @var list<array<string, mixed>> $entries */
        $entries = $this->data()[$field] ?? [];

        return $entries;
    }

    /** @return list<LifecycleEvent> */
    private function deliveries(): array
    {
        return $this->delivered;
    }

    /** @return list<string> */
    private function deliveredEventTypes(): array
    {
        return array_map(static fn(LifecycleEvent $lifecycleEvent): string => $lifecycleEvent->type()->value, $this->deliveries());
    }

    private function housekeepingRunner(CheckoutSessionReconciler $checkoutSessionReconciler): HousekeepingRunner
    {
        return new HousekeepingRunner(
            kirby: $this->kirby,
            orderPageStore: $this->orderPageStore,
            orderReferenceSelector: new OrderReferenceSelector($this->orderPageStore),
            housekeepingStateStore: new HousekeepingStateStore($this->kirby),
            retentionPolicy: new RetentionPolicy((new ConfigurationResolver())->settings([])),
            checkoutSessionReconcilerFactory: static fn(): CheckoutSessionReconciler => $checkoutSessionReconciler,
            batchSize: 1,
        );
    }

    private function reconciler(CheckoutSessionGatewayInterface $gateway): CheckoutSessionReconciler
    {
        return new CheckoutSessionReconciler($this->orderPageStore, new CheckoutSessionRetriever($gateway), CredentialMode::Test);
    }

    private function gateway(CheckoutSessionReconciliationRecord $record): FakeCheckoutSessionGateway
    {
        return new FakeCheckoutSessionGateway(reconciliationResults: ['cs_current' => $record]);
    }

    private function event(string $type = 'checkout.session.completed', string $id = 'evt_first'): Event
    {
        return Event::constructFrom([
            'id' => $id,
            'object' => 'event',
            'type' => $type,
            'livemode' => false,
            'created' => $this->createdAt->getTimestamp() + 60,
            'data' => ['object' => [
                'id' => 'cs_current',
                'object' => 'checkout.session',
                'livemode' => false,
                'metadata' => $this->metadata(),
                'client_reference_id' => $this->orderCreationContext->pageUuid(),
            ]],
        ]);
    }

    private function actionEvent(): Event
    {
        $stripeEventData = $this->event('payment_intent.requires_action', 'evt_action')->toArray();
        $object = [
            'id' => 'pi_current',
            'object' => 'payment_intent',
            'status' => 'requires_action',
            'livemode' => false,
            'currency' => 'eur',
            'metadata' => $this->metadata(),
            'client_secret' => 'SECRET_CANARY',
            'next_action' => [
                'type' => 'multibanco_display_details',
                'multibanco_display_details' => [
                    'entity' => '12345',
                    'reference' => '123456789',
                    'expires_at' => $this->createdAt->getTimestamp() + 86400,
                    'hosted_voucher_url' => 'https://payments.stripe.com/test/voucher',
                ],
            ],
        ];

        $stripeEventData['data'] = ['object' => $object];

        return Event::constructFrom($stripeEventData);
    }

    /** @return array<string, string> */
    private function metadata(): array
    {
        return [
            PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
            PluginMetadata::ORDER_KEY => $this->orderCreationContext->pageUuid(),
        ];
    }

    /** @param array<string, mixed> $orderSnapshotSource */
    private function record(
        string $sessionStatus = 'complete',
        string $sessionPaymentStatus = 'unpaid',
        string $paymentIntentStatus = 'processing',
        ?PaymentAction $action = null,
        array $orderSnapshotSource = [],
        ?string $invoiceId = 'in_current',
    ): CheckoutSessionReconciliationRecord {
        $payment = [
            'id' => 'pi_current',
            'object' => 'payment_intent',
            'created' => $this->createdAt->getTimestamp(),
            'livemode' => false,
            'metadata' => $this->metadata(),
            'currency' => 'eur',
            'amount' => 3200,
            'amount_received' => $sessionPaymentStatus === 'paid' ? 3200 : 0,
            'capture_method' => 'automatic',
            'status' => $paymentIntentStatus,
            'payment_method' => [
                'id' => 'pm_current',
                'object' => 'payment_method',
                'type' => 'future_method',
            ],
            'latest_charge' => null,
        ];
        $orderSnapshotSource = [
            'automatic_tax' => ['enabled' => false],
            'total_details' => [
                'amount_discount' => 0,
                'amount_shipping' => 0,
                'amount_tax' => 0,
                'breakdown' => ['discounts' => []],
            ],
            'custom_fields' => [],
            ...$orderSnapshotSource,
        ];
        $session = new CheckoutSessionRecord(
            id: 'cs_current',
            createdAt: $this->createdAt->getTimestamp(),
            expiresAt: $this->createdAt->getTimestamp() + 86400,
            status: $sessionStatus,
            paymentStatus: $sessionPaymentStatus,
            liveMode: false,
            mode: 'payment',
            uiMode: 'hosted_page',
            currency: 'eur',
            clientReferenceId: $this->orderCreationContext->pageUuid(),
            integrationIdentifier: 'kirby_stripe_checkout_abcdefgh',
            metadata: $this->metadata(),
            requestId: 'req_read',
            url: null,
            clientSecret: null,
            orderSnapshotSource: $orderSnapshotSource,
            shippingOptions: [],
            amountSubtotal: 3200,
            amountTotal: 3200,
            invoiceId: $invoiceId,
        );
        $line = [
            'id' => 'li_first',
            'object' => 'item',
            'metadata' => [
                ...$this->metadata(),
                PluginMetadata::LINE_KEY => 'line_0',
            ],
            'quantity' => 2,
            'currency' => 'eur',
            'description' => 'T-shirt',
            'amount_subtotal' => 3200,
            'amount_discount' => 0,
            'amount_tax' => 0,
            'amount_total' => 3200,
            'price' => [
                'id' => 'price_current',
                'object' => 'price',
                'currency' => 'eur',
                'unit_amount' => 1600,
                'product' => 'prod_current',
                'billing_scheme' => 'per_unit',
                'type' => 'one_time',
            ],
            'discounts' => [],
            'taxes' => [],
        ];

        return new CheckoutSessionReconciliationRecord($session, [$line], $payment, $action);
    }
}
