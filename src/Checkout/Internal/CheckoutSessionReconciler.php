<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\StoredOrder;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\StripeEventLedger;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use Stripe\Event;

/** @internal Owns complete provider reads, fresh-state commits and Event outcomes; never creates a Session. */
final class CheckoutSessionReconciler
{
    private const MAX_RECONCILIATION_ATTEMPTS = 3;

    public function __construct(
        private readonly OrderPageStore $orderPageStore,
        private readonly CheckoutSessionRetriever $checkoutSessionRetriever,
        private readonly CredentialMode $credentialMode,
        private readonly CheckoutSessionReducer $checkoutSessionReducer = new CheckoutSessionReducer(),
        private readonly ?RefundRetriever $refundRetriever = null,
        private readonly ?DisputeRetriever $disputeRetriever = null,
    ) {}

    /**
     * Refreshes the saved Session and both financial collections as one order-wide operation.
     * Financial webhook subscriptions are not required, and no provider Event is invented.
     */
    public function syncOrder(string $orderPageUuid): ReconciliationResult
    {
        try {
            $storedOrder = $this->orderPageStore->readOrder($orderPageUuid);

            if ($storedOrder === null) {
                return ReconciliationResult::failed(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }

            $data = $storedOrder->data;
            $sessionId = $data['stripeCheckoutSessionId'] ?? null;

            if ($sessionId === null) {
                return ReconciliationResult::failed(CheckoutErrorCode::SESSION_MISSING);
            }

            if ($this->matchesCredentialMode($data) === false) {
                return ReconciliationResult::failed(CheckoutErrorCode::SESSION_INCOMPATIBLE);
            }

            return $this->reconcileOrder(
                storedOrder: $storedOrder,
                sessionId: OrderData::string($sessionId),
                reconciliationEvent: null,
                refreshFinancials: true,
            );
        } catch (CheckoutSessionException $error) {
            return ReconciliationResult::failed($error->errorCode(), $error->isRetryable());
        } catch (OrderDataException $error) {
            return ReconciliationResult::failed($error->errorCode());
        } catch (OrderStorageException $error) {
            return ReconciliationResult::failed(errorCode: $error->errorCode(), retryable: $error->isRetryable());
        } catch (OrderQueryException $error) {
            return ReconciliationResult::failed(errorCode: $error->errorCode(), retryable: true);
        }
    }

    /**
     * $stripeEvent must come from a verified HTTP edge or an explicit trusted provider read.
     * Null is a current-state reconciliation, not an invented Stripe Event.
     * This read establishes Checkout/payment facts for incomplete-order recovery;
     * unlike syncOrder(), it preserves financial collections that were not read.
     */
    public function reconcile(string $orderPageUuid, string $sessionId, ?Event $stripeEvent = null): OrderPage
    {
        $storedOrder = $this->orderPageStore->readOrder($orderPageUuid) ?? throw new OrderDataException();

        return $this->reconcileResult($storedOrder, $sessionId, $stripeEvent)->orderPageOrFail();
    }

    /** Reconciles current provider state while retaining transient facts needed by the immediate caller. */
    public function reconcileResult(StoredOrder $storedOrder, string $sessionId, ?Event $stripeEvent = null): ReconciliationResult
    {
        $data = $storedOrder->data;
        $checkoutSessionObservation = null;

        if ($this->matchesCredentialMode($data) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if (isset($data['stripeCheckoutSessionId']) && $data['stripeCheckoutSessionId'] !== $sessionId) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        try {
            $reconciliationEvent = $stripeEvent === null ? null : ReconciliationEvent::fromStripe(
                stripeEvent: $stripeEvent,
                orderCreationContext: OrderSerializer::orderCreationContext($data),
                sessionId: $sessionId,
                credentialMode: $this->credentialMode,
            );

            if ($reconciliationEvent?->type === Event::PAYMENT_INTENT_REQUIRES_ACTION) {
                // Early action Events can precede the local Session association.
                // Establish their PaymentIntent backlink through a complete read before attaching an Event ledger entry to this order.
                $paymentIntentId = $data['stripePaymentIntentId'] ?? null;

                if ($paymentIntentId === null) {
                    $checkoutSessionObservation = $this->retrieve($data, $sessionId);
                    $paymentIntentId = $checkoutSessionObservation->payment()->stripePaymentIntentId();
                }

                if ($reconciliationEvent->resourceId !== $paymentIntentId) {
                    throw new OrderDataException();
                }
            }
        } catch (OrderDataException $error) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE, previous: $error);
        }

        return $this->reconcileOrder(
            storedOrder: $storedOrder,
            sessionId: $sessionId,
            reconciliationEvent: $reconciliationEvent,
            checkoutSessionObservation: $checkoutSessionObservation,
        );
    }

    public function reconcileReturn(StoredOrder $storedOrder, string $sessionId): ReconciliationResult
    {
        $data = $storedOrder->data;

        // The Session ID comes from the browser. Even a saved confirmation must belong to this exact Session.
        if (($data['stripeCheckoutSessionId'] ?? null) !== $sessionId) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        if ($this->matchesCredentialMode($data) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        // These payment outcomes require completed Checkout. Pending payments still need Stripe's current instructions.
        if (in_array($data['paymentStatus'], [PaymentStatus::Paid->value, PaymentStatus::NoPaymentRequired->value], true)) {
            return ReconciliationResult::committed(orderPage: $storedOrder->orderPage, updated: false, checkoutStatusChanged: false);
        }

        return $this->reconcileOrder(
            storedOrder: $storedOrder,
            sessionId: $sessionId,
            reconciliationEvent: null,
        );
    }

    public function financialCorrelation(Event $stripeEvent): RefundCorrelation|DisputeCorrelation|null
    {
        try {
            $financialRetriever = in_array($stripeEvent->type, ReconciliationEvent::REFUND_TYPES, true)
                ? $this->refundRetriever
                : $this->disputeRetriever;

            return ($financialRetriever ?? throw new OrderDataException())->correlate($stripeEvent, $this->credentialMode);
        } catch (OrderDataException $error) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE, previous: $error);
        }
    }

    public function reconcileFinancialEvent(RefundCorrelation|DisputeCorrelation $financialCorrelation): OrderPage
    {
        try {
            $storedOrder = $this->orderPageStore->readOrder($financialCorrelation->orderPageUuid) ?? throw new OrderDataException();
            $data = $storedOrder->data;
            $resource = $financialCorrelation instanceof RefundCorrelation ? $financialCorrelation->refundSnapshot : $financialCorrelation->disputeSnapshot;

            if ($this->matchesCredentialMode($data) === false) {
                throw new OrderDataException();
            }

            if (isset($data['stripePaymentIntentId']) && $data['stripePaymentIntentId'] !== $resource->stripePaymentIntentId()) {
                throw new OrderDataException();
            }

            if ($data['currency'] !== $resource->amount()->getCurrency()->getCurrencyCode()) {
                throw new OrderDataException();
            }

            return $this->reconcileOrder(
                storedOrder: $storedOrder,
                sessionId: OrderData::nullableString($data['stripeCheckoutSessionId'] ?? null),
                reconciliationEvent: $financialCorrelation->reconciliationEvent,
                financialCorrelation: $financialCorrelation,
            )->orderPageOrFail();
        } catch (OrderDataException $error) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE, previous: $error);
        }
    }

    private function reconcileOrder(
        StoredOrder $storedOrder,
        ?string $sessionId,
        ?ReconciliationEvent $reconciliationEvent,
        ?CheckoutSessionObservation $checkoutSessionObservation = null,
        RefundCorrelation|DisputeCorrelation|null $financialCorrelation = null,
        bool $refreshFinancials = false,
    ): ReconciliationResult {
        $baseline = $storedOrder->data;
        $orderPageUuid = OrderData::pageUuid($baseline['uuid']);

        // Only a fully correlated, processed Event can skip the write lock.
        // Another request can still finish between this read and the locked attempt below.
        if ($reconciliationEvent !== null) {
            /** @var list<array<string, mixed>> $stripeEvents */
            $stripeEvents = $baseline['events'] ?? [];

            if (StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent)) {
                return ReconciliationResult::committed(orderPage: $storedOrder->orderPage, updated: false, checkoutStatusChanged: false);
            }

            $recordAttempt = static function (array $data) use ($reconciliationEvent): array {
                /** @var array<string, mixed> $data */
                /** @var list<array<string, mixed>> $stripeEvents */
                $stripeEvents = $data['events'] ?? [];
                $data['events'] = StripeEventLedger::attempted($stripeEvents, $reconciliationEvent, new DateTimeImmutable());

                return $data;
            };

            $orderPage = $this->orderPageStore->update($orderPageUuid, $recordAttempt);
            $data = $this->orderPageStore->data($orderPage);

            /** @var list<array<string, mixed>> $stripeEvents */
            $stripeEvents = $data['events'];

            if (StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent)) {
                return ReconciliationResult::committed(orderPage: $orderPage, updated: false, checkoutStatusChanged: false);
            }

            // An observation retrieved early for Event correlation must keep its original baseline.
            if ($checkoutSessionObservation === null) {
                $baseline = $data;
            }
        }

        try {
            if ($sessionId === null) {
                // Parent ownership already identifies this order; record lookup failures in its Event ledger too.
                $paymentIntentId = $reconciliationEvent->stripePaymentIntentId ?? throw new OrderDataException();
                $sessionId = $this->checkoutSessionRetriever->sessionForPaymentIntent($paymentIntentId)
                    ?? throw new CheckoutSessionException(CheckoutErrorCode::SESSION_UNAVAILABLE, retryable: true);
            }

            // Read Stripe outside the Order lock. Only a conflicting commerce update repeats the read.
            for ($attempt = 0; $attempt < self::MAX_RECONCILIATION_ATTEMPTS; $attempt++) {
                if ($attempt > 0) {
                    $baseline = $this->orderPageStore->orderData($orderPageUuid) ?? throw new OrderDataException();
                }

                $checkoutSessionObservation ??= $this->retrieve($baseline, $sessionId);

                if (
                    $reconciliationEvent?->type === Event::PAYMENT_INTENT_REQUIRES_ACTION
                    && $reconciliationEvent->resourceId !== $checkoutSessionObservation->payment()->stripePaymentIntentId()
                ) {
                    throw new OrderDataException();
                }

                // Null means a family was not read; preserve its saved collection independently of the other family.
                $refundCollection = $financialCorrelation instanceof RefundCorrelation
                    ? ($this->refundRetriever ?? throw new OrderDataException())->retrieve($financialCorrelation, $checkoutSessionObservation)
                    : null;
                $disputeCollection = $financialCorrelation instanceof DisputeCorrelation
                    ? ($this->disputeRetriever ?? throw new OrderDataException())->retrieve($financialCorrelation, $checkoutSessionObservation)
                    : null;

                if ($refreshFinancials) {
                    $paymentIntentId = $checkoutSessionObservation->payment()->stripePaymentIntentId();

                    // A stale read without the established PaymentIntent cannot prove financial absence.
                    if (isset($baseline['stripePaymentIntentId']) && $baseline['stripePaymentIntentId'] !== $paymentIntentId) {
                        throw new OrderDataException();
                    }

                    // No-cost and pre-payment Sessions can have no PaymentIntent to query financial collections for.
                    if ($paymentIntentId !== null) {
                        // Both lists must complete before the protected write; a read failure leaves commerce facts unchanged.
                        $refundCollection = ($this->refundRetriever ?? throw new OrderDataException())->retrieve(
                            refundCorrelation: null,
                            checkoutSessionObservation: $checkoutSessionObservation,
                        );
                        $disputeCollection = ($this->disputeRetriever ?? throw new OrderDataException())->retrieve(
                            disputeCorrelation: null,
                            checkoutSessionObservation: $checkoutSessionObservation,
                        );
                    }
                }

                try {
                    return $this->commitObservation(
                        orderPageUuid: $orderPageUuid,
                        baseline: $baseline,
                        checkoutSessionObservation: $checkoutSessionObservation,
                        reconciliationEvent: $reconciliationEvent,
                        refundCollection: $refundCollection,
                        disputeCollection: $disputeCollection,
                    );
                } catch (ReconciliationConflictException) {
                    // Reloading the Order alone can lose details such as a pending payment's Multibanco reference.
                    // Discard the stale observation so the next pass retrieves current Stripe data.
                    $checkoutSessionObservation = null;
                }
            }

            throw new CheckoutSessionException(CheckoutErrorCode::RECONCILIATION_CONFLICT, retryable: true);
        } catch (OrderDataException $error) {
            $failure = new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE, previous: $error);
            $this->recordFailure($orderPageUuid, $reconciliationEvent, $failure);

            throw $failure;
        } catch (CheckoutSessionException $error) {
            $this->recordFailure($orderPageUuid, $reconciliationEvent, $error);

            throw $error;
        }
    }

    /** @param array<string, mixed> $baseline */
    private function commitObservation(
        string $orderPageUuid,
        array $baseline,
        CheckoutSessionObservation $checkoutSessionObservation,
        ?ReconciliationEvent $reconciliationEvent,
        ?RefundCollection $refundCollection,
        ?DisputeCollection $disputeCollection,
    ): ReconciliationResult {
        // These callbacks run inside the store's lock, using its freshly loaded order rather than the read baseline.
        $reduceOrder = function (array $data) use ($baseline, $checkoutSessionObservation, $reconciliationEvent, $refundCollection, $disputeCollection): array {
            /** @var array<string, mixed> $data */
            return $this->reduceObservation(
                data: $data,
                baseline: $baseline,
                checkoutSessionObservation: $checkoutSessionObservation,
                reconciliationEvent: $reconciliationEvent,
                refundCollection: $refundCollection,
                disputeCollection: $disputeCollection,
            );
        };
        $updated = false;
        $checkoutStatusChanged = false;
        $selectNotifications = function (array $before, array $after) use ($checkoutSessionObservation, $reconciliationEvent, &$updated, &$checkoutStatusChanged): array {
            /** @var array<string, mixed> $before */
            /** @var array<string, mixed> $after */
            $lifecycleNotifications = $this->notificationsForObservation(
                before: $before,
                after: $after,
                checkoutSessionObservation: $checkoutSessionObservation,
                reconciliationEvent: $reconciliationEvent,
            );

            // Housekeeping counts only status changes made by this write.
            // A webhook may have completed Checkout while we were reading Stripe.
            $checkoutStatusChanged = $before['checkoutStatus'] !== $after['checkoutStatus'];
            // Manual sync also reports changes to other details and action-only deliveries.
            $updated = $lifecycleNotifications !== [] || OrderData::sameOrderFacts($before, $after) === false;

            return $lifecycleNotifications;
        };

        $orderPage = $this->orderPageStore->update(
            orderPageUuid: $orderPageUuid,
            reduce: $reduceOrder,
            notifications: $selectNotifications,
            triggerType: $reconciliationEvent?->type,
            triggerId: $reconciliationEvent?->id,
        );

        $nextAction = $checkoutSessionObservation->payment()->nextAction();

        return ReconciliationResult::committed(
            orderPage: $orderPage,
            updated: $updated,
            checkoutStatusChanged: $checkoutStatusChanged,
            paymentIntentId: $nextAction === null ? null : $checkoutSessionObservation->payment()->stripePaymentIntentId(),
            nextAction: $nextAction,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $baseline
     * @return array<string, mixed>
     */
    private function reduceObservation(
        array $data,
        array $baseline,
        CheckoutSessionObservation $checkoutSessionObservation,
        ?ReconciliationEvent $reconciliationEvent,
        ?RefundCollection $refundCollection = null,
        ?DisputeCollection $disputeCollection = null,
    ): array {
        /** @var list<array<string, mixed>> $stripeEvents */
        $stripeEvents = $data['events'] ?? [];

        // Another processor may have completed this Event while the provider read was in flight.
        if ($reconciliationEvent !== null && StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent)) {
            return $data;
        }

        if (OrderData::sameOrderFacts($baseline, $data) === false) {
            throw new ReconciliationConflictException();
        }

        $now = new DateTimeImmutable();
        $after = $this->checkoutSessionReducer->reduce($data, $checkoutSessionObservation, $now);

        // Financial collections remain current even if the payment guards refused a stale Checkout observation.
        if ($refundCollection !== null) {
            $after = $this->checkoutSessionReducer->reduceRefunds($after, $refundCollection, $now);
        }

        if ($disputeCollection !== null) {
            $after = $this->checkoutSessionReducer->reduceDisputes($after, $disputeCollection, $now);
        }

        if ($reconciliationEvent !== null) {
            $after['events'] = StripeEventLedger::outcome($stripeEvents, $reconciliationEvent);
        }

        return $after;
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return list<LifecycleNotification>
     */
    private function notificationsForObservation(
        array $before,
        array $after,
        CheckoutSessionObservation $checkoutSessionObservation,
        ?ReconciliationEvent $reconciliationEvent,
    ): array {
        /** @var list<array<string, mixed>> $stripeEvents */
        $stripeEvents = $before['events'] ?? [];

        // Check the pre-commit ledger: this operation also marks the Event processed in $after during the same write.
        if ($reconciliationEvent !== null && StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent)) {
            return [];
        }

        // Historical Events may supply action evidence, but never overwrite the current read's payment state.
        $nextAction = $reconciliationEvent?->type === Event::PAYMENT_INTENT_REQUIRES_ACTION
            ? $reconciliationEvent->nextAction : $checkoutSessionObservation->payment()->nextAction();

        $lifecycleNotifications = $this->checkoutSessionReducer->notifications($before, $after, $nextAction);

        if (($before['refunds'] ?? []) !== ($after['refunds'] ?? [])) {
            $lifecycleNotifications[] = new LifecycleNotification(LifecycleEventType::RefundUpdated);
        }

        // Evidence or balance movements can change while the dispute summary stays the same.
        if (($before['disputes'] ?? []) !== ($after['disputes'] ?? [])) {
            $lifecycleNotifications[] = new LifecycleNotification(LifecycleEventType::DisputeUpdated);
        }

        return $lifecycleNotifications;
    }

    /** @param array<string, mixed> $data */
    private function matchesCredentialMode(array $data): bool
    {
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);

        return $this->credentialMode !== CredentialMode::Unknown && $checkoutAttempt['credentialMode'] === $this->credentialMode->value;
    }

    /** @param array<string, mixed> $data */
    private function retrieve(array $data, string $sessionId): CheckoutSessionObservation
    {
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $sessionRequest = new SessionRequest(OrderData::map($checkoutAttempt['sessionRequest']));

        return $this->checkoutSessionRetriever->retrieve(
            sessionId: $sessionId,
            orderCreationContext: OrderSerializer::orderCreationContext($data),
            sessionRequest: $sessionRequest,
            credentialMode: $this->credentialMode,
            savedAssociation: isset($data['stripeCheckoutSessionId']) ? CheckoutSessionAssociation::fromOrderData($data, $sessionRequest) : null,
        );
    }

    private function recordFailure(string $orderPageUuid, ?ReconciliationEvent $reconciliationEvent, CheckoutSessionException $error): void
    {
        if ($reconciliationEvent === null) {
            return;
        }

        $recordFailure = static function (array $data) use ($reconciliationEvent, $error): array {
            /** @var array<string, mixed> $data */
            /** @var list<array<string, mixed>> $stripeEvents */
            $stripeEvents = $data['events'] ?? [];
            $data['events'] = StripeEventLedger::outcome($stripeEvents, $reconciliationEvent, $error->errorCode());

            return $data;
        };

        $this->orderPageStore->update($orderPageUuid, $recordFailure);
    }
}
