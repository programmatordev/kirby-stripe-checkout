<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\Data\Yaml;
use Kirby\Filesystem\Dir;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionReconciler;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunner;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\OrderReferenceSelector;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\WebhookCheckoutClient;
use Stripe\ApiRequestor;

final class HousekeepingRunnerTest extends KirbyTestCase
{
    public function testProcessesOneSelectedBatchAndContinuesWithTheNextOrder(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $createdAt = new DateTimeImmutable('2026-09-01T00:00:00Z');
        $first = $this->createOrder($orderPageStore, 'order-alpha', $createdAt);
        $second = $this->createOrder($orderPageStore, 'order-bravo', $createdAt);
        $attemptedAt = new DateTimeImmutable();
        $this->expireDeliveryPayload($orderPageStore, $first, $attemptedAt);
        $this->expireDeliveryPayload($orderPageStore, $second, $attemptedAt);
        $checkoutSessionGateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $checkoutSessionGateway->expects($this->never())->method('retrieveForReconciliation');
        $runner = $this->runner(
            orderPageStore: $orderPageStore,
            checkoutSessionGateway: $checkoutSessionGateway,
            batchSize: 1,
            settings: ['cleanupIncompleteOrders' => false],
        );

        $firstOutcome = $runner->run()->toArray();
        $this->assertSame(1, $firstOutcome['selectedOrders']);
        $this->assertSame(1, $firstOutcome['prunedDeliveries']);
        $this->assertSame('page://order-alpha', (new HousekeepingStateStore($this->kirby))->read()->continueAfterPageUuid());
        $this->assertNotNull($this->delivery($orderPageStore, $orderPageStore->requirePage($first->id()))['payloadPrunedAt']);
        $this->assertNull($this->delivery($orderPageStore, $orderPageStore->requirePage($second->id()))['payloadPrunedAt']);

        $secondOutcome = $runner->run()->toArray();
        $this->assertSame(1, $secondOutcome['selectedOrders']);
        $this->assertSame(1, $secondOutcome['prunedDeliveries']);
        $this->assertNull((new HousekeepingStateStore($this->kirby))->read()->continueAfterPageUuid());
        $this->assertNotNull($this->delivery($orderPageStore, $orderPageStore->requirePage($second->id()))['payloadPrunedAt']);
    }

    public function testBootAfterSettingsLossPreservesOrdersAndStillPrunesByStoredDeadline(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $this->createOrder($orderPageStore, 'order-alpha', new DateTimeImmutable('-8 days'));
        $this->expireDeliveryPayload($orderPageStore, $orderPage, new DateTimeImmutable());
        $settingsPage = (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'cleanupIncompleteOrders' => false,
        ]);
        $this->assertTrue(Dir::remove($settingsPage->root()));

        $kirby = $this->kirby->clone();
        $outcome = (new RuntimeFactory($kirby))->housekeepingRunner()->run()->toArray();

        $this->assertSame('partial_failure', $outcome['status']);
        $this->assertSame(HousekeepingErrorCode::SETTINGS_UNAVAILABLE, $outcome['errorCode']);
        $this->assertSame(0, $outcome['failedOrders']);
        $this->assertSame(0, $outcome['deletedOrders']);
        $this->assertSame(1, $outcome['prunedDeliveries']);
        $this->assertNull((new StripeCheckoutPageStore($kirby))->page());

        $orderPageStore = new OrderPageStore($kirby);
        $this->assertNotNull($this->delivery($orderPageStore, $orderPageStore->requirePage($orderPage->id()))['payloadPrunedAt']);
    }

    public function testInvalidSettingsStillAllowPruningByTheOriginalDeadline(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $this->createOrder($orderPageStore, 'order-alpha', new DateTimeImmutable('-8 days'));
        $this->expireDeliveryPayload($orderPageStore, $orderPage, new DateTimeImmutable());
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.settings.currency' => 'INVALID',
            'programmatordev.stripe-checkout.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 0,
        ]]);

        $outcome = (new RuntimeFactory($kirby))->housekeepingRunner()->run()->toArray();

        $this->assertSame(HousekeepingErrorCode::SETTINGS_UNAVAILABLE, $outcome['errorCode']);
        $this->assertSame(0, $outcome['failedOrders']);
        $this->assertSame(0, $outcome['deletedOrders']);
        $this->assertSame(1, $outcome['prunedDeliveries']);
        $this->assertNotNull($this->delivery($orderPageStore, $orderPageStore->requirePage($orderPage->id()))['payloadPrunedAt']);
    }

    /** @return iterable<string, array{?string, int}> */
    public static function unavailableRecovery(): iterable
    {
        yield 'missing server key' => [null, 0];
        yield 'malformed server key' => ['sk_test_one two', 0];
        yield 'failed Stripe read' => ['sk_test_housekeeping', 1];
    }

    #[DataProvider('unavailableRecovery')]
    public function testUnavailableRecoveryAllowsPruningAndIndependentDeletion(?string $secretKey, int $expectedReads): void
    {
        $this->kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.stripe.secretKey' => $secretKey,
        ]]);
        $orderPageStore = new OrderPageStore($this->kirby);
        $createdAt = new DateTimeImmutable('-8 days');
        $orderPage = $this->createOrder($orderPageStore, 'order-alpha', $createdAt);
        $this->expireDeliveryPayload($orderPageStore, $orderPage, new DateTimeImmutable());
        $this->createOrder($orderPageStore, 'order-bravo', $createdAt);
        $orderPageStore->update('page://order-alpha', static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'checkoutOpenedAt' => $data['createdAt'],
            'stripeCheckoutSessionId' => 'cs_webhook',
            'stripeShippingRateIds' => [],
        ]);
        $orderPageStore->update('page://order-bravo', static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'expired',
            'checkoutExpiredAt' => $data['createdAt'],
            'stripeCheckoutSessionId' => 'opaque-session',
            'stripeShippingRateIds' => [],
        ]);
        $webhookCheckoutClient = new WebhookCheckoutClient('page://order-alpha', $createdAt->getTimestamp());
        $webhookCheckoutClient->httpStatus = 503;
        ApiRequestor::setHttpClient($webhookCheckoutClient);

        $housekeepingRunOutcome = (new RuntimeFactory($this->kirby))->housekeepingRunner()->run();

        $this->assertCount($expectedReads, $webhookCheckoutClient->requests);
        $this->assertSame(HousekeepingRunStatus::PartialFailure, $housekeepingRunOutcome->status());
        $outcomeData = $housekeepingRunOutcome->toArray();
        $this->assertSame('partial_failure', $outcomeData['status']);
        $this->assertSame(2, $outcomeData['selectedOrders']);
        $this->assertSame(2, $outcomeData['processedOrders']);
        $this->assertSame(1, $outcomeData['prunedDeliveries']);
        $this->assertSame(1, $outcomeData['deletedOrders']);
        $this->assertSame(0, $outcomeData['recoveredOrders']);
        $this->assertSame(1, $outcomeData['failedOrders']);
        $this->assertSame(HousekeepingErrorCode::PARTIAL_FAILURE, $outcomeData['errorCode']);
        $this->assertSame('open', $orderPageStore->orderData('page://order-alpha')['checkoutStatus'] ?? null);
        $this->assertNotNull($this->delivery($orderPageStore, $orderPageStore->requirePage($orderPage->id()))['payloadPrunedAt']);
        $this->assertNull($orderPageStore->order('page://order-bravo'));
        $this->assertStringNotContainsString('PRIVATE_PROVIDER_CANARY', OrderData::json((new HousekeepingStateStore($this->kirby))->read()->toArray()));
    }

    public function testDeletesAnAbandonedCreationWithoutContactingStripe(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $this->createOrder($orderPageStore, 'order-alpha', new DateTimeImmutable('-8 days'));
        $checkoutSessionGateway = $this->createMock(CheckoutSessionGatewayInterface::class);
        $checkoutSessionGateway->expects($this->never())->method($this->anything());

        $outcome = $this->runner($orderPageStore, $checkoutSessionGateway)->run()->toArray();

        $this->assertSame(1, $outcome['deletedOrders']);
        $this->assertSame(0, $outcome['recoveredOrders']);
        $this->assertNull($orderPageStore->order('page://order-alpha'));
    }

    /** @param array<string, mixed> $settings */
    private function runner(
        OrderPageStore $orderPageStore,
        CheckoutSessionGatewayInterface&MockObject $checkoutSessionGateway,
        int $batchSize = 25,
        array $settings = [],
    ): HousekeepingRunner {
        $resolvedSettings = (new ConfigurationResolver())->settings([
            'programmatordev.stripe-checkout' => ['settings' => $settings],
        ]);
        $retentionPolicy = new RetentionPolicy($resolvedSettings);
        $checkoutSessionReconciler = new CheckoutSessionReconciler(
            orderPageStore: $orderPageStore,
            checkoutSessionRetriever: new CheckoutSessionRetriever($checkoutSessionGateway),
            credentialMode: CredentialMode::Test,
        );

        return new HousekeepingRunner(
            kirby: $this->kirby,
            orderPageStore: $orderPageStore,
            orderReferenceSelector: new OrderReferenceSelector($orderPageStore),
            housekeepingStateStore: new HousekeepingStateStore($this->kirby),
            retentionPolicy: $retentionPolicy,
            checkoutSessionReconcilerFactory: static fn(): CheckoutSessionReconciler => $checkoutSessionReconciler,
            batchSize: $batchSize,
        );
    }

    private function createOrder(OrderPageStore $orderPageStore, string $orderUuid, DateTimeImmutable $createdAt): OrderPage
    {
        $orderCreationContext = new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: strtoupper($orderUuid),
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: 'en',
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [OrderFixture::lineItem()],
        );

        return $orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: 'guest-' . $orderUuid,
            ),
            createdAt: $createdAt,
        );
    }

    /** @return array<string, mixed> */
    private function delivery(OrderPageStore $orderPageStore, OrderPage $orderPage): array
    {
        return OrderData::map(OrderData::list($orderPageStore->data($orderPage)['lifecycleDeliveries'])[0] ?? null);
    }

    private function expireDeliveryPayload(OrderPageStore $orderPageStore, OrderPage $orderPage, DateTimeImmutable $now): void
    {
        $data = $orderPageStore->data($orderPage);
        $deliveries = OrderData::list($data['lifecycleDeliveries']);
        $delivery = OrderData::map($deliveries[0] ?? null);
        // Seed an already-expired persisted delivery without making the test wait for its retention period.
        $delivery['createdAt'] = OrderData::timestamp($now->modify('-2 days'));
        $delivery['expiresAt'] = OrderData::timestamp($now->modify('-1 day'));
        $delivery['lastAttemptAt'] = OrderData::timestamp($now->modify('-36 hours'));
        $deliveries[0] = $delivery;
        $orderPage->version('latest')->update([
            'lifecycleDeliveries' => Yaml::encode($deliveries),
        ], 'default');
        $orderPageStore->data($orderPageStore->requirePage($orderPage->id()));
    }
}
