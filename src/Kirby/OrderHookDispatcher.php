<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Events;
use Kirby\Cms\Page;
use Kirby\Data\Data;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\DeliveryResult;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEvent;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use Throwable;

/** @internal Invokes native hooks after commits; failures never undo order state. */
final class OrderHookDispatcher
{
    /** @var array<string, true> Request-local recursion guard, not a cross-process delivery lock. */
    private static array $active = [];

    public function __construct(private readonly App $kirby) {}

    /**
     * Attempts pending/failed deliveries after canonical commits; observer failures remain isolated.
     * An explicit attempt time supports deterministic checks; otherwise it is resolved after the locked reload.
     */
    public function dispatch(string $orderPageUuid, string $deliveryId, ?DateTimeImmutable $attemptedAt = null): void
    {
        $this->attempt(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $attemptedAt, failedOnly: false);
    }

    /**
     * Explicit failed-delivery retry; preserves the original event and deadline. No retry scheduling.
     * An omitted attempt time is resolved after the locked reload.
     * Later order transitions do not invalidate a retained historical event.
     * Retrying can invoke listeners that succeeded before another listener failed.
     */
    public function retryFailed(string $orderPageUuid, string $deliveryId, ?DateTimeImmutable $attemptedAt = null): DeliveryResult
    {
        return $this->attempt(orderPageUuid: $orderPageUuid, deliveryId: $deliveryId, attemptedAt: $attemptedAt, failedOnly: true);
    }

    private function attempt(string $orderPageUuid, string $deliveryId, ?DateTimeImmutable $attemptedAt, bool $failedOnly): DeliveryResult
    {
        $key = $orderPageUuid . ':' . $deliveryId;

        if (isset(self::$active[$key])) {
            return DeliveryResult::failed(LifecycleErrorCode::DELIVERY_NOT_RETRYABLE);
        }

        self::$active[$key] = true;

        try {
            $orderPageStore = new OrderPageStore($this->kirby);
            $lifecycleEvent = null;
            $errorCode = LifecycleErrorCode::DELIVERY_NOT_FOUND;
            $orderPage = $orderPageStore->update($orderPageUuid, static function (array $data) use ($deliveryId, $attemptedAt, $failedOnly, &$lifecycleEvent, &$errorCode): array {
                /** @var list<array<string, mixed>> $lifecycleDeliveries */
                $lifecycleDeliveries = $data['lifecycleDeliveries'] ?? [];

                foreach ($lifecycleDeliveries as &$delivery) {
                    $lifecycleEventData = OrderData::map($delivery['event']);

                    if ($lifecycleEventData['deliveryId'] !== $deliveryId) {
                        continue;
                    }

                    $errorCode = LifecycleErrorCode::DELIVERY_NOT_RETRYABLE;

                    // Resolve the clock after lock acquisition and reload; waiting must not admit an expired retry.
                    $attemptedAt ??= new DateTimeImmutable();

                    $eligible = $failedOnly
                        ? HookDeliveryLedger::isFailedRetryEligible($delivery, $attemptedAt)
                        : HookDeliveryLedger::isDispatchEligible($delivery, $attemptedAt);

                    if ($eligible === false) {
                        break;
                    }

                    $lifecycleEvent = HookDeliveryLedger::restoreEvent($lifecycleEventData);
                    // Persist admission before invoking listeners. Retries never renew the payload deadline.
                    $delivery['attempts'] = OrderData::integer($delivery['attempts']) + 1;
                    // Keep history monotonic when the clock moves backward; eligibility uses the actual attempt time.
                    $delivery['lastAttemptAt'] = max(
                        $delivery['lastAttemptAt'],
                        OrderData::timestamp($attemptedAt),
                        OrderData::timestamp($lifecycleEvent->occurredAt()),
                    );

                    break;
                }

                if ($lifecycleEvent !== null) {
                    $data['lifecycleDeliveries'] = $lifecycleDeliveries;
                }

                return $data;
            });

            if ($lifecycleEvent === null) {
                return DeliveryResult::failed($errorCode);
            }

            // The write lock and virtual Kirby identity have both ended.
            $delivered = $this->invoke($orderPage, $lifecycleEvent);
            $orderPageStore->update($orderPageUuid, static function (array $data) use ($deliveryId, &$delivered): array {
                /** @var list<array<string, mixed>> $lifecycleDeliveries */
                $lifecycleDeliveries = $data['lifecycleDeliveries'] ?? [];

                foreach ($lifecycleDeliveries as &$delivery) {
                    $lifecycleEventData = OrderData::map($delivery['event']);

                    if ($lifecycleEventData['deliveryId'] === $deliveryId) {
                        // A successful concurrent attempt wins over a later failure, including in the returned outcome.
                        // Native hook consumers still deduplicate effects.
                        if ($delivery['status'] === 'delivered') {
                            $delivered = true;
                        } else {
                            $delivery['status'] = $delivered ? 'delivered' : 'failed';
                            $delivery['errorCode'] = $delivered ? null : LifecycleErrorCode::LISTENER_FAILED;
                        }

                        break;
                    }
                }

                $data['lifecycleDeliveries'] = $lifecycleDeliveries;

                return $data;
            });

            // A listener failure remains eligible until the fixed delivery deadline,
            // but another attempt is always initiated explicitly by the caller.
            return $delivered
                ? DeliveryResult::delivered()
                : DeliveryResult::failed(LifecycleErrorCode::LISTENER_FAILED, retryable: true);
        } catch (OrderStorageException $error) {
            error_log('Stripe Checkout: ' . LifecycleErrorCode::DELIVERY_RECORD_FAILED);

            return DeliveryResult::failed($error->errorCode(), $error->isRetryable());
        } catch (Throwable) {
            // Bookkeeping failure cannot undo canonical success or expose private listener/storage exceptions.
            error_log('Stripe Checkout: ' . LifecycleErrorCode::DELIVERY_RECORD_FAILED);

            return DeliveryResult::failed(LifecycleErrorCode::DELIVERY_RECORD_FAILED);
        } finally {
            unset(self::$active[$key]);
        }
    }

    public function dispatchDeletion(OrderDeletion $orderDeletion): void
    {
        $lifecycleEvent = $orderDeletion->event();
        $delivered = $this->invoke($orderDeletion->order(), $lifecycleEvent);

        try {
            // Keep only the last sanitized outcome, not a deleted customer's snapshot or a second durable order archive merely for hook retries.
            $written = Data::write($this->deletionOutcomePath(), [
                'deliveryId' => $lifecycleEvent->deliveryId(),
                'occurredAt' => OrderData::timestamp($lifecycleEvent->occurredAt()),
                'status' => $delivered ? 'delivered' : 'failed',
                'errorCode' => $delivered ? null : LifecycleErrorCode::LISTENER_FAILED,
            ], 'json');

            if ($written === false) {
                error_log('Stripe Checkout: ' . LifecycleErrorCode::DELIVERY_RECORD_FAILED);
            }
        } catch (Throwable) {
            error_log('Stripe Checkout: ' . LifecycleErrorCode::DELIVERY_RECORD_FAILED);
        }
    }

    public function hasFailedDeletionDelivery(): bool
    {
        $path = $this->deletionOutcomePath();

        if (is_file($path) === false) {
            return false;
        }

        try {
            $outcome = Data::read($path, 'json');

            return ($outcome['status'] ?? null) !== 'delivered';
        } catch (Throwable) {
            return true;
        }
    }

    private function invoke(Page $orderPage, LifecycleEvent $lifecycleEvent): bool
    {
        $languageCode = $this->kirby->languageCode();

        try {
            // The initiating content language, not the Panel/webhook request's, determines localized project work.
            // A removed language falls back natively.
            $this->kirby->setCurrentLanguage($lifecycleEvent->languageCode());
            // A separate dispatcher lets a nested delivery invoke the same listener for another Order.
            // Kirby binds listener parameters by name, so the Page must be passed as $order.
            (new Events($this->kirby))->trigger('programmatordev.stripe-checkout.' . $lifecycleEvent->type()->value, [
                'order' => $orderPage,
                'lifecycleEvent' => $lifecycleEvent,
            ]);

            // Success means the hook returned without throwing, not that an email arrived or another external effect completed exactly once.
            return true;
        } catch (Throwable) {
            // Never persist the exception message: listeners may include PII or credentials.
            return false;
        } finally {
            $this->kirby->setCurrentLanguage($languageCode);
        }
    }

    private function deletionOutcomePath(): string
    {
        return $this->kirby->root('site') . '/storage/stripe-checkout/lifecycle-last-deletion.json';
    }
}
