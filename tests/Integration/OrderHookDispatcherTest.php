<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Kirby\Api\Controller\Changes;
use Kirby\Cms\App;
use Kirby\Cms\Language;
use Kirby\Cms\ModelWithContent;
use Kirby\Cms\Page;
use Kirby\Content\PlainTextStorage;
use Kirby\Content\Storage;
use Kirby\Content\VersionId;
use Kirby\Data\Data;
use Kirby\Data\Yaml;
use Kirby\Exception\PermissionException;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Diagnostics\LocalDiagnostics;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\OrderHookDispatcher;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEvent;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;
use RuntimeException;

final class OrderHookDispatcherTest extends KirbyTestCase
{
    public function testInvalidDeliveryRetentionPreventsOrderCreationBeforeWriting(): void
    {
        $this->restart([], options: [
            'programmatordev.stripe-checkout.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 0,
        ]);

        try {
            $this->createOrder();
            $this->fail('Expected invalid delivery retention to prevent Order creation.');
        } catch (ConfigurationException $error) {
            $this->assertSame('housekeeping.lifecycleDeliveryPayloadRetentionDays', $error->path());
        }

        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testRetentionConfigurationChangesOnlyNewDeliveriesAndCleanupUsesEachSavedDeadline(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$calls): void {
                $calls++;
                throw new RuntimeException('Intentional listener failure');
            },
        ], options: ['programmatordev.stripe-checkout.housekeeping.batchSize' => 0]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $originalDelivery = $this->entries($orderPage)[0];
        $originalDeadline = OrderData::date($originalDelivery['expiresAt']);
        $this->assertEquals(OrderData::date($originalDelivery['createdAt'])->modify('+30 days'), $originalDeadline);

        $this->kirby->extend(['options' => [
            'programmatordev.stripe-checkout.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 90,
        ]]);
        $orderPage = $orderPageStore->update(
            orderPageUuid: $orderPageUuid,
            reduce: static fn(array $data): array => [
                ...$data,
                'checkoutStatus' => 'open',
                'stripeCheckoutSessionId' => 'cs_test',
                'stripeShippingRateIds' => [],
                'checkoutOpenedAt' => $data['createdAt'],
            ],
            notifications: [new LifecycleNotification(LifecycleEventType::SessionCreated)],
        );
        $deliveries = [];

        foreach ($this->entries($orderPage) as $entry) {
            $deliveries[OrderData::string(OrderData::map($entry['event'])['type'])] = $entry;
        }

        $this->assertSame($originalDelivery, $deliveries['order.created']);
        $newDelivery = $deliveries['session.created'];
        $this->assertEquals(OrderData::date($newDelivery['createdAt'])->modify('+90 days'), OrderData::date($newDelivery['expiresAt']));
        $this->assertSame('delivered', $newDelivery['status']);

        $deliveryId = OrderData::string(OrderData::map($originalDelivery['event'])['deliveryId']);
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $orderHookDispatcher->dispatch(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $originalDeadline->modify('-1 second'));
        $orderHookDispatcher->dispatch(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $originalDeadline);
        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $originalDeadline));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $afterCleanup = [];

        foreach ($this->entries($orderPage) as $entry) {
            $afterCleanup[OrderData::string(OrderData::map($entry['event'])['type'])] = $entry;
        }

        $expiredDelivery = $afterCleanup['order.created'];
        $this->assertSame($originalDelivery['expiresAt'], $expiredDelivery['expiresAt']);
        $this->assertSame('failed', $expiredDelivery['status']);
        $this->assertSame(2, $expiredDelivery['attempts']);
        $this->assertSame(OrderData::timestamp($originalDeadline), $expiredDelivery['payloadPrunedAt']);
        $this->assertArrayNotHasKey('orderSnapshot', OrderData::map($expiredDelivery['event']));
        $this->assertSame($newDelivery, $afterCleanup['session.created']);
        $this->assertSame(2, $calls);
    }

    public function testPayloadCleanupPreservesOrderTimeCacheAndSanitizedDeliveryHistory(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.fields' => fn(): array => ['note' => 'PRIVATE_SNAPSHOT_CANARY'],
            'programmatordev.stripe-checkout.order.created' => function () use (&$calls): void {
                $calls++;
            },
        ], options: ['cache' => ['pages' => ['active' => true]]]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $before = $orderPageStore->data($orderPage);
        $entry = $this->entries($orderPage)[0];
        $cache = $this->kirby->cache('pages');
        $cache->set('order-summary', 'unchanged');
        $now = OrderData::date($entry['expiresAt']);
        $this->assertSame(0, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $now->modify('-1 second')));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $this->assertSame($before, $orderPageStore->data($orderPage));
        $this->assertSame('unchanged', $cache->get('order-summary'));
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        (new OrderHookDispatcher($this->kirby))->dispatch($orderPageUuid, $deliveryId);
        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $now));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $after = $orderPageStore->data($orderPage);
        $pruned = $this->entries($orderPage)[0];
        unset($before['lifecycleDeliveries'], $after['lifecycleDeliveries']);
        $this->assertSame($before, $after);
        $this->assertSame('unchanged', $cache->get('order-summary'));
        $this->assertSame(OrderData::timestamp($now), $pruned['payloadPrunedAt']);
        $this->assertSame('delivered', $pruned['status']);
        $this->assertSame($entry['attempts'], $pruned['attempts']);
        $this->assertSame($entry['expiresAt'], $pruned['expiresAt']);
        $this->assertStringNotContainsString('PRIVATE_SNAPSHOT_CANARY', OrderData::json($pruned));
        $deliveryId = OrderData::string(OrderData::map($pruned['event'])['deliveryId']);
        (new OrderHookDispatcher($this->kirby))->dispatch($orderPageUuid, $deliveryId);
        $this->assertSame(0, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $now->modify('+1 day')));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $this->assertSame($pruned, $this->entries($orderPage)[0]);
        $this->assertSame(1, $calls);
    }

    public function testPanelSavesAndUnlockKeepLifecyclePayloadsOutOfPendingChanges(): void
    {
        $orderPage = $this->createOrder();
        $orderPageStore = new OrderPageStore($this->kirby);
        $expiresAt = OrderData::date($this->entries($orderPage)[0]['expiresAt']);
        $language = Language::ensure('default');

        Changes::save($orderPage, ['note' => 'First edit']);
        Changes::save($orderPageStore->requirePage($orderPage->id()), ['note' => 'Second edit']);

        // The changes version overlays current order facts, so only a storage read reveals a leftover copy.
        $pending = $orderPage->storage()->read(VersionId::changes(), $language);
        $this->assertArrayHasKey('lock', $pending);
        $this->assertArrayNotHasKey('lifecycledeliveries', $pending);

        Changes::unlock($orderPageStore->requirePage($orderPage->id()));
        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads(self::uuidString($orderPage), $expiresAt));

        $pending = $orderPage->storage()->read(VersionId::changes(), $language);
        $this->assertSame('Second edit', $pending['note'] ?? null);
        $this->assertArrayNotHasKey('lock', $pending);
        $this->assertArrayNotHasKey('lifecycledeliveries', $pending);
    }

    public function testExpiredFailedPayloadCanBePrunedWithoutAllowingAnotherRetry(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$calls): void {
                $calls++;
                throw new RuntimeException('Intentional listener failure');
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $before = $this->entries($orderPage)[0];
        $deadline = OrderData::date($before['expiresAt']);
        $this->assertSame(0, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $deadline->modify('-1 second')));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $this->assertSame($before, $this->entries($orderPage)[0]);
        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $deadline));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $pruned = $this->entries($orderPage)[0];
        $this->assertSame('failed', $pruned['status']);
        $this->assertSame($before['errorCode'], $pruned['errorCode']);
        $this->assertArrayNotHasKey('orderSnapshot', OrderData::map($pruned['event']));
        $deliveryId = OrderData::string(OrderData::map($pruned['event'])['deliveryId']);
        // Even an earlier injected retry clock cannot reconstruct a removed payload.
        (new OrderHookDispatcher($this->kirby))->dispatch($orderPageUuid, $deliveryId, $deadline->modify('-1 second'));
        $this->assertSame($pruned, $this->entries($orderPageStore->requirePage($orderPage->id()))[0]);
        $this->assertSame(1, $calls);
    }

    public function testFailedPayloadCleanupPreservesTheOriginalRecordForRetry(): void
    {
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $before = $orderPageStore->data($orderPage);
        $deadline = OrderData::date($this->entries($orderPage)[0]['expiresAt']);
        /** @var Closure(App, ModelWithContent): Storage $nativeStorage */
        $nativeStorage = $this->kirby->component('storage');
        $this->kirby->extend(['components' => ['storage' => static function (App $kirby, ModelWithContent $model) use ($nativeStorage): Storage {
            if ($model instanceof OrderPage === false) {
                return $nativeStorage($kirby, $model);
            }

            return new class ($model) extends PlainTextStorage {
                protected function write(VersionId $versionId, Language $language, array $fields): void
                {
                    throw new RuntimeException('PRIVATE_FAILURE_CANARY');
                }
            };
        }]]);

        try {
            $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $deadline);
            $this->fail('A failed cleanup write must remain retryable.');
        } catch (OrderStorageException $error) {
            $this->assertSame(PersistenceErrorCode::WRITE_FAILED, $error->errorCode());
        } finally {
            $this->kirby->extend(['components' => ['storage' => $nativeStorage]]);
        }

        $this->assertSame($before, $orderPageStore->data($orderPageStore->requirePage($orderPage->id())));
        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, $deadline));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $this->assertNotNull($this->entries($orderPage)[0]['payloadPrunedAt']);
    }

    public function testInFlightDeliveryCanRecordSuccessAfterItsExpiredPayloadWasPruned(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function (OrderPage $order, LifecycleEvent $lifecycleEvent) use (&$calls): void {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('Intentional listener failure');
                }

                $orderPageStore = new OrderPageStore($order->kirby());
                $entry = OrderData::map(OrderData::list($orderPageStore->data($order)['lifecycleDeliveries'])[0]);
                // Cleanup can commit while an already admitted listener runs outside the lock.
                $orderPageStore->pruneLifecycleDeliveryPayloads($lifecycleEvent->pageUuid(), OrderData::date($entry['expiresAt']));
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $orderHookDispatcher->retryFailed($orderPageUuid, $deliveryId);
        $orderPage = (new OrderPageStore($this->kirby))->requirePage($orderPage->id());
        $pruned = $this->entries($orderPage)[0];
        $this->assertSame('delivered', $pruned['status']);
        $this->assertSame(2, $pruned['attempts']);
        $this->assertNull($pruned['errorCode']);
        $this->assertArrayNotHasKey('orderSnapshot', OrderData::map($pruned['event']));
        $this->assertNotNull($pruned['payloadPrunedAt']);
        $orderHookDispatcher->retryFailed($orderPageUuid, $deliveryId);
        $this->assertSame(2, $calls);
    }

    public function testExpiredDeliveryCannotInvokeHooksOrExtendItsRetryWindow(): void
    {
        $attempts = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$attempts): void {
                $attempts++;
                throw new RuntimeException('Intentional listener failure');
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $entry = $this->entries($orderPage)[0];
        $createdAt = OrderData::date($entry['createdAt']);
        $expiresAt = OrderData::date($entry['expiresAt']);
        $this->assertEquals($createdAt->modify('+30 days'), $expiresAt);
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $orderPageStore = new OrderPageStore($this->kirby);
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);

        $result = $orderHookDispatcher->retryFailed(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $expiresAt->modify('-1 second'));
        $this->assertFalse($result->isDelivered());
        $this->assertSame(LifecycleErrorCode::LISTENER_FAILED, $result->errorCode());
        $beforeExpiry = $this->entries($orderPageStore->requirePage($orderPage->id()))[0];
        $this->assertSame(2, $beforeExpiry['attempts']);
        $this->assertSame($entry['expiresAt'], $beforeExpiry['expiresAt']);

        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $orderHookDispatcher->retryFailed(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $expiresAt)->errorCode());
        $orderHookDispatcher->retryFailed(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $expiresAt->modify('+1 day'));
        $this->assertSame(2, $attempts);
        $this->assertSame($beforeExpiry, $this->entries($orderPageStore->requirePage($orderPage->id()))[0]);
    }

    public function testBackwardClockMovementDoesNotPreventAnEligibleRetry(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$calls): void {
                $calls++;
                throw new RuntimeException('Intentional listener failure');
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        $attemptedAt = OrderData::date($entry['lastAttemptAt'])->modify('+10 seconds');
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderHookDispatcher->retryFailed(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $attemptedAt);
        $before = $this->entries($orderPageStore->requirePage($orderPage->id()))[0];

        $orderHookDispatcher->retryFailed(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $attemptedAt->modify('-5 seconds'));
        $after = $this->entries($orderPageStore->requirePage($orderPage->id()))[0];

        $this->assertSame(3, $calls);
        $this->assertSame(3, $after['attempts']);
        $this->assertSame($before['lastAttemptAt'], $after['lastAttemptAt']);
        $this->assertSame($entry['createdAt'], $after['createdAt']);
        $this->assertSame($entry['expiresAt'], $after['expiresAt']);
        $this->assertSame($entry['event'], $after['event']);
        $this->assertSame('failed', $after['status']);
    }

    public function testDeadlineCrossedDuringReloadCannotInvokeTheHook(): void
    {
        $attempts = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$attempts): void {
                $attempts++;
                throw new RuntimeException('Intentional listener failure');
            },
        ]);
        $orderPage = $this->createOrder();
        $entries = $this->entries($orderPage);
        $expiresAt = OrderData::date(OrderData::timestamp(new DateTimeImmutable('+2 seconds')));
        // A near deadline in disposable storage avoids waiting for the real retention period; normal updates cannot edit it.
        $entries[0]['createdAt'] = OrderData::timestamp($expiresAt->modify('-30 days'));
        $entries[0]['expiresAt'] = OrderData::timestamp($expiresAt);
        $orderPage->version('latest')->update(['lifecycleDeliveries' => Yaml::encode($entries)], 'default');
        /** @var Closure(App, ModelWithContent): Storage $nativeStorage */
        $nativeStorage = $this->kirby->component('storage');
        $delayed = false;
        $this->kirby->extend(['components' => ['storage' => static function (App $kirby, ModelWithContent $model) use ($nativeStorage, $expiresAt, &$delayed): Storage {
            if ($model instanceof OrderPage && $delayed === false) {
                $delayed = true;

                while (new DateTimeImmutable() < $expiresAt) {
                    usleep(10000);
                }
            }

            return $nativeStorage($kirby, $model);
        }]]);
        $this->assertLessThan($expiresAt, new DateTimeImmutable());
        $deliveryId = OrderData::string(OrderData::map($entries[0]['event'])['deliveryId']);
        $result = (new OrderHookDispatcher($this->kirby))->retryFailed(self::uuidString($orderPage), $deliveryId);
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $result->errorCode());

        $this->assertTrue($delayed);
        $this->assertSame(1, $attempts);
        $this->assertSame($entries, $this->entries((new OrderPageStore($this->kirby))->requirePage($orderPage->id())));
    }

    public function testCreationSnapshotIncludesNativeDefaultsAndBeforeHookEdits(): void
    {
        $observed = null;
        $atWrite = null;
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            hooks: [
                'programmatordev.stripe-checkout.order.fields' => function (): array {
                    return ['note' => 'Initial note'];
                },
                // Kirby binds hook arguments by name. Native page.create hooks receive $page even for an OrderPage.
                'page.create:before' => function (Page $page): Page {
                    return $page instanceof OrderPage
                        ? $page->clone(['content' => [...$page->content('default')->toArray(), 'note' => 'Native hook note']])
                        : $page;
                },
                'page.create:after' => function (Page $page) use (&$atWrite): void {
                    if ($page instanceof OrderPage) {
                        // Intent must already be persisted before after hooks or lifecycle dispatch, not repaired by a subsequent write.
                        $atWrite = (new OrderPageStore($page->kirby()))->data($page);
                        $page->update(['note' => 'Later edit']);
                    }
                },
                'programmatordev.stripe-checkout.order.created' => function (LifecycleEvent $lifecycleEvent) use (&$observed): void {
                    $observed = $lifecycleEvent;
                },
            ],
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writePageBlueprint('stripe-checkout-order', [
                    'extends' => 'programmatordev/stripe-checkout/pages/order',
                    'tabs' => ['custom' => ['fields' => [
                        'note' => ['type' => 'text'],
                        'source' => [
                            'type' => 'text',
                            'default' => 'Storefront',
                        ],
                    ]]],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        $orderPage = $this->createOrder();
        $this->assertInstanceOf(LifecycleEvent::class, $observed);
        $this->assertIsArray($atWrite);
        $entry = OrderData::map(OrderData::list($atWrite['lifecycleDeliveries'])[0]);
        $this->assertSame('pending', $entry['status']);
        $this->assertSame(0, $entry['attempts']);
        $this->assertEquals($observed->toArray(), $entry['event']);
        $this->assertSame('Native hook note', $observed->orderSnapshot()['note']);
        $this->assertSame('Storefront', $observed->orderSnapshot()['source']);
        $this->assertSame('Later edit', $orderPage->content('default')->data()['note']);
    }

    public function testBeforeHookCannotChangeCanonicalCreationFacts(): void
    {
        $this->restart([
            'page.create:before' => function (Page $page): Page {
                return $page instanceof OrderPage
                    ? $page->clone(['content' => [...$page->content('default')->toArray(), 'languagecode' => 'pt']])
                    : $page;
            },
        ]);

        try {
            $this->createOrder();
            $this->fail('Expected canonical before-hook changes to be rejected.');
        } catch (OrderStorageException $error) {
            $this->assertSame('persistence.verify_failed', $error->errorCode());
            $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        }
    }

    public function testNativeAfterCreateFailureDoesNotHideTheCommittedOrder(): void
    {
        $observed = [];
        $this->restart([
            'page.create:after' => function (Page $page): void {
                if ($page instanceof OrderPage) {
                    throw new RuntimeException('Private native callback error');
                }
            },
            'programmatordev.stripe-checkout.order.created' => function (LifecycleEvent $lifecycleEvent) use (&$observed): void {
                $observed[] = $lifecycleEvent;
            },
        ]);
        $orderPage = $this->createOrder();
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(1, $observed);
        $this->assertSame(self::uuidString($orderPage), $observed[0]->pageUuid());
        $this->assertSame('delivered', $this->entries($orderPage)[0]['status']);
    }

    /** @param array<string, string> $fields */
    #[DataProvider('postCreationMutations')]
    public function testPostCommitRecoveryStillRejectsChangedCanonicalContent(array $fields, string $errorCode): void
    {
        $observed = false;
        $this->restart([
            'page.create:after' => function (Page $page) use ($fields): void {
                if ($page instanceof OrderPage) {
                    $page->version('latest')->update($fields, 'default');
                    throw new RuntimeException('Private native callback error');
                }
            },
            'programmatordev.stripe-checkout.order.created' => function () use (&$observed): void {
                $observed = true;
            },
        ]);

        try {
            $this->createOrder();
            $this->fail('Expected invalid stored content to be rejected.');
        } catch (OrderStorageException $error) {
            $this->assertSame($errorCode, $error->errorCode());
            $this->assertFalse($observed);
        }
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function postCreationMutations(): iterable
    {
        yield 'invalid content' => [['subtotal' => 'broken'], 'persistence.content_invalid'];
        yield 'valid but changed facts' => [['languagecode' => 'pt'], 'persistence.verify_failed'];
    }

    public function testCreationRecoveryNeverAdoptsACollidingOrder(): void
    {
        $orderPage = $this->createOrder();
        $orderPageStore = new OrderPageStore($this->kirby);
        $before = $orderPageStore->data($orderPage);
        $generator = Uuid::$generator;
        Uuid::$generator = static fn(): string => $orderPage->slug();

        try {
            $this->createOrder();
            $this->fail('Expected the collision to be rejected.');
        } catch (OrderStorageException $error) {
            $this->assertSame('persistence.write_failed', $error->errorCode());
            $this->assertSame($before, $orderPageStore->data($orderPageStore->requirePage($orderPage->id())));
            $this->assertCount(1, $orderPageStore->orders());
        } finally {
            Uuid::$generator = $generator;
        }
    }

    public function testHookBookkeepingPreservesOrderTimeAndStorefrontCache(): void
    {
        $fail = true;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$fail): void {
                /** @var bool $fail Changed between delivery attempts. */
                if ($fail) {
                    throw new RuntimeException('Retry later');
                }
            },
        ], options: ['cache' => ['pages' => ['active' => true]]]);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $this->createOrder();
        $before = $orderPageStore->data($orderPage);
        $entry = $this->entries($orderPage)[0];
        $cache = $this->kirby->cache('pages');
        $cache->set('order-summary', 'unchanged');
        $fail = false;
        $lifecycleEventData = OrderData::map($entry['event']);
        (new OrderHookDispatcher($this->kirby))->retryFailed(self::uuidString($orderPage), OrderData::text($lifecycleEventData['deliveryId']));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $after = $orderPageStore->data($orderPage);
        $retried = $this->entries($orderPage)[0];
        $this->assertSame('unchanged', $cache->get('order-summary'));
        $this->assertSame($before['updatedAt'], $after['updatedAt']);
        $this->assertSame('delivered', $retried['status']);
        $this->assertSame(2, $retried['attempts']);
        $this->assertSame($entry['event'], $retried['event']);
    }

    public function testCreationHookRunsAfterPersistenceWithoutImpersonationOrWriteLock(): void
    {
        $observed = [];
        $this->restart([
            'programmatordev.stripe-checkout.order.fields' => fn(): array => ['note' => 'Initial'],
            'programmatordev.stripe-checkout.order.created' => function (Page $order, LifecycleEvent $lifecycleEvent) use (&$observed): void {
                $orderPageStore = new OrderPageStore($order->kirby());
                $observed = [
                    'exists' => $orderPageStore->order($lifecycleEvent->pageUuid()) !== null,
                    'user' => $order->kirby()->user(),
                    'event' => $lifecycleEvent,
                ];
                $orderPageStore->updateCustomFields($order->id(), ['note' => 'From hook'], null);
            },
        ]);
        $orderPage = $this->createOrder();
        $entry = $this->entries($orderPage)[0];
        $this->assertTrue($observed['exists']);
        $this->assertNull($observed['user']);
        $this->assertInstanceOf(LifecycleEvent::class, $observed['event']);
        $this->assertSame('Initial', $observed['event']->orderSnapshot()['note']);
        $this->assertSame('From hook', $orderPage->content('default')->data()['note']);
        $this->assertSame('delivered', $entry['status']);
        $this->assertSame(1, $entry['attempts']);
        $this->assertNull($entry['errorCode']);
        $this->assertArrayNotHasKey('lifecycleDeliveries', $observed['event']->orderSnapshot());
    }

    public function testFailedHooksDoNotSuppressOtherOrdersAndRetryKeepsOriginalFacts(): void
    {
        $fail = true;
        $observed = [];
        $this->restart([
            // A delivery retry must preserve timestamp-like strings and line breaks in the original custom fields.
            'programmatordev.stripe-checkout.order.fields' => fn(): array => [
                'pickup' => '2026-09-12T11:00:00Z',
                'note' => "Collect at reception\nAsk for the tickets",
            ],
            'programmatordev.stripe-checkout.order.created' => function (Page $order, LifecycleEvent $lifecycleEvent) use (&$fail, &$observed): void {
                $observed[] = [
                    'event' => $lifecycleEvent,
                    'checkoutStatus' => $order->content('default')->data()['checkoutstatus'],
                ];

                /** @var bool $fail Changed between delivery attempts. */
                if ($fail) {
                    throw new RuntimeException('secret-and-customer-data-must-not-be-saved');
                }
            },
        ]);
        $first = $this->createOrder();
        $firstPageUuid = self::uuidString($first);
        $second = $this->createOrder();
        $initial = $observed;
        $this->assertCount(2, $initial);
        $entry = $this->entries($first)[0];
        $this->assertSame('failed', $entry['status']);
        $this->assertSame('failed', $this->entries($second)[0]['status']);
        $this->assertStringNotContainsString('secret-and-customer', OrderData::json($entry));
        $check = (new LocalDiagnostics($this->kirby))->report()->check('lifecycle');

        $this->assertNotNull($check);
        $this->assertSame('2', $check->context()['failed']);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->update($firstPageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ]);
        $fail = false;
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $lifecycleEventData = OrderData::map($entry['event']);
        $deliveryId = OrderData::text($lifecycleEventData['deliveryId']);
        $this->assertTrue($orderHookDispatcher->retryFailed($firstPageUuid, $deliveryId)->isDelivered());
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $orderHookDispatcher->retryFailed($firstPageUuid, $deliveryId)->errorCode());
        $this->assertCount(3, $observed);
        $retriedEvent = $observed[2]['event'];
        $this->assertEquals($initial[0]['event'], $retriedEvent);
        $this->assertSame('open', $observed[2]['checkoutStatus']);
        $orderSnapshot = $retriedEvent->orderSnapshot();
        $this->assertSame('2026-09-12T11:00:00Z', $orderSnapshot['pickup']);
        $this->assertSame("Collect at reception\nAsk for the tickets", $orderSnapshot['note']);

        $retried = $this->entries($orderPageStore->requirePage($first->id()))[0];
        $this->assertSame(2, $retried['attempts']);
        $this->assertSame('delivered', $retried['status']);
        $this->assertSame($entry['event'], $retried['event']);
        $this->assertSame($entry['expiresAt'], $retried['expiresAt']);
    }

    public function testTransitionDeliveryIsAtomicDeduplicatedAndKeepsTriggerContext(): void
    {
        $observed = [];
        $this->restart([
            'programmatordev.stripe-checkout.session.created' => function (LifecycleEvent $lifecycleEvent) use (&$observed): void {
                $observed[] = $lifecycleEvent;
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $reduce = static fn(array $data): array => [
            ...OrderData::map($data),
            'checkoutStatus' => 'open',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutOpenedAt' => $data['createdAt'],
        ];
        $events = static fn(array $before, array $after): array => isset($before['stripeCheckoutSessionId']) === false && isset($after['stripeCheckoutSessionId'])
            ? [new LifecycleNotification(LifecycleEventType::SessionCreated)] : [];
        $orderPageStore->update($orderPageUuid, $reduce, $events, 'checkout.session.completed', 'evt_test');
        $orderPage = $orderPageStore->update($orderPageUuid, $reduce, $events, 'checkout.session.completed', 'evt_test');
        $this->assertCount(1, $observed);
        $this->assertCount(2, $this->entries($orderPage));
        $this->assertSame(2, $observed[0]->revision());
        $this->assertSame('evt_test', $observed[0]->triggerId());
        $this->assertSame('checkout.session.completed', $observed[0]->triggerType());
        $this->expectException(OrderDataException::class);
        $orderPageStore->update($orderPageUuid, static function (array $data): array {
            unset($data['lifecycleDeliveries']);

            return $data;
        });
    }

    public function testDeliveryActivatesInitiatingLanguageAndRestoresCallerAfterFailure(): void
    {
        $languages = [
            [
                'code' => 'en',
                'name' => 'English',
                'default' => true,
                'locale' => 'en_US',
            ],
            [
                'code' => 'pt',
                'name' => 'Português',
                'locale' => 'pt_PT',
            ],
        ];
        $observed = [];
        $fail = true;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function (Page $order) use (&$observed, &$fail): void {
                $observed[] = $order->kirby()->languageCode();

                /** @var bool $fail Changed between delivery attempts. */
                if ($fail) {
                    throw new RuntimeException('Failed');
                }
            },
        ], $languages);
        $this->kirby->setCurrentLanguage('en');
        $orderPage = $this->createOrder('pt');
        $orderPageUuid = self::uuidString($orderPage);
        $this->assertSame('en', $this->kirby->languageCode());
        $entry = $this->entries($orderPage)[0];
        $lifecycleEventData = OrderData::map($entry['event']);
        (new OrderHookDispatcher($this->kirby))->retryFailed($orderPageUuid, OrderData::text($lifecycleEventData['deliveryId']));
        $initialLanguages = $observed;
        $this->assertSame(['pt', 'pt'], $initialLanguages);
        $this->assertSame('en', $this->kirby->languageCode());
        $this->assertNull($orderPage->version('latest')->read('pt'));
        $this->kirby->languages(false)->remove('pt');
        $fail = false;
        $result = (new OrderHookDispatcher($this->kirby))->retryFailed($orderPageUuid, OrderData::text($lifecycleEventData['deliveryId']));
        $this->assertTrue($result->isDelivered());
        $this->assertSame(['pt', 'pt', 'en'], $observed);
        $this->assertSame('en', $this->kirby->languageCode());
    }

    public function testManualRetryRejectsPendingDeliveredMissingAndPrunedDeliveriesWithoutChangingHistory(): void
    {
        $pending = [];
        $this->restart([
            'page.create:after' => function (Page $page) use (&$pending): void {
                if ($page instanceof OrderPage) {
                    $pending = (new OrderPageStore($page->kirby()))->data($page)['lifecycleDeliveries'];
                }
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderHookDispatcher = new OrderHookDispatcher($this->kirby);
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $orderHookDispatcher->retryFailed($orderPageUuid, $deliveryId)->errorCode());
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_FOUND, $orderHookDispatcher->retryFailed($orderPageUuid, 'missing-delivery')->errorCode());
        $this->assertSame([$entry], $this->entries($orderPageStore->requirePage($orderPage->id())));

        // Restore the actual initial intent in disposable storage to represent a process exit before automatic admission.
        $orderPage->version('latest')->update(['lifecycleDeliveries' => Yaml::encode($pending)], 'default');
        $before = $orderPageStore->data($orderPageStore->requirePage($orderPage->id()));
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $orderHookDispatcher->retryFailed($orderPageUuid, $deliveryId)->errorCode());
        $this->assertSame($before, $orderPageStore->data($orderPageStore->requirePage($orderPage->id())));
        $orderHookDispatcher->dispatch($orderPageUuid, $deliveryId);
        $this->assertSame('delivered', $this->entries($orderPageStore->requirePage($orderPage->id()))[0]['status']);

        $this->assertSame(1, $orderPageStore->pruneLifecycleDeliveryPayloads($orderPageUuid, OrderData::date($entry['expiresAt'])));
        $orderPage = $orderPageStore->requirePage($orderPage->id());
        $before = $orderPageStore->data($orderPage);
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $orderHookDispatcher->retryFailed($orderPageUuid, $deliveryId)->errorCode());
        $this->assertSame($before, $orderPageStore->data($orderPageStore->requirePage($orderPage->id())));
    }

    public function testManualRetryRunsOutsideTheLockAndRejectsRecursiveInvocation(): void
    {
        $calls = 0;
        $recursiveErrorCode = null;
        $user = null;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function (OrderPage $order, LifecycleEvent $lifecycleEvent) use (&$calls, &$recursiveErrorCode, &$user): void {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('Initial failure');
                }

                $user = $order->kirby()->user();
                $recursiveErrorCode = (new OrderHookDispatcher($order->kirby()))->retryFailed($lifecycleEvent->pageUuid(), $lifecycleEvent->deliveryId())->errorCode();
                (new OrderPageStore($order->kirby()))->updateCustomFields($order->id(), ['note' => 'Manual retry'], null);
            },
        ]);
        $orderPage = $this->createOrder();
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        $this->kirby->extend(['options' => [
            'programmatordev.stripe-checkout.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 0,
        ]]);
        $result = (new OrderHookDispatcher($this->kirby))->retryFailed(self::uuidString($orderPage), $deliveryId);
        $orderPage = (new OrderPageStore($this->kirby))->requirePage($orderPage->id());
        $this->assertTrue($result->isDelivered());
        $this->assertNull($result->errorCode());
        $this->assertSame(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE, $recursiveErrorCode);
        $this->assertNull($user);
        $this->assertSame(2, $calls);
        $this->assertSame(2, $this->entries($orderPage)[0]['attempts']);
        $this->assertSame($entry['expiresAt'], $this->entries($orderPage)[0]['expiresAt']);
        $this->assertSame('Manual retry', $orderPage->content('default')->data()['note']);
    }

    public function testConcurrentRecordedSuccessWinsOverTheManualListenerFailure(): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function (OrderPage $order, LifecycleEvent $lifecycleEvent) use (&$calls): void {
                $calls++;

                if ($calls === 2) {
                    // Another admitted process can commit its successful outcome while this listener is still running.
                    (new OrderPageStore($order->kirby()))->update($lifecycleEvent->pageUuid(), static function (array $data) use ($lifecycleEvent): array {
                        /** @var list<array<string, mixed>> $entries */
                        $entries = $data['lifecycleDeliveries'];

                        foreach ($entries as &$entry) {
                            if (OrderData::map($entry['event'])['deliveryId'] === $lifecycleEvent->deliveryId()) {
                                $entry['status'] = 'delivered';
                                $entry['errorCode'] = null;
                            }
                        }

                        $data['lifecycleDeliveries'] = $entries;

                        return $data;
                    });
                }

                throw new RuntimeException('Listener failed');
            },
        ]);
        $orderPage = $this->createOrder();
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        $result = (new OrderHookDispatcher($this->kirby))->retryFailed(self::uuidString($orderPage), $deliveryId);
        $this->assertTrue($result->isDelivered());
        $this->assertNull($result->errorCode());
        $orderPage = (new OrderPageStore($this->kirby))->requirePage($orderPage->id());
        $this->assertSame('delivered', $this->entries($orderPage)[0]['status']);
        $this->assertNull($this->entries($orderPage)[0]['errorCode']);
    }

    #[DataProvider('retryWriteFailures')]
    public function testManualRetryReportsStorageFailureWithoutClaimingRecordedSuccess(bool $failAfterInvocation, int $expectedCalls, int $expectedAttempts): void
    {
        $calls = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.created' => function () use (&$calls): void {
                $calls++;

                if ($calls === 1) {
                    throw new RuntimeException('Initial failure');
                }
            },
        ]);
        $orderPage = $this->createOrder();
        $orderPageStore = new OrderPageStore($this->kirby);
        $entry = $this->entries($orderPage)[0];
        $deliveryId = OrderData::string(OrderData::map($entry['event'])['deliveryId']);
        /** @var Closure(App, ModelWithContent): Storage $nativeStorage */
        $nativeStorage = $this->kirby->component('storage');
        $beforeWrite = static function () use (&$calls, $failAfterInvocation): void {
            if ($failAfterInvocation === false || $calls === 2) {
                throw new RuntimeException('PRIVATE_FAILURE_CANARY');
            }
        };
        $this->kirby->extend(['components' => ['storage' => static function (App $kirby, ModelWithContent $model) use ($nativeStorage, $beforeWrite): Storage {
            if ($model instanceof OrderPage === false) {
                return $nativeStorage($kirby, $model);
            }

            // Kirby reconstructs storage by class when cloning a model; retain the failure callback across those instances.
            $storage = new class ($model) extends PlainTextStorage {
                public static Closure $beforeWrite;

                protected function write(VersionId $versionId, Language $language, array $fields): void
                {
                    (self::$beforeWrite)();
                    parent::write($versionId, $language, $fields);
                }
            };
            $storage::$beforeWrite = $beforeWrite;

            return $storage;
        }]]);

        try {
            $result = (new OrderHookDispatcher($this->kirby))->retryFailed(self::uuidString($orderPage), $deliveryId);
        } finally {
            $this->kirby->extend(['components' => ['storage' => $nativeStorage]]);
        }

        $this->assertFalse($result->isDelivered());
        $this->assertSame(PersistenceErrorCode::WRITE_FAILED, $result->errorCode());
        $this->assertSame($expectedCalls, $calls);
        $after = $this->entries($orderPageStore->requirePage($orderPage->id()))[0];
        $this->assertSame($expectedAttempts, $after['attempts']);
        $this->assertSame('failed', $after['status']);
        $this->assertSame($entry['event'], $after['event']);
        $this->assertSame($entry['expiresAt'], $after['expiresAt']);
    }

    /** @return iterable<string, array{bool, int, int}> */
    public static function retryWriteFailures(): iterable
    {
        yield 'admission' => [false, 1, 1];
        yield 'outcome' => [true, 2, 2];
    }

    public function testExpiredOrderUsesIncompleteRetentionWhenCompletedUnpaidCleanupIsDisabled(): void
    {
        $this->restart([], options: ['programmatordev.stripe-checkout' => ['settings' => [
            'cleanupIncompleteOrders' => true,
            'cleanupUnpaidOrders' => false,
        ]]]);
        $orderPage = $this->createOrder();
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageUuid = self::uuidString($orderPage);
        $createdAt = OrderData::date($orderPageStore->data($orderPage)['createdAt']);
        $orderPageStore->update($orderPageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'expired',
            'checkoutExpiredAt' => $data['createdAt'],
            'stripeCheckoutSessionId' => 'opaque-session',
            'stripeShippingRateIds' => [],
        ]);
        /** @var array<string, mixed> $options */
        $options = $this->kirby->options();
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings($options));
        $eligibleAt = $createdAt->add(new DateInterval('P7D'));
        $this->assertFalse($orderPageStore->deleteEligible(orderPageUuid: $orderPageUuid, policy: $policy, now: $eligibleAt->sub(new DateInterval('PT1S'))));
        $this->assertNotNull($orderPageStore->order($orderPageUuid));
        $this->assertTrue($orderPageStore->deleteEligible(orderPageUuid: $orderPageUuid, policy: $policy, now: $eligibleAt));
        $this->assertNull($orderPageStore->order($orderPageUuid));
    }

    #[DataProvider('manualDeletionStates')]
    public function testManualDeletionBypassesCleanupSettingsAfterTheSafetyWindowForTerminalUnpaidOrders(string $checkoutStatus, string $paymentStatus): void
    {
        $this->restart([], options: ['programmatordev.stripe-checkout' => ['settings' => [
            'cleanupIncompleteOrders' => false,
            'cleanupUnpaidOrders' => false,
        ]]]);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $orderPageStore->update($orderPageUuid, static function (array $data) use ($checkoutStatus, $paymentStatus): array {
            $data['checkoutStatus'] = $checkoutStatus;
            $data['paymentStatus'] = $paymentStatus;
            $timestamp = match ($checkoutStatus) {
                'creation_failed' => 'creationFailedAt',
                'expired' => 'checkoutExpiredAt',
                'complete' => 'checkoutCompletedAt',
                default => throw new \LogicException('Unknown test status.'),
            };
            $data[$timestamp] = $data['createdAt'];

            if ($checkoutStatus !== 'creation_failed') {
                $data['stripeCheckoutSessionId'] = 'cs_test';
                $data['stripeShippingRateIds'] = [];
            }

            if ($checkoutStatus === 'complete') {
                $data = [
                    ...$data,
                    'paymentFailedAt' => $data['createdAt'],
                    'discountTotal' => '0',
                    'customFields' => [],
                    'discounts' => [],
                    'shippingTotal' => '0',
                    'taxTotal' => '0',
                    'total' => '16.00',
                ];
            }

            return $data;
        });
        /** @var array<string, mixed> $options */
        $options = $this->kirby->options();
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings($options));
        $createdAt = OrderData::date($orderPageStore->data($orderPage)['createdAt']);
        $this->assertFalse($orderPageStore->deleteEligible($orderPageUuid, $policy, $createdAt->modify('+1 day')));
        $this->assertFalse($orderPageStore->deleteManually(
            orderPageUuid: $orderPageUuid,
            checkedAt: $createdAt->modify('+23 hours 59 minutes 59 seconds'),
        ));
        $this->assertNotNull($orderPageStore->order($orderPageUuid));
        $this->assertTrue($orderPageStore->deleteManually(
            orderPageUuid: $orderPageUuid,
            checkedAt: $createdAt->modify('+1 day'),
        ));
        $this->assertNull($orderPageStore->order($orderPageUuid));
    }

    /** @return iterable<string, array{string, string}> */
    public static function manualDeletionStates(): iterable
    {
        yield 'creation failed' => ['creation_failed', 'unpaid'];
        yield 'expired' => ['expired', 'unpaid'];
        yield 'complete failed' => ['complete', 'failed'];
    }

    #[DataProvider('deletionModes')]
    public function testEligibleDeletionUsesNativePageAndKeepsOnlySanitizedOutcome(bool $manual): void
    {
        $observed = [];
        $this->restart([
            'programmatordev.stripe-checkout.order.fields' => fn(): array => ['note' => 'Private customer note'],
            'programmatordev.stripe-checkout.order.deleted' => function (Page $order, LifecycleEvent $lifecycleEvent) use (&$observed): void {
                $observed = [
                    'found' => (new OrderPageStore($order->kirby()))->order($lifecycleEvent->pageUuid()),
                    'note' => $order->content('default')->data()['note'],
                    'user' => $order->kirby()->user(),
                    'event' => $lifecycleEvent,
                ];
                throw new RuntimeException('Private error');
            },
        ]);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageUuid = self::uuidString($this->createOrder());
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $future = new DateTimeImmutable('+8 days');
        $this->assertFalse($orderPageStore->deleteManually($orderPageUuid, $future));
        $orderPageStore->update($orderPageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_failed',
            'creationFailedAt' => $data['createdAt'],
        ]);
        $this->assertFalse($orderPageStore->deleteEligible($orderPageUuid, $policy, new DateTimeImmutable()));
        $deleted = $manual
            ? $orderPageStore->deleteManually(orderPageUuid: $orderPageUuid, checkedAt: $future)
            : $orderPageStore->deleteEligible($orderPageUuid, $policy, $future);
        $this->assertTrue($deleted);
        $this->assertNull($observed['found']);
        $this->assertNull($observed['user']);
        $this->assertSame('Private customer note', $observed['note']);
        $this->assertInstanceOf(LifecycleEvent::class, $observed['event']);
        $this->assertSame(LifecycleEventType::OrderDeleted, $observed['event']->type());
        $outcome = Data::read($this->kirby->root('site') . '/storage/stripe-checkout/lifecycle-last-deletion.json');
        $this->assertSame('failed', $outcome['status']);
        $this->assertSame(['deliveryId', 'occurredAt', 'status', 'errorCode'], array_keys($outcome));
        $this->assertStringNotContainsString('Private', json_encode($outcome, JSON_THROW_ON_ERROR));
        $this->assertTrue((new OrderHookDispatcher($this->kirby))->hasFailedDeletionDelivery());
        $this->assertCount(0, $orderPageStore->orders());
    }

    /** @return iterable<string, array{bool}> */
    public static function deletionModes(): iterable
    {
        yield 'manual' => [true];
        yield 'automatic policy' => [false];
    }

    #[DataProvider('nativeDeletionFailureStages')]
    public function testManualDeletionDistinguishesNativeFailureBeforeAndAfterCommit(string $stage, bool $committed): void
    {
        $deletedNotifications = 0;
        $this->restart([
            'programmatordev.stripe-checkout.order.deleted' => function () use (&$deletedNotifications): void {
                $deletedNotifications++;
            },
        ]);
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPage = $this->createOrder();
        $orderPageUuid = self::uuidString($orderPage);
        $orderPageStore->update($orderPageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'creation_failed',
            'creationFailedAt' => $data['createdAt'],
        ]);
        $future = OrderData::date($orderPageStore->data($orderPage)['createdAt'])->modify('+1 day');
        $this->kirby->extend(['hooks' => [
            'page.delete:' . $stage => function (): void {
                throw new RuntimeException('PRIVATE_FAILURE_CANARY');
            },
        ]]);

        try {
            $this->assertTrue($orderPageStore->deleteManually(orderPageUuid: $orderPageUuid, checkedAt: $future));
            $this->assertTrue($committed);
        } catch (OrderStorageException $error) {
            $this->assertFalse($committed);
            $this->assertSame(PersistenceErrorCode::WRITE_FAILED, $error->errorCode());
        }

        $this->assertSame($committed ? 1 : 0, $deletedNotifications);
        $this->assertSame($committed, $orderPageStore->order($orderPageUuid) === null);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function nativeDeletionFailureStages(): iterable
    {
        yield 'before commit' => ['before', false];
        yield 'after commit' => ['after', true];
    }

    public function testOrdinaryDeletionStillCannotUseTheInternalOperation(): void
    {
        $this->restart([]);
        $orderPage = $this->createOrder();
        $this->expectException(PermissionException::class);
        $orderPage->deleteStoredOrder();
    }

    public function testSuccessfulPaymentDefeatsAnEarlierUnpaidCleanupCandidate(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageUuid = self::uuidString($this->createOrder());
        $failed = $orderPageStore->update($orderPageUuid, static fn(array $data): array => [
            ...$data,
            'checkoutStatus' => 'complete',
            'paymentStatus' => 'failed',
            'stripeCheckoutSessionId' => 'cs_test',
            'stripeShippingRateIds' => [],
            'checkoutCompletedAt' => $data['createdAt'],
            'paymentFailedAt' => $data['createdAt'],
            'discountTotal' => '0',
            'customFields' => [],
            'discounts' => [],
            'shippingTotal' => '0',
            'taxTotal' => '0',
            'total' => '16.00',
        ]);
        $policy = new RetentionPolicy((new ConfigurationResolver())->settings([]));
        $future = new DateTimeImmutable('+31 days');
        $this->assertTrue($policy->isEligible($orderPageStore->data($failed), $future));
        $orderPageStore->update($orderPageUuid, static fn(array $data): array => [
            ...$data,
            'paymentStatus' => 'paid',
            'paidAt' => $data['createdAt'],
        ]);
        $this->assertFalse($orderPageStore->deleteEligible($orderPageUuid, $policy, $future));
        $this->assertFalse($orderPageStore->deleteManually($orderPageUuid));
        $this->assertNotNull($orderPageStore->order($orderPageUuid));
    }

    #[DataProvider('invalidDeliveries')]
    public function testRejectsCorruptPersistedDeliveryFacts(string $mutation): void
    {
        $orderPage = $this->createOrder();
        $data = (new OrderPageStore($this->kirby))->data($orderPage);
        $entries = $this->entries($orderPage);
        $lifecycleEventData = OrderData::map($entries[0]['event']);

        switch ($mutation) {
            case 'foreign order':
                $lifecycleEventData['pageUuid'] = 'page://other';
                break;
            case 'event time':
                $lifecycleEventData['occurredAt'] = '2020-01-01T00:00:00Z';
                break;
            case 'nested ledger':
                $snapshot = OrderData::map($lifecycleEventData['orderSnapshot']);
                $snapshot['lifecycleDeliveries'] = [];
                $lifecycleEventData['orderSnapshot'] = $snapshot;
                break;
            case 'raw provider data':
                $lifecycleEventData['rawEvent'] = ['secret' => 'not allowed'];
                break;
            case 'invalid attempts':
                $entries[0]['attempts'] = -1;
                break;
            case 'exception text':
                $entries[0]['errorCode'] = 'Sensitive error message';
                break;
            case 'duplicate id':
                $entries[] = $entries[0];
                break;
        }

        $entries[0]['event'] = $lifecycleEventData;
        $data['lifecycleDeliveries'] = $entries;
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidDeliveries(): iterable
    {
        $mutations = ['foreign order', 'event time', 'nested ledger', 'raw provider data', 'invalid attempts', 'exception text', 'duplicate id'];

        foreach ($mutations as $mutation) {
            yield $mutation => [$mutation];
        }
    }

    /** @return list<array<string, mixed>> */
    private function entries(OrderPage $orderPage): array
    {
        return array_map(OrderData::map(...), OrderData::list((new OrderPageStore($this->kirby))->data($orderPage)['lifecycleDeliveries']));
    }

    /**
     * @param array<string, callable> $hooks
     * @param list<array<string, mixed>>|null $languages
     * @param array<string, mixed> $options
     */
    private function restart(array $hooks, ?array $languages = null, array $options = []): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: $options, hooks: $hooks, languages: $languages, impersonate: null);
        $this->kirby = $this->environment->app();
    }

    private function createOrder(?string $languageCode = null): OrderPage
    {
        $price = Money::of('16', 'EUR');
        $product = new Product('product', 'Product', false, new Price($price));
        $orderUuid = Uuid::generate();
        $orderCreationContext = new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: (new OrderNumberFormatter())->format($orderUuid),
            lineItems: [InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product))],
            currency: 'EUR',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: $languageCode,
            uiMode: UiMode::Hosted,
        );
        $createdAt = new DateTimeImmutable();

        return (new OrderPageStore($this->kirby))->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: 'guest',
            ),
            createdAt: $createdAt,
        );
    }
}
