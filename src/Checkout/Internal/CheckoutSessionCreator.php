<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSessionPresentation;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailure;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\Exception\CheckoutSessionGatewayException;
use Stripe\Checkout\Session;
use Throwable;

/** Creates, resumes, and repairs one persisted idempotent Checkout Session attempt. */
final class CheckoutSessionCreator
{
    public function __construct(
        private readonly Configuration $configuration,
        private readonly SessionRequestContextFactory $requestContextFactory,
        private readonly OrderPageStore $orderPageStore,
        private readonly CheckoutSessionGatewayInterface $sessionGateway,
        private readonly CheckoutPreparationFactory $preparationFactory,
        private readonly string $stripeApiVersion,
        private readonly CheckoutSessionFactory $sessionFactory = new CheckoutSessionFactory(),
    ) {}

    public function create(
        CheckoutContext $checkout,
        ShippingContext $shipping,
        AttemptBinding $binding,
        AttemptToken $token,
        ?string $guestReference,
        DateTimeImmutable $now,
        ?string $initiatingUrl = null,
    ): CheckoutSessionPresentation {
        $binding->assertCompatibleCheckout($checkout, $guestReference);
        $page = $this->orderPageStore->order(OrderData::pageUuid($token->orderUuid()));

        // This lookup only avoids unnecessary preparation.
        // Reuse still verifies the full token and binding; the locked lookup below decides creation.
        if ($page !== null) {
            return $this->reuse(
                page: $page,
                checkout: $checkout,
                binding: $binding,
                token: $token,
                guestReference: $guestReference,
                now: $now,
            );
        }

        // Product resolution is already complete.
        // Shipping callbacks and order numbering run outside the write lock and only for a prospective attempt.
        // Concurrent first submissions may both prepare; this is not an exactly-once boundary for preparation callbacks.
        $preparation = $this->preparationFactory->create(
            uuid: $token->orderUuid(),
            checkout: $checkout,
            shipping: $shipping,
            cartRevision: $binding->cartRevision(),
        );
        $order = $preparation->order();

        // A competitor can commit while preparation runs.
        // Only the winner of the locked recheck customizes a request; nulls identify the reuse path.
        $requestContext = null;
        $sessionRequest = null;
        $checkoutAttempt = null;
        // The store skips this callback when another request has already created the order.
        // Captured references expose the prepared values only when this request wins, without rerunning customization on reuse.
        $prepareAttempt = function () use (
            $order,
            $binding,
            $token,
            $guestReference,
            $now,
            $initiatingUrl,
            $preparation,
            &$requestContext,
            &$sessionRequest,
            &$checkoutAttempt,
        ): CheckoutAttempt {
            $requestContext = $this->requestContextFactory->create(
                order: $order,
                configuration: $this->configuration,
                createdAt: $now,
                initiatingUrl: $initiatingUrl,
            );
            // Shipping remains transient only until it becomes part of the exact Session request persisted with this new attempt.
            // Reuse reads that request instead of reconstructing mutable policy.
            $sessionRequest = $this->preparationFactory->sessionRequest(
                $requestContext,
                $preparation->shipping(),
            );
            $checkoutAttempt = new CheckoutAttempt(
                order: $order,
                context: $requestContext,
                request: $sessionRequest,
                binding: $binding,
                token: $token,
                guestReference: $guestReference,
                stripeApiVersion: $this->stripeApiVersion,
                credentialMode: $this->configuration->stripe()->secretKeyMode(),
                credentialFingerprint: $this->credentialFingerprint($order),
                createdAt: $now,
            );

            return $checkoutAttempt;
        };

        $page = $this->orderPageStore->createAttemptOnce(
            orderUuid: $token->orderUuid(),
            prepare: $prepareAttempt,
        );

        if ($requestContext === null || $sessionRequest === null || $checkoutAttempt === null) {
            return $this->reuse(
                page: $page,
                checkout: $checkout,
                binding: $binding,
                token: $token,
                guestReference: $guestReference,
                now: $now,
            );
        }

        return $this->createSession(
            requestContext: $requestContext,
            sessionRequest: $sessionRequest,
            idempotencyKey: $checkoutAttempt->idempotencyKey(),
            reused: false,
            now: $now,
        );
    }

    private function reuse(
        OrderPage $page,
        CheckoutContext $checkout,
        AttemptBinding $binding,
        AttemptToken $token,
        ?string $guestReference,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $data = $this->orderPageStore->data($page);
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $persistedOrder = OrderSerializer::context($data);
        $sessionRequest = new SessionRequest(OrderData::map($checkoutAttempt['sessionRequest']));
        $requestContext = $this->contextFromAttempt(
            order: $persistedOrder,
            checkoutAttempt: $checkoutAttempt,
            sessionRequest: $sessionRequest,
            data: $data,
        );

        $this->assertSameAttempt(
            persistedOrder: $persistedOrder,
            checkout: $checkout,
            checkoutAttempt: $checkoutAttempt,
            binding: $binding,
            token: $token,
            guestReference: $guestReference,
        );

        $status = CheckoutStatus::from(OrderData::text($data['checkoutStatus']));

        if ($status === CheckoutStatus::Open) {
            // Presentation credentials are intentionally not order content.
            // Retrieve the Session again to return a current URL/client secret.
            return $this->retrievePresentation(
                page: $page,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );
        }

        if (in_array($status, [CheckoutStatus::Creating, CheckoutStatus::CreationUncertain], true) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        $providerFailure = $checkoutAttempt['providerFailure'];

        if ($providerFailure !== null) {
            $providerFailure = OrderData::map($providerFailure);

            if (OrderData::boolean($providerFailure['retryable'] ?? null) === false) {
                throw $this->persistedFailureException($providerFailure);
            }
        }

        if ($now >= OrderData::date($checkoutAttempt['retryUntil'])) {
            // The deadline closes mutation retries, not the provider outcome.
            // Preserve unresolved creation so retention cannot delete an unconfirmed Session or payment.
            $presentation = $this->presentationFromConcurrentAssociation(
                page: $page,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );

            if ($presentation !== null) {
                return $presentation;
            }

            throw new CheckoutSessionException(CheckoutErrorCode::ATTEMPT_RETRY_EXPIRED);
        }

        // This is recovery in a later PHP request after stripe-php has already exhausted its own retries.
        // Reusing the saved request and key is what prevents the recovery call from creating a second Session.
        return $this->createSession(
            requestContext: $requestContext,
            sessionRequest: $sessionRequest,
            idempotencyKey: OrderData::text($checkoutAttempt['idempotencyKey'], 255),
            reused: true,
            now: $now,
        );
    }

    /** @param array<string, mixed> $checkoutAttempt */
    private function assertSameAttempt(
        OrderCreationContext $persistedOrder,
        CheckoutContext $checkout,
        array $checkoutAttempt,
        AttemptBinding $binding,
        AttemptToken $token,
        ?string $guestReference,
    ): void {
        $binding->assertCompatibleOrder($persistedOrder, $guestReference);
        $binding->assertMatchesFingerprint(OrderData::text($checkoutAttempt['bindingFingerprint']));

        // The embedded UUID locates a candidate Page; the nonce-bearing full token hash proves that candidate belongs to this exact attempt.
        if (hash_equals(OrderData::text($checkoutAttempt['tokenHash']), $token->hash()) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uuid() !== $token->orderUuid()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->currency() !== $checkout->currency()->getCurrencyCode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uiMode() !== $checkout->uiMode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // A runtime upgrade must not retry the saved request under different API semantics.
        if ($checkoutAttempt['stripeApiVersion'] !== $this->stripeApiVersion) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($checkoutAttempt['credentialMode'] !== $this->configuration->stripe()->secretKeyMode()->value) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // Matching test/live mode does not prove that the current credential belongs to the original attempt.
        if (hash_equals(
            OrderData::text($checkoutAttempt['credentialFingerprint']),
            $this->credentialFingerprint($persistedOrder),
        ) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($checkoutAttempt['operation'] !== CheckoutAttempt::OPERATION) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    /**
     * Rebuilds the context from saved evidence so retries never re-run mutable configuration or request customization with an existing idempotency key.
     *
     * @param array<string, mixed> $checkoutAttempt
     * @param array<string, mixed> $data
     */
    private function contextFromAttempt(
        OrderCreationContext $order,
        array $checkoutAttempt,
        SessionRequest $sessionRequest,
        array $data,
    ): SessionRequestContext {
        $parameters = $sessionRequest->parameters();

        return new SessionRequestContext(
            order: $order,
            locale: OrderData::text($parameters['locale'] ?? null, 80),
            expiresAt: OrderData::date($data['checkoutExpiresAt']),
            initiatingUrl: OrderData::text($checkoutAttempt['initiatingUrl'], 2048),
            successDestination: OrderData::text($checkoutAttempt['successUrl'], 2048),
            cancelDestination: OrderData::text($checkoutAttempt['cancelUrl'], 2048),
            returnDestination: OrderData::text($checkoutAttempt['returnUrl'], 2048),
        );
    }

    private function createSession(
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
        string $idempotencyKey,
        bool $reused,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $orderPageUuid = $requestContext->order()->pageUuid();

        try {
            $sessionRecord = $this->sessionGateway->create(
                request: $sessionRequest,
                idempotencyKey: $idempotencyKey,
            );
        } catch (CheckoutSessionGatewayException $error) {
            $page = $this->recordFailure(
                orderPageUuid: $orderPageUuid,
                failure: $error->failure(),
                now: $now,
            );
            $presentation = $this->presentationFromConcurrentAssociation(
                page: $page,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );

            if ($presentation !== null) {
                return $presentation;
            }

            throw $this->sessionException($error);
        }

        try {
            // Treat every SDK response as untrusted until its correlation and presentation facts agree with the exact persisted request.
            $session = $this->sessionFactory->create(
                record: $sessionRecord,
                context: $requestContext,
                request: $sessionRequest,
                liveMode: $this->liveMode(),
            );
        } catch (CheckoutSessionException $error) {
            $page = $this->recordFailure(
                orderPageUuid: $orderPageUuid,
                failure: CheckoutSessionFailure::fromProvider(
                    type: CheckoutSessionFailureType::Incompatible,
                    retryable: false,
                    requestId: $sessionRecord->requestId,
                ),
                now: $now,
            );
            $presentation = $this->presentationFromConcurrentAssociation(
                page: $page,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );

            if ($presentation !== null) {
                return $presentation;
            }

            throw $error;
        }

        try {
            $page = $this->associate(
                orderPageUuid: $orderPageUuid,
                session: $session,
                now: $now,
            );
        } catch (CheckoutSessionException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_ATTACHMENT_FAILED,
                retryable: true,
                previous: $error,
            );
        }

        $data = $this->orderPageStore->data($page);

        try {
            $persistedAssociation = CheckoutSessionAssociation::fromOrderData($data, $sessionRequest);
        } catch (OrderDataException $error) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_ATTACHMENT_FAILED,
                retryable: true,
                previous: $error,
            );
        }

        if ($persistedAssociation->equals($session->association()) === false) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_ATTACHMENT_FAILED,
                retryable: true,
            );
        }

        $status = CheckoutStatus::from(OrderData::text($data['checkoutStatus']));

        if (in_array($status, [CheckoutStatus::Complete, CheckoutStatus::Expired], true)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        if ($status !== CheckoutStatus::Open) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_ATTACHMENT_FAILED,
                retryable: true,
            );
        }

        return $this->presentation(
            requestContext: $requestContext,
            session: $session,
            reused: $reused,
        );
    }

    private function retrievePresentation(
        OrderPage $page,
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
    ): CheckoutSessionPresentation {
        $data = $this->orderPageStore->data($page);
        $sessionId = OrderData::string($data['stripeCheckoutSessionId'] ?? null);

        try {
            $sessionRecord = $this->sessionGateway->retrieve(sessionId: $sessionId);
        } catch (CheckoutSessionGatewayException $error) {
            throw $this->sessionException($error);
        }

        try {
            $persistedAssociation = CheckoutSessionAssociation::fromOrderData($data, $sessionRequest);
        } catch (OrderDataException $error) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_INCOMPATIBLE,
                previous: $error,
            );
        }

        // Stripe can close the Session before its webhook reaches the local Order.
        // Verify purchase correlation and the saved association before reporting a closed customer action.
        if (in_array($sessionRecord->status, [Session::STATUS_COMPLETE, Session::STATUS_EXPIRED], true)) {
            $association = $this->sessionFactory->association(
                record: $sessionRecord,
                order: $requestContext->order(),
                request: $sessionRequest,
                liveMode: $this->liveMode(),
            );

            if ($persistedAssociation->equals($association) === false) {
                throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
            }

            // Canonical state remains with reconciliation; this read only blocks presentation of a closed Session.
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        $session = $this->sessionFactory->create(
            record: $sessionRecord,
            context: $requestContext,
            request: $sessionRequest,
            liveMode: $this->liveMode(),
        );

        if ($persistedAssociation->equals($session->association()) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        return $this->presentation(
            requestContext: $requestContext,
            session: $session,
            reused: true,
        );
    }

    private function associate(
        string $orderPageUuid,
        CheckoutSession $session,
        DateTimeImmutable $now,
    ): OrderPage {
        $association = $session->association();
        $sessionId = $association->sessionId();
        $reduceOrder = function (array $data) use ($association, $now): array {
            /** @var array<string, mixed> $data */
            return $this->associateOrderData(
                data: $data,
                association: $association,
                now: $now,
            );
        };
        // A matching concurrent association is reuse, not a second Session-created notification.
        $selectNotifications = static fn(array $before, array $after): array => isset($before['stripeCheckoutSessionId']) === false && isset($after['stripeCheckoutSessionId'])
            ? [new LifecycleNotification(LifecycleEventType::SessionCreated)] : [];

        return $this->orderPageStore->update(
            uuid: $orderPageUuid,
            reduce: $reduceOrder,
            notifications: $selectNotifications,
            triggerType: 'checkout.session',
            triggerId: $sessionId,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function associateOrderData(array $data, CheckoutSessionAssociation $association, DateTimeImmutable $now): array
    {
        $associationData = $association->toOrderData();

        // Reconciliation may associate the same Session before this POST response acquires the order write lock.
        if (isset($data['stripeCheckoutSessionId'])) {
            if (
                $data['stripeCheckoutSessionId'] !== $association->sessionId()
                || ($data['stripeShippingRateIds'] ?? null) !== $associationData['stripeShippingRateIds']
            ) {
                throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
            }

            return $data;
        }

        $data = [...$data, ...$associationData];
        $data['checkoutStatus'] = CheckoutStatus::Open->value;
        $data['checkoutOpenedAt'] = OrderData::timestamp($now);
        $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

        return $data;
    }

    private function recordFailure(
        string $orderPageUuid,
        CheckoutSessionFailure $failure,
        DateTimeImmutable $now,
    ): OrderPage {
        $reduceOrder = function (array $data) use ($failure, $now): array {
            /** @var array<string, mixed> $data */
            return $this->reduceFailure(
                data: $data,
                failure: $failure,
                now: $now,
            );
        };

        return $this->orderPageStore->update(
            uuid: $orderPageUuid,
            reduce: $reduceOrder,
        );
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function reduceFailure(array $data, CheckoutSessionFailure $failure, DateTimeImmutable $now): array
    {
        $status = CheckoutStatus::from(OrderData::text($data['checkoutStatus']));

        // A concurrent request or webhook owns the stronger observation.
        // Late local failures must not age or modify that record.
        if (in_array($status, [CheckoutStatus::Creating, CheckoutStatus::CreationUncertain], true) === false) {
            return $data;
        }

        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $checkoutAttempt['providerFailure'] = [
            ...$failure->toArray(),
            'occurredAt' => OrderData::timestamp($now),
        ];
        $data['checkoutAttempt'] = $checkoutAttempt;
        $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

        // Outcome certainty controls state; retry permission remains a separate persisted decision consulted by attempt reuse.
        if ($failure->type() === CheckoutSessionFailureType::Uncertain || $failure->type() === CheckoutSessionFailureType::Incompatible) {
            $data['checkoutStatus'] = CheckoutStatus::CreationUncertain->value;
            $data['creationUncertainAt'] ??= OrderData::timestamp($now);
        } elseif ($failure->isRetryable() === false) {
            $data['checkoutStatus'] = CheckoutStatus::CreationFailed->value;
            $data['creationFailedAt'] ??= OrderData::timestamp($now);
        }

        return $data;
    }

    /** Returns the presentation established by a concurrent successful observer. */
    private function presentationFromConcurrentAssociation(
        OrderPage $page,
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
    ): ?CheckoutSessionPresentation {
        $status = CheckoutStatus::from(OrderData::text($this->orderPageStore->data($page)['checkoutStatus']));

        if ($status === CheckoutStatus::Open) {
            return $this->retrievePresentation(
                page: $page,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );
        }

        if (in_array($status, [CheckoutStatus::Complete, CheckoutStatus::Expired], true)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        return null;
    }

    private function sessionException(CheckoutSessionGatewayException $error): CheckoutSessionException
    {
        return new CheckoutSessionException(
            errorCode: CheckoutErrorCode::forSessionFailure($error->failure()->type()),
            retryable: $error->failure()->isRetryable(),
            previous: $error,
        );
    }

    /** @param array<string, mixed> $providerFailure */
    private function persistedFailureException(array $providerFailure): CheckoutSessionException
    {
        $type = CheckoutSessionFailureType::from(OrderData::text($providerFailure['type'] ?? null));

        return new CheckoutSessionException(
            errorCode: CheckoutErrorCode::forSessionFailure($type),
            retryable: false,
        );
    }

    private function presentation(
        SessionRequestContext $requestContext,
        CheckoutSession $session,
        bool $reused,
    ): CheckoutSessionPresentation {
        $uiMode = $requestContext->uiMode();

        return new CheckoutSessionPresentation(
            uiMode: $uiMode,
            orderPageUuid: $requestContext->order()->pageUuid(),
            reused: $reused,
            redirectUrl: $uiMode === UiMode::Hosted ? $session->url() : null,
            clientSecret: $uiMode === UiMode::Embedded ? $session->clientSecret() : null,
        );
    }

    private function liveMode(): ?bool
    {
        return match ($this->configuration->stripe()->secretKeyMode()) {
            CredentialMode::Live => true,
            CredentialMode::Test => false,
            CredentialMode::Unknown => null,
        };
    }

    private function credentialFingerprint(OrderCreationContext $order): string
    {
        return $this->configuration->stripe()->secretKeyFingerprint($order->pageUuid());
    }
}
