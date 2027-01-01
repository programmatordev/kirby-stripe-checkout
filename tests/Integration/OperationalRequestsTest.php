<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\Cms\Page;
use Kirby\Data\Yaml;
use Kirby\Exception\Exception as KirbyException;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Http\Response;
use Kirby\Panel\Ui\Button\ViewButton;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticStatus;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunLock;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderHookDispatcher;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPage;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Panel\OperationalRequests;
use ProgrammatorDev\StripeCheckout\Panel\StripeCheckoutArea;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceCatalogueErrorCode;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogueErrorCode;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\DiagnosticsClient;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\WebhookCheckoutClient;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Util\ApiVersion;

/**
 * @phpstan-type RetryPicker array{
 *     component: string,
 *     props: array{items: list<array{id: string, text: string, info: string}>, multiple: bool, value: list<string>, help: string}
 * }
 */
final class OperationalRequestsTest extends KirbyTestCase
{
    private const DELETION_PATTERN = 'stripe-checkout/orders/(:any)';
    private const DIAGNOSTICS_PATH = 'stripe-checkout/diagnostics/run';
    private const HOUSEKEEPING_PATH = 'stripe-checkout/housekeeping/run';
    private const ORDER_ID = 'abc123def456ghi7';
    private const ORDER_PAGE_UUID = 'page://' . self::ORDER_ID;
    private const ORDER_PATH = 'stripe-checkout/orders/' . self::ORDER_ID;
    private const PRICE_REFRESH_PATH = 'stripe-checkout/diagnostics/prices/refresh';
    private const RETRY_PATTERN = 'stripe-checkout/orders/(:any)/deliveries/(:any)/retry';
    private const SYNC_PATTERN = 'stripe-checkout/orders/(:any)/sync';
    private const SYNC_PATH = self::ORDER_PATH . '/sync';
    private const TAX_CODE_REFRESH_PATH = 'stripe-checkout/diagnostics/tax-codes/refresh';

    public function testOperationalRequestsAreRegisteredWithResourceOrientedPaths(): void
    {
        /** @var array{requests: list<array<string, mixed>>} $area */
        $area = $this->kirby->load()->areas()['stripe-checkout'];
        $requests = $area['requests'];

        $this->assertSame([
            ['pattern' => self::SYNC_PATTERN, 'method' => 'POST'],
            ['pattern' => self::RETRY_PATTERN, 'method' => 'POST'],
            ['pattern' => self::DELETION_PATTERN, 'method' => 'DELETE'],
            ['pattern' => self::DIAGNOSTICS_PATH, 'method' => 'POST'],
            ['pattern' => self::PRICE_REFRESH_PATH, 'method' => 'POST'],
            ['pattern' => self::TAX_CODE_REFRESH_PATH, 'method' => 'POST'],
            ['pattern' => self::HOUSEKEEPING_PATH, 'method' => 'POST'],
        ], array_map(static fn(array $request): array => [
            'pattern' => $request['pattern'],
            'method' => $request['method'],
        ], $requests));
    }

    public function testOrderSyncRequiresReadAndReconcilePermissions(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => false,
        ]);

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testOrderSyncDialogUsesKirbysNativeConfirmation(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ], 'GET');
        $this->createOpenOrder(new DateTimeImmutable());

        $response = $this->panelRequest('dialogs/' . self::SYNC_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{component: string, props: array{size: string, text: string, submitButton: array{icon: string, text: string}}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $dialog = $body['dialog'];
        $this->assertSame('k-text-dialog', $dialog['component']);
        $this->assertSame('medium', $dialog['props']['size']);
        $this->assertSame('refresh', $dialog['props']['submitButton']['icon']);
        $this->assertSame('Sync with Stripe', $dialog['props']['submitButton']['text']);
        $this->assertSame(
            'Retrieve the latest Checkout, payment, refund and dispute information from Stripe? Changes may trigger connected store workflows.',
            $dialog['props']['text'],
        );

        $sync = $this->orderButtons()['Sync with Stripe'];
        $this->assertFalse($sync['disabled']);
        $this->assertSame(self::SYNC_PATH, $sync['dialog']);
    }

    public function testOrderSyncDialogRequiresReconcilePermissionBeforeConfirmation(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => false,
        ], 'GET');

        $response = $this->panelRequest('dialogs/' . self::SYNC_PATH);

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testOrderSyncDialogRejectsAnOrderWithoutACheckoutSession(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ], 'GET');
        $this->createOrder(new DateTimeImmutable());

        $response = $this->panelRequest('dialogs/' . self::SYNC_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        /** @var array{message: string} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(
            'This order has no Stripe Checkout Session to sync.',
            $body['message'],
        );
    }

    public function testFailedLifecycleDeliveryExposesKirbysNativeRetryDialog(): void
    {
        $deliveryId = $this->prepareRetryDialog();
        $lastAttemptAt = new DateTimeImmutable('+1 hour');
        (new OrderHookDispatcher($this->kirby))->retryFailed(self::ORDER_PAGE_UUID, $deliveryId, $lastAttemptAt);

        $dialog = $this->retryPicker();
        $this->assertSame('k-model-picker-dialog', $dialog['component']);
        $this->assertFalse($dialog['props']['multiple']);
        $this->assertSame([$deliveryId], $dialog['props']['value']);
        $this->assertSame([[
            'id' => $deliveryId,
            'text' => 'session.created (' . $lastAttemptAt->format('d M Y H:i:s') . ')',
            'info' => $deliveryId,
        ]], $dialog['props']['items']);
        $this->assertSame(
            'Retrying a hook delivery runs its Kirby listeners again. Listeners that succeeded before another listener failed may run again. Connected workflows must deduplicate with the delivery ID.',
            $dialog['props']['help'],
        );
    }

    public function testLifecycleRetryDialogRequiresRetryPermissionBeforeLoadingDeliveries(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'lifecycle.retry' => false,
        ], 'GET');

        $response = $this->panelRequest('dialogs/stripe-checkout/orders/' . self::ORDER_ID . '/deliveries/retry');

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testLifecycleRetryDialogRequiresExactlyOneSelectionAndRetriesOnlyThatDelivery(): void
    {
        $calls = 0;
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'lifecycle.retry' => true,
            ],
            method: 'GET',
            hooks: [
                'programmatordev.stripe-checkout.session.created' => function () use (&$calls): void {
                    if (++$calls <= 2) {
                        throw new RuntimeException('Intentional listener failure');
                    }
                },
            ],
        );
        $firstId = $this->createOrderWithFailedDelivery();
        (new OrderPageStore($this->kirby))->update(
            orderPageUuid: self::ORDER_PAGE_UUID,
            reduce: static fn(array $data): array => $data,
            notifications: [new LifecycleNotification(LifecycleEventType::SessionCreated)],
        );

        $dialog = $this->retryPicker();
        $this->assertSame([], $dialog['props']['value']);
        $ids = array_column($dialog['props']['items'], 'id');
        $this->assertCount(2, $ids);
        $this->assertSame($firstId, $ids[0]);

        $empty = $this->submitRetryPicker([]);
        $this->assertSame(400, $empty->code());
        /** @var array{message: string} $error */
        $error = json_decode($empty->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Select a failed hook delivery', $error['message']);
        $this->assertSame(400, $this->submitRetryPicker($ids)->code());
        $this->assertSame(2, $calls);

        $response = $this->submitRetryPicker([$ids[1]]);
        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{message: string}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('The lifecycle hook was delivered.', $body['dialog']['message']);

        $dialog = $this->retryPicker();
        $this->assertSame([$firstId], $dialog['props']['value']);
    }

    public function testLifecycleRetryDialogDistinguishesRetryableAndTerminalFailures(): void
    {
        $deliveryId = $this->prepareRetryDialog();

        $response = $this->submitRetryPicker([$deliveryId]);
        $this->assertSame(503, $response->code());
        /** @var array{message: string} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('The lifecycle hook failed again. Review the listener before retrying.', $body['message']);

        $response = $this->submitRetryPicker(['missing-delivery']);
        $this->assertSame(409, $response->code());
        /** @var array{message: string} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('This lifecycle hook delivery can no longer be retried.', $body['message']);
    }

    public function testEligibleOrderExposesKirbysNativeDeletionDialog(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ], 'GET');
        $this->createDeletableOrder();

        $response = $this->panelRequest('dialogs/stripe-checkout/orders/' . self::ORDER_ID . '/delete');

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{component: string, props: array{text: string}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $dialog = $body['dialog'];
        $this->assertSame('k-remove-dialog', $dialog['component']);
        $this->assertSame(
            'Permanently delete this order from Kirby? This cannot be undone and does not cancel or refund anything in Stripe.',
            $dialog['props']['text'],
        );
    }

    public function testOrderDeletionDialogRequiresDeletePermissionBeforeLoadingOrder(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => false,
        ], 'GET');

        $response = $this->panelRequest('dialogs/stripe-checkout/orders/' . self::ORDER_ID . '/delete');

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testOrderDeletionDialogDeletesAndRedirectsToTheOrdersIndex(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ]);
        $this->createDeletableOrder();

        $response = $this->panelRequest('dialogs/' . self::ORDER_PATH . '/delete');

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{event: string, message: string, redirect: string}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $dialog = $body['dialog'];
        $this->assertSame('page.delete', $dialog['event']);
        $this->assertSame('The order was deleted.', $dialog['message']);
        $this->assertSame('/stripe-checkout?tab=orders', $dialog['redirect']);
        $this->assertNull((new OrderPageStore($this->kirby))->order(self::ORDER_PAGE_UUID));
    }

    public function testDeletionDialogRequiresAreaAccessEvenWithOrderPermissions(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ], hasAreaAccess: false);
        $this->createDeletableOrder();

        $response = $this->panelRequest('dialogs/' . self::ORDER_PATH . '/delete');

        $this->assertSame(403, $response->code(), $response->body());
        $this->assertNotNull((new OrderPageStore($this->kirby))->order(self::ORDER_PAGE_UUID));
    }

    public function testOrderDeletionDialogDistinguishesRetryableAndTerminalFailures(): void
    {
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'orders.delete' => true,
            ],
            hooks: [
                'page.delete:before' => function (): void {
                    throw new RuntimeException('Intentional deletion failure');
                },
            ],
        );
        $this->createDeletableOrder();

        try {
            StripeCheckoutArea::submitOrderDeletionDialog($this->kirby, self::ORDER_ID);
            $this->fail('A storage failure should remain visible to the operator.');
        } catch (KirbyException $error) {
            $this->assertSame(503, $error->getHttpCode());
            $this->assertSame('The order could not be deleted right now. Try again.', $error->getMessage());
        }

        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ]);
        $this->createOrder(new DateTimeImmutable('-2 days'));

        try {
            StripeCheckoutArea::submitOrderDeletionDialog($this->kirby, self::ORDER_ID);
            $this->fail('An ineligible order should not be presented as retryable.');
        } catch (KirbyException $error) {
            $this->assertSame(409, $error->getHttpCode());
            $this->assertSame('This order can no longer be deleted.', $error->getMessage());
        }
    }

    public function testOrderSyncPermissionDoesNotRevealAnUnreadableOrder(): void
    {
        $this->restartRequest([
            'orders.read' => false,
            'orders.reconcile' => true,
        ]);

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testOrderSyncRejectsAnInvalidOrderIdAtTheTransportBoundary(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);

        $response = $this->panelRequest('stripe-checkout/orders/@/sync');

        $this->assertSame(400, $response->code(), $response->body());
        $this->assertSame([
            'code' => 400,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => OrderErrorCode::DATA_INVALID,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrderSyncReturnsTheSafeOperationFailure(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => PersistenceErrorCode::ORDER_UNAVAILABLE,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrderSyncReturnsASafeConfigurationFailure(): void
    {
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'orders.reconcile' => true,
            ],
            pluginOptions: ['stripe' => []],
        );

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => ConfigurationErrorCode::CREDENTIAL_MISSING,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrderSyncRequiresOnlyTheServerKeyForASavedSession(): void
    {
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'orders.reconcile' => true,
            ],
            pluginOptions: ['stripe' => []],
        );
        $createdAt = new DateTimeImmutable();
        $this->createOpenOrder($createdAt);
        $webhookCheckoutClient = new WebhookCheckoutClient('page://' . self::ORDER_ID, $createdAt->getTimestamp());
        ApiRequestor::setHttpClient($webhookCheckoutClient);
        /** @var array{'page.stripeCheckoutOrderSync': callable(string, string): ?ViewButton} $buttons */
        $buttons = $this->kirby->load()->areas()['stripe-checkout']['buttons'];
        $syncButton = $buttons['page.stripeCheckoutOrderSync'];
        $button = $syncButton(self::ORDER_ID, 'cs_webhook');
        $this->assertNotNull($button);
        $this->assertTrue($button->disabled);
        $this->assertNull($button->dialog());

        try {
            StripeCheckoutArea::syncOrderDialog($this->kirby, self::ORDER_ID);
            $this->fail('A missing server key must block confirmation.');
        } catch (KirbyException $error) {
            $this->assertSame(409, $error->getHttpCode());
            $this->assertSame($button->title(), $error->getMessage());
        }

        $response = OperationalRequests::syncOrder($this->kirby, self::ORDER_ID);
        $this->assertSame(ConfigurationErrorCode::CREDENTIAL_MISSING, $response['error']['code'] ?? null);
        $this->assertSame([], $webhookCheckoutClient->requests);

        $this->kirby->extend(['options' => ['programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_sync']]);
        $this->assertSame(self::SYNC_PATH, $syncButton(self::ORDER_ID, 'cs_webhook')?->dialog());
        $this->assertSame('k-text-dialog', StripeCheckoutArea::syncOrderDialog($this->kirby, self::ORDER_ID)['component']);
        $response = OperationalRequests::syncOrder($this->kirby, self::ORDER_ID);
        $this->assertSame('updated', $response['result']['outcome'] ?? null);
    }

    public function testOrderSyncReturnsTheCommittedOutcome(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);
        $createdAt = new DateTimeImmutable('2026-10-01T12:00:00Z');
        $this->createOpenOrder($createdAt);
        ApiRequestor::setHttpClient(new WebhookCheckoutClient(self::ORDER_PAGE_UUID, $createdAt->getTimestamp()));

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        $this->assertSame([
            'code' => 200,
            'status' => 'success',
            'result' => ['outcome' => 'updated'],
            'error' => null,
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrderSyncDialogReportsTheCommittedOutcome(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);
        $createdAt = new DateTimeImmutable('2026-10-01T12:00:00Z');
        $this->createOpenOrder($createdAt);
        ApiRequestor::setHttpClient(new WebhookCheckoutClient(self::ORDER_PAGE_UUID, $createdAt->getTimestamp()));

        $response = $this->panelRequest('dialogs/' . self::SYNC_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{message: string}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('The order was updated from Stripe.', $body['dialog']['message']);
    }

    public function testOrderSyncDialogPresentsASafeOperationFailure(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);

        $response = $this->panelRequest('dialogs/' . self::SYNC_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        /** @var array{message: string} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('The order could not be synced with Stripe.', $body['message']);
    }

    public function testOrderSyncPreservesRetryableProviderFailure(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);
        $createdAt = new DateTimeImmutable('2026-10-01T12:00:00Z');
        $this->createOpenOrder($createdAt);
        $webhookCheckoutClient = new WebhookCheckoutClient(self::ORDER_PAGE_UUID, $createdAt->getTimestamp());
        $webhookCheckoutClient->httpStatus = 500;
        ApiRequestor::setHttpClient($webhookCheckoutClient);

        $response = $this->panelRequest(self::SYNC_PATH);

        $this->assertSame(503, $response->code(), $response->body());
        $this->assertSame([
            'code' => 503,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => CheckoutErrorCode::SESSION_UNAVAILABLE,
                'retryable' => true,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** @param array<string, bool> $permissions */
    #[DataProvider('operationalPermissionDenials')]
    public function testOrderOperationsRequireReadAndSpecificActionPermissions(array $permissions, string $path, string $method): void
    {
        $this->restartRequest($permissions, $method);

        $response = $this->panelRequest($path);

        $this->assertSame(403, $response->code(), $response->body());
    }

    /** @return iterable<string, array{array<string, bool>, string, string}> */
    public static function operationalPermissionDenials(): iterable
    {
        $retryPath = 'stripe-checkout/orders/' . self::ORDER_ID . '/deliveries/missing-delivery/retry';

        yield 'retry requires order read' => [[
            'orders.read' => false,
            'lifecycle.retry' => true,
        ], $retryPath, 'POST'];
        yield 'retry requires lifecycle permission' => [[
            'orders.read' => true,
            'lifecycle.retry' => false,
        ], $retryPath, 'POST'];
        yield 'deletion requires order read' => [[
            'orders.read' => false,
            'orders.delete' => true,
        ], self::ORDER_PATH, 'DELETE'];
        yield 'deletion requires delete permission' => [[
            'orders.read' => true,
            'orders.delete' => false,
        ], self::ORDER_PATH, 'DELETE'];
    }

    public function testFailedDeliveryCanBeRetriedThroughThePanelRequest(): void
    {
        $calls = 0;
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'lifecycle.retry' => true,
            ],
            hooks: [
                'programmatordev.stripe-checkout.session.created' => function () use (&$calls): void {
                    $calls++;

                    if ($calls <= 2) {
                        throw new RuntimeException('Intentional listener failure');
                    }
                },
            ],
        );
        $deliveryId = $this->createOrderWithFailedDelivery();
        $path = 'stripe-checkout/orders/' . self::ORDER_ID . '/deliveries/' . $deliveryId . '/retry';

        $response = $this->panelRequest($path);

        $this->assertSame(503, $response->code(), $response->body());
        $this->assertSame([
            'code' => 503,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => LifecycleErrorCode::LISTENER_FAILED,
                'retryable' => true,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));

        $response = $this->panelRequest($path);

        $this->assertSame(200, $response->code(), $response->body());
        $this->assertSame([
            'code' => 200,
            'status' => 'success',
            'result' => ['delivered' => true],
            'error' => null,
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame(3, $calls);
        $orderData = (new OrderPageStore($this->kirby))->orderData(self::ORDER_PAGE_UUID);
        $this->assertNotNull($orderData);
        $deliveries = OrderData::list($orderData['lifecycleDeliveries']);
        $retriedDelivery = null;

        foreach ($deliveries as $candidate) {
            $candidate = OrderData::map($candidate);
            $candidateEvent = OrderData::map($candidate['event']);

            if ($candidateEvent['deliveryId'] === $deliveryId) {
                $retriedDelivery = $candidate;
                break;
            }
        }

        $this->assertNotNull($retriedDelivery);
        $this->assertSame('delivered', $retriedDelivery['status']);
        $this->assertSame(3, $retriedDelivery['attempts']);
    }

    public function testMissingDeliveryReturnsItsSafeLifecycleFailure(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'lifecycle.retry' => true,
        ]);
        $orderPage = $this->createOrder(new DateTimeImmutable());
        $path = 'stripe-checkout/orders/' . $orderPage->slug() . '/deliveries/missing-delivery/retry';

        $response = $this->panelRequest($path);

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => LifecycleErrorCode::DELIVERY_NOT_FOUND,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testEligibleOrderCanBeDeletedThroughThePanelRequest(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ], 'DELETE');
        $orderPageStore = new OrderPageStore($this->kirby);
        $this->createDeletableOrder();

        $response = $this->panelRequest(self::ORDER_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        $this->assertSame([
            'code' => 200,
            'status' => 'success',
            'result' => ['deleted' => true],
            'error' => null,
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertNull($orderPageStore->order(self::ORDER_PAGE_UUID));
    }

    public function testOrderDeletionPreservesTheOrderWhenTheLockDirectoryCannotBeCreated(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ], 'DELETE');
        $orderPage = $this->createDeletableOrder();
        $directory = $this->kirby->root('site') . '/storage/stripe-checkout/order-locks';
        $this->assertTrue(Dir::remove($directory));
        $this->assertTrue(F::write($directory, 'blocked'));

        $response = $this->panelRequest(self::ORDER_PATH);

        $this->assertTrue($orderPage->exists());
        $this->assertSame(503, $response->code(), $response->body());
        $this->assertSame([
            'code' => 503,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => PersistenceErrorCode::WRITE_FAILED,
                'retryable' => true,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testIneligibleOrderDeletionReturnsAConflictWithoutDeleting(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ], 'DELETE');
        $orderPageStore = new OrderPageStore($this->kirby);
        $this->createOrder(new DateTimeImmutable('-2 days'));

        $response = $this->panelRequest(self::ORDER_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => OrderErrorCode::DELETION_NOT_ALLOWED,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
        $this->assertNotNull($orderPageStore->order(self::ORDER_PAGE_UUID));
    }

    public function testHousekeepingRequiresItsSpecificPermission(): void
    {
        $this->restartRequest(['housekeeping.run' => false]);

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testDiagnosticsRequiresReadPermission(): void
    {
        $this->restartRequest(['diagnostics.read' => false]);

        $response = $this->panelRequest(self::DIAGNOSTICS_PATH);

        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testCatalogueRefreshRequiresDiagnosticsAndCataloguePermissions(): void
    {
        $this->restartRequest([
            'diagnostics.read' => false,
            'prices.read' => true,
        ]);
        $response = $this->panelRequest(self::PRICE_REFRESH_PATH);
        $this->assertSame(403, $response->code(), $response->body());

        $this->restartRequest([
            'diagnostics.read' => true,
            'taxCodes.read' => false,
        ]);
        $response = $this->panelRequest(self::TAX_CODE_REFRESH_PATH);
        $this->assertSame(403, $response->code(), $response->body());
    }

    public function testCatalogueRefreshReportsConfigurationAndProviderFailures(): void
    {
        $this->restartRequest([
            'diagnostics.read' => true,
            'prices.read' => true,
        ]);
        $response = $this->panelRequest(self::PRICE_REFRESH_PATH);
        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => PriceCatalogueErrorCode::CONFIGURATION_INVALID,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));

        $this->restartRequest(
            permissions: [
                'diagnostics.read' => true,
                'taxCodes.read' => true,
            ],
            pluginOptions: ['stripe' => []],
        );
        $response = $this->panelRequest(self::TAX_CODE_REFRESH_PATH);
        $this->assertSame(503, $response->code(), $response->body());
        $this->assertSame([
            'code' => 503,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => TaxCodeCatalogueErrorCode::REFRESH_FAILED,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testRemoteDiagnosticsDialogUsesKirbysNativeConfirmation(): void
    {
        $this->restartRequest(['diagnostics.read' => true], 'GET');

        $response = $this->panelRequest('dialogs/' . self::DIAGNOSTICS_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{component: string, props: array{size: string, text: string, submitButton: array{icon: string, text: string}}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $dialog = $body['dialog'];
        $this->assertSame('k-text-dialog', $dialog['component']);
        $this->assertSame('medium', $dialog['props']['size']);
        $this->assertSame('refresh', $dialog['props']['submitButton']['icon']);
        $this->assertSame('Run Stripe diagnostics', $dialog['props']['submitButton']['text']);
        $this->assertSame(
            'Run read-only Stripe account and webhook endpoint checks now? The latest sanitized report will be replaced.',
            $dialog['props']['text'],
        );
    }

    public function testRemoteDiagnosticsDialogRechecksPermissionAndConfiguration(): void
    {
        $this->restartRequest(['diagnostics.read' => false], 'GET');
        $response = $this->panelRequest('dialogs/' . self::DIAGNOSTICS_PATH);
        $this->assertSame(403, $response->code(), $response->body());

        $this->restartRequest(
            permissions: ['diagnostics.read' => true],
            method: 'GET',
            pluginOptions: ['stripe' => []],
        );
        $response = $this->panelRequest('dialogs/' . self::DIAGNOSTICS_PATH);
        $this->assertSame(409, $response->code(), $response->body());
    }

    public function testRemoteDiagnosticsDialogPresentsTheCachedCompletedRun(): void
    {
        $this->restartRequest(['diagnostics.read' => true]);
        $diagnosticsClient = new DiagnosticsClient();
        ApiRequestor::setHttpClient($diagnosticsClient);

        $result = StripeCheckoutArea::submitRemoteDiagnosticsDialog($this->kirby);

        $this->assertSame([
            'message' => 'Remote Stripe diagnostics completed.',
        ], $result);
        $this->assertCount(2, $diagnosticsClient->requests);
        $this->assertNotNull((new RuntimeFactory($this->kirby))->diagnosticReportStore()->read());
    }

    public function testHousekeepingDialogUsesKirbysNativeConfirmation(): void
    {
        $this->restartRequest([
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ], 'GET');

        $response = $this->panelRequest('dialogs/' . self::HOUSEKEEPING_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: array{component: string, props: array{size: string, text: string, submitButton: array{icon: string, text: string}, theme: string}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $dialog = $body['dialog'];
        $this->assertSame('k-text-dialog', $dialog['component']);
        $this->assertSame('medium', $dialog['props']['size']);
        $this->assertSame('notice', $dialog['props']['theme']);
        $this->assertSame('refresh', $dialog['props']['submitButton']['icon']);
        $this->assertSame('Run housekeeping', $dialog['props']['submitButton']['text']);
        $this->assertSame(
            'Run one housekeeping batch now? It can recover incomplete orders, prune expired lifecycle payloads and permanently delete orders eligible under the current retention settings. The configured batch limit and shared lock apply.',
            $dialog['props']['text'],
        );
    }

    public function testHousekeepingDialogRechecksPermissionsAndConfiguration(): void
    {
        $this->restartRequest([
            'diagnostics.read' => false,
            'housekeeping.run' => true,
        ], 'GET');
        $response = $this->panelRequest('dialogs/' . self::HOUSEKEEPING_PATH);
        $this->assertSame(403, $response->code(), $response->body());

        $this->restartRequest([
            'diagnostics.read' => true,
            'housekeeping.run' => false,
        ], 'GET');
        $response = $this->panelRequest('dialogs/' . self::HOUSEKEEPING_PATH);
        $this->assertSame(403, $response->code(), $response->body());

        $this->restartRequest(
            permissions: [
                'diagnostics.read' => true,
                'housekeeping.run' => true,
            ],
            method: 'GET',
            pluginOptions: ['housekeeping' => ['batchSize' => 0]],
        );
        $response = $this->panelRequest('dialogs/' . self::HOUSEKEEPING_PATH);
        $this->assertSame(409, $response->code(), $response->body());
    }

    public function testSubmittingHousekeepingDialogWithoutDiagnosticsAccessDoesNotRunABatch(): void
    {
        $this->restartRequest([
            'diagnostics.read' => false,
            'housekeeping.run' => true,
        ]);

        $response = $this->panelRequest('dialogs/' . self::HOUSEKEEPING_PATH);

        $this->assertSame(403, $response->code(), $response->body());
        $this->assertNull((new HousekeepingStateStore($this->kirby))->read()->lastAttempt());
    }

    public function testHousekeepingDialogPresentsCompletedAndPartialRuns(): void
    {
        $permissions = [
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ];
        $this->restartRequest($permissions, pluginOptions: ['stripe' => []]);

        $this->assertSame('k-text-dialog', StripeCheckoutArea::housekeepingDialog($this->kirby)['component']);
        $this->assertSame([
            'message' => 'Housekeeping completed.',
        ], StripeCheckoutArea::submitHousekeepingDialog($this->kirby));

        $this->restartRequest($permissions);
        $orderPage = $this->createOrder(new DateTimeImmutable('2026-09-01T00:00:00Z'), 'order-corrupt-dialog');
        $orderPage->version('latest')->update(['subtotal' => 'invalid'], 'default');

        $this->assertSame([
            'message' => 'Housekeeping completed with some order failures. Review the updated diagnostics before running it again.',
        ], StripeCheckoutArea::submitHousekeepingDialog($this->kirby));
    }

    public function testHousekeepingDialogReportsTheSharedRunLock(): void
    {
        $this->restartRequest([
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ]);

        try {
            HousekeepingRunLock::run(
                $this->kirby,
                fn(): array => StripeCheckoutArea::submitHousekeepingDialog($this->kirby),
            );
            $this->fail('The active housekeeping run should remain visible to the operator.');
        } catch (KirbyException $error) {
            $this->assertSame(409, $error->getHttpCode());
            $this->assertSame('Housekeeping is already running.', $error->getMessage());
        }
    }

    public function testDiagnosticsRunsExplicitStripeReadsAndCachesTheSanitizedReport(): void
    {
        $this->restartRequest(['diagnostics.read' => true]);
        $diagnosticsClient = new DiagnosticsClient();
        $diagnosticsClient->webhookPages = ['' => [
            'object' => 'list',
            'has_more' => false,
            'data' => [[
                'id' => 'we_private_diagnostics',
                'object' => 'webhook_endpoint',
                'url' => 'https://kirby-stripe-checkout.test/stripe-checkout/webhook',
                'enabled_events' => ['*'],
                'livemode' => false,
                'api_version' => ApiVersion::CURRENT,
                'status' => 'enabled',
            ]],
        ]];
        ApiRequestor::setHttpClient($diagnosticsClient);

        $response = $this->panelRequest(self::DIAGNOSTICS_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{code: int, status: string, result: array{status: string}, error: mixed} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(200, $body['code']);
        $this->assertSame('success', $body['status']);
        $this->assertSame(DiagnosticStatus::Pass->value, $body['result']['status']);
        $this->assertNull($body['error']);
        $this->assertCount(2, $diagnosticsClient->requests);
        $storedReport = (new RuntimeFactory($this->kirby))->diagnosticReportStore()->read();
        $this->assertNotNull($storedReport);
        $stored = json_encode($storedReport->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('we_private_diagnostics', $stored);
        $this->assertStringNotContainsString('sk_test_operational_requests', $stored);
    }

    public function testDiagnosticsReturnsCheckFailuresAsACompletedRun(): void
    {
        $this->restartRequest(['diagnostics.read' => true]);
        $diagnosticsClient = new DiagnosticsClient();
        $diagnosticsClient->httpStatus = 401;
        ApiRequestor::setHttpClient($diagnosticsClient);

        $response = $this->panelRequest(self::DIAGNOSTICS_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{status: string, result: array{status: string}, error: mixed} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('success', $body['status']);
        $this->assertSame(DiagnosticStatus::Fail->value, $body['result']['status']);
        $this->assertNull($body['error']);
        $this->assertStringNotContainsString('PRIVATE_DIAGNOSTICS_CANARY', $response->body());
        $this->assertCount(1, $diagnosticsClient->requests);
    }

    public function testHousekeepingReturnsTheSanitizedBatchOutcome(): void
    {
        $this->restartRequest(['housekeeping.run' => true]);

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'code',
            'status',
            'result',
            'error',
        ], array_keys($body));
        $this->assertIsArray($body['result']);
        /** @var array<string, int|string> $result */
        $result = $body['result'];
        $this->assertSame([
            'attemptedAt',
            'completedAt',
            'selectedOrders',
            'processedOrders',
            'prunedDeliveries',
            'deletedOrders',
            'recoveredOrders',
            'failedOrders',
        ], array_keys($result));
        $this->assertSame('success', $body['status']);
        $this->assertSame(0, $result['selectedOrders']);
        $this->assertSame(0, $result['processedOrders']);
        $this->assertNull($body['error']);
    }

    public function testHousekeepingUsesTheConfiguredBatchSize(): void
    {
        $this->restartRequest(
            permissions: ['housekeeping.run' => true],
            pluginOptions: ['housekeeping' => ['batchSize' => 1]],
        );
        $this->createOrder(new DateTimeImmutable(), self::ORDER_ID);
        $this->createOrder(new DateTimeImmutable(), 'order-second');

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{result: array{selectedOrders: int, processedOrders: int}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(1, $body['result']['selectedOrders']);
        $this->assertSame(1, $body['result']['processedOrders']);
    }

    public function testHousekeepingSharesTheCliRunLock(): void
    {
        $this->restartRequest(['housekeeping.run' => true]);

        $response = HousekeepingRunLock::run(
            $this->kirby,
            fn() => $this->panelRequest(self::HOUSEKEEPING_PATH),
        );

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => HousekeepingErrorCode::LOCKED,
                'retryable' => true,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testHousekeepingRechecksBatchSizeBeforeRunningAConfirmedAction(): void
    {
        $this->restartRequest([
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ]);
        $orderPage = $this->createOrder(new DateTimeImmutable('-8 days'));
        $this->assertSame('k-text-dialog', StripeCheckoutArea::housekeepingDialog($this->kirby)['component']);

        $this->kirby->extend(['options' => ['programmatordev.stripe-checkout.housekeeping.batchSize' => 0]]);
        $response = OperationalRequests::runHousekeeping($this->kirby);
        $this->assertSame(409, $response['code']);
        $this->assertSame(ConfigurationErrorCode::VALUE_INVALID, $response['error']['code'] ?? null);
        $this->assertTrue($orderPage->exists());

        try {
            StripeCheckoutArea::housekeepingDialog($this->kirby);
            $this->fail('An invalid batch size must block confirmation.');
        } catch (KirbyException $error) {
            $this->assertSame(409, $error->getHttpCode());
        }
    }

    public function testHousekeepingReturnsASafeConfigurationFailure(): void
    {
        $this->restartRequest(
            permissions: ['housekeeping.run' => true],
            pluginOptions: ['housekeeping' => ['batchSize' => 0]],
        );

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(409, $response->code(), $response->body());
        $this->assertSame([
            'code' => 409,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => ConfigurationErrorCode::VALUE_INVALID,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testHousekeepingPreservesOrdersWhenSettingsInitializationFailsEvenWithPhpRetention(): void
    {
        $this->restartRequest(
            permissions: [
                'diagnostics.read' => true,
                'housekeeping.run' => true,
            ],
            pluginOptions: ['settings' => [
                'cleanupIncompleteOrders' => true,
                'incompleteOrderRetentionDays' => 1,
            ]],
            hooks: ['page.create:before' => function (Page $page): void {
                if ($page instanceof StripeCheckoutPage) {
                    throw new RuntimeException('Settings storage unavailable.');
                }
            }],
        );
        $orderPage = $this->createOrder(new DateTimeImmutable('-8 days'));

        $response = StripeCheckoutArea::submitHousekeepingDialog($this->kirby);

        $this->assertTrue($orderPage->exists());
        $this->assertSame('Order recovery and automatic deletion were skipped because the cleanup settings were unavailable or invalid.', $response['message']);
    }

    public function testHousekeepingReturnsPartialFailuresAsCompletedBatchOutcomes(): void
    {
        $this->restartRequest(['housekeeping.run' => true]);
        $orderPage = $this->createOrder(new DateTimeImmutable('2026-09-01T00:00:00Z'), 'order-corrupt');
        $orderPage->version('latest')->update(['subtotal' => 'invalid'], 'default');

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{status: string, result: array{failedOrders: int}, error: array{code: string, retryable: bool}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('partial_failure', $body['status']);
        $this->assertSame(1, $body['result']['failedOrders']);
        $this->assertSame([
            'code' => HousekeepingErrorCode::PARTIAL_FAILURE,
            'retryable' => false,
        ], $body['error']);
    }

    public function testFailedHousekeepingRunHasNoSuccessfulResultPayload(): void
    {
        $this->restartRequest(['housekeeping.run' => true]);
        $container = (new OrderPageStore($this->kirby))->container();
        $this->assertNotNull($container);
        $container->version('latest')->update([
            'stripeCheckout' => Yaml::encode(['owner' => 'invalid']),
        ], 'default');

        $response = $this->panelRequest(self::HOUSEKEEPING_PATH);

        $this->assertSame(503, $response->code(), $response->body());
        $this->assertSame([
            'code' => 503,
            'status' => 'failed',
            'result' => null,
            'error' => [
                'code' => HousekeepingErrorCode::RUN_FAILED,
                'retryable' => false,
            ],
        ], json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testOrderSyncButtonIsDisabledWithoutACheckoutSession(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ]);
        $this->createOrder(new DateTimeImmutable());

        $buttons = $this->orderButtons();
        $this->assertSame(['Sync with Stripe'], array_keys($buttons));
        $this->assertTrue($buttons['Sync with Stripe']['disabled']);
        $this->assertSame(
            'This order has no Stripe Checkout Session to sync.',
            $buttons['Sync with Stripe']['title'],
        );
    }

    #[DataProvider('dashboardLinks')]
    public function testPanelLinksAnAssociatedSessionToTheMatchingStripeDashboardMode(
        CredentialMode $credentialMode,
        string $expectedUrl,
    ): void {
        $this->restartRequest(['orders.read' => true]);
        $this->createOpenOrder(new DateTimeImmutable(), $credentialMode, 'cs_dashboard/reference');

        $openInStripe = $this->orderButtons()['Open in Stripe'];
        $this->assertSame($expectedUrl, $openInStripe['link']);
        $this->assertSame('_blank', $openInStripe['target']);
        $this->assertSame('noopener noreferrer', $openInStripe['rel']);
    }

    /** @return iterable<string, array{CredentialMode, string}> */
    public static function dashboardLinks(): iterable
    {
        yield 'test' => [CredentialMode::Test, 'https://dashboard.stripe.com/test/checkout/sessions/cs_dashboard%2Freference'];
        yield 'live' => [CredentialMode::Live, 'https://dashboard.stripe.com/checkout/sessions/cs_dashboard%2Freference'];
    }

    public function testSiteReaderWithoutAreaAccessKeepsOnlyTheDashboardLink(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.reconcile' => true,
        ], hasAreaAccess: false);
        $this->createOpenOrder(new DateTimeImmutable());

        $buttons = $this->orderButtons();
        $this->assertSame(['Open in Stripe'], array_keys($buttons));
        $this->assertSame('https://dashboard.stripe.com/test/checkout/sessions/cs_webhook', $buttons['Open in Stripe']['link']);
    }

    public function testFailedLifecycleDeliveryExposesRetryButton(): void
    {
        $this->prepareRetryDialog();

        $retry = $this->orderButtons()['Retry failed hook'];
        $this->assertSame(self::ORDER_PATH . '/deliveries/retry', $retry['dialog']);
        $this->assertSame('notice', $retry['theme']);
    }

    public function testEligibleOrderExposesDeleteButton(): void
    {
        $this->restartRequest([
            'orders.read' => true,
            'orders.delete' => true,
        ]);
        $this->createDeletableOrder();

        $delete = $this->orderButtons()['Delete order'];
        $this->assertSame(self::ORDER_PATH . '/delete', $delete['dialog']);
        $this->assertSame('negative', $delete['theme']);
    }

    /** @return array<string, array<string, mixed>> */
    private function orderButtons(): array
    {
        // Load the saved draft in a fresh Panel request.
        $kirby = $this->kirby->clone(['request' => [
            'method' => 'GET',
            'query' => ['_json' => '1'],
        ]]);
        $kirby->impersonate('store-operator');
        $response = $kirby->panel()->router()?->call(self::ORDER_PATH);
        $this->assertNotNull($response);
        $this->assertSame(200, $response->code(), $response->body());

        /** @var array{view: array{props: array{buttons: list<array{props: array{text: string, ...}}>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $props = array_column($body['view']['props']['buttons'], 'props');

        return array_column($props, null, 'text');
    }

    private function panelRequest(string $path): Response
    {
        $response = $this->kirby->panel()->router()?->call($path);
        $this->assertNotNull($response);

        return $response;
    }

    /** @return RetryPicker */
    private function retryPicker(): array
    {
        $response = $this->panelRequest('dialogs/' . self::ORDER_PATH . '/deliveries/retry');
        $this->assertSame(200, $response->code(), $response->body());
        /** @var array{dialog: RetryPicker} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);

        return $body['dialog'];
    }

    /** @param list<string> $ids */
    private function submitRetryPicker(array $ids): Response
    {
        $kirby = $this->kirby->clone(['request' => [
            'method' => 'POST',
            'body' => ['ids' => $ids],
        ]]);
        $kirby->impersonate('store-operator');
        $response = $kirby->panel()->router()?->call('dialogs/' . self::ORDER_PATH . '/deliveries/retry');
        $this->assertNotNull($response);

        return $response;
    }

    private function prepareRetryDialog(): string
    {
        $this->restartRequest(
            permissions: [
                'orders.read' => true,
                'lifecycle.retry' => true,
            ],
            method: 'GET',
            hooks: [
                'programmatordev.stripe-checkout.session.created' => function (): void {
                    throw new RuntimeException('Intentional listener failure');
                },
            ],
        );

        return $this->createOrderWithFailedDelivery();
    }

    private function createDeletableOrder(): OrderPage
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $this->createOrder(new DateTimeImmutable('-2 days'));

        return $orderPageStore->update(self::ORDER_PAGE_UUID, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_failed',
            'creationFailedAt' => $data['createdAt'],
        ]);
    }

    /**
     * @param array<string, bool>  $permissions
     * @param array<string, mixed> $pluginOptions
     * @param array<string, callable|list<callable>> $hooks
     */
    private function restartRequest(
        array $permissions,
        string $method = 'POST',
        array $pluginOptions = [],
        array $hooks = [],
        bool $hasAreaAccess = true,
    ): void {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: [
                'programmatordev.stripe-checkout' => [
                    'stripe' => ['secretKey' => 'sk_test_operational_requests'],
                    ...$pluginOptions,
                ],
            ],
            roles: [[
                'name' => 'store-operator',
                'permissions' => [
                    'access' => [
                        'panel' => true,
                        'stripe-checkout' => $hasAreaAccess,
                    ],
                    PluginPermissions::CATEGORY => $permissions,
                ],
            ]],
            users: [[
                'id' => 'store-operator',
                'email' => 'operator@example.com',
                'role' => 'store-operator',
            ]],
            hooks: $hooks,
            impersonate: 'store-operator',
            request: [
                'method' => $method,
                'url' => 'https://kirby-stripe-checkout.test/panel/' . self::SYNC_PATH,
            ],
        );
        $this->kirby = $this->environment->app();
    }

    private function createOrder(DateTimeImmutable $createdAt, string $orderId = self::ORDER_ID): OrderPage
    {
        $orderCreationContext = new OrderCreationContext(
            uuid: $orderId,
            orderNumber: (new OrderNumberFormatter())->format($orderId),
            lineItems: [OrderFixture::lineItem()],
            currency: 'EUR',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
        );

        return (new OrderPageStore($this->kirby))->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
            ),
            createdAt: $createdAt,
        );
    }

    private function createOpenOrder(
        DateTimeImmutable $createdAt,
        CredentialMode $credentialMode = CredentialMode::Test,
        string $stripeCheckoutSessionId = 'cs_webhook',
    ): void {
        $lineItem = OrderFixture::lineItemData();
        $lineItem['requiresShipping'] = false;
        $orderCreationContext = new OrderCreationContext(
            uuid: self::ORDER_ID,
            orderNumber: (new OrderNumberFormatter())->format(self::ORDER_ID),
            lineItems: [InitiatingLineItemSnapshot::fromArray($lineItem)],
            currency: 'EUR',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
        );
        $metadata = [
            PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
            PluginMetadata::ORDER_KEY => $orderCreationContext->pageUuid(),
        ];
        $sessionRequest = new SessionRequest([
            'mode' => 'payment',
            'currency' => 'eur',
            'client_reference_id' => $orderCreationContext->pageUuid(),
            'expires_at' => $createdAt->getTimestamp() + 86400,
            'integration_identifier' => 'kirby_stripe_checkout_abcdefgh',
            'metadata' => $metadata,
            'payment_intent_data' => ['metadata' => $metadata],
            'line_items' => [[
                'quantity' => 2,
                'metadata' => [
                    ...$metadata,
                    PluginMetadata::LINE_KEY => 'line_0',
                ],
            ]],
        ]);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                sessionRequest: $sessionRequest,
                credentialMode: $credentialMode,
            ),
            createdAt: $createdAt,
        );

        $orderPageStore->update($orderCreationContext->pageUuid(), static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => $stripeCheckoutSessionId,
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ]);
    }

    private function createOrderWithFailedDelivery(): string
    {
        $this->createOrder(new DateTimeImmutable());
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $orderPageStore->update(
            orderPageUuid: self::ORDER_PAGE_UUID,
            reduce: static fn(array $data): array => [
                ...$data,
                'checkoutStatus' => 'open',
                'stripeCheckoutSessionId' => 'cs_test_operational_request',
                'stripeShippingRateIds' => [],
                'checkoutOpenedAt' => $data['createdAt'],
            ],
            notifications: [new LifecycleNotification(LifecycleEventType::SessionCreated)],
        );

        return $this->failedDeliveryId($orderPage);
    }

    private function failedDeliveryId(OrderPage $orderPage): string
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $deliveries = OrderData::list($orderPageStore->data($orderPage)['lifecycleDeliveries']);

        foreach ($deliveries as $candidate) {
            $candidate = OrderData::map($candidate);

            if ($candidate['status'] !== 'failed') {
                continue;
            }

            return OrderData::text(OrderData::map($candidate['event'])['deliveryId']);
        }

        $this->fail('The test setup did not create a failed delivery.');
    }
}
