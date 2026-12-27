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
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailure;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionRecord;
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
        private readonly CheckoutPreparationFactory $checkoutPreparationFactory,
        private readonly string $stripeApiVersion,
        private readonly CheckoutSessionFactory $sessionFactory = new CheckoutSessionFactory(),
    ) {}

    public function submit(
        CheckoutSubmission $submission,
        BrowserAttemptStore $attemptStore,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $attempt = $submission->attempt();
        $purchase = $submission->purchase();

        // Another request may have saved the Order while we resolved products or quoted shipping.
        // Once binding confirms persistence, only the saved request can be used, even if the Order is temporarily unreadable.
        if ($purchase instanceof NewPurchase && $attempt->orderPersisted()) {
            $data = $this->orderPageStore->orderData(OrderData::pageUuid($attempt->token()->orderUuid()))
                ?? throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            $purchase = new SavedPurchase($data);
        }

        if ($purchase instanceof SavedPurchase) {
            return $this->reuse(
                purchase: $purchase,
                context: $attempt->context(),
                binding: AttemptBinding::fromBrowserAttempt($attempt),
                token: $attempt->token(),
                attemptStore: $attempt->orderPersisted() ? null : $attemptStore,
                now: $now,
            );
        }

        return $this->create(
            checkoutContext: $purchase->checkoutContext,
            initiatingShippingSnapshot: $purchase->initiatingShippingSnapshot,
            binding: $purchase->binding,
            token: $attempt->token(),
            guestReference: $attempt->context()->guestReference(),
            now: $now,
            initiatingUrl: $attempt->initiatingUrl(),
            attemptStore: $attemptStore,
        );
    }

    /** A failed validation can consult the winning Order, but must never contact Stripe. */
    public function verifiedLocalCheckoutStatus(BrowserAttempt $browserAttempt): ?CheckoutStatus
    {
        // The creator records persistence before contacting Stripe, so an earlier failure has no provider outcome to check.
        if ($browserAttempt->orderPersisted() === false) {
            return null;
        }

        try {
            $data = $this->orderPageStore->orderData(OrderData::pageUuid($browserAttempt->token()->orderUuid()));

            if ($data === null) {
                return null;
            }

            $purchase = new SavedPurchase($data);
            $this->assertSameBrowserAttempt($purchase, $browserAttempt);
            return $purchase->checkoutStatus;
        } catch (OrderQueryException|CheckoutInputException) {
            return null;
        }
    }

    /** This check never replays Session creation or updates the Order. */
    public function verifiedCheckoutStatus(SavedPurchase $purchase, BrowserAttempt $browserAttempt): CheckoutStatus
    {
        $this->assertSameBrowserAttempt($purchase, $browserAttempt);

        if ($purchase->openSessionAssociation === null) {
            return $purchase->checkoutStatus;
        }

        // Stripe can close an open Session before its webhook reaches the Order.
        $sessionRecord = $this->retrieveAssociatedSession(
            persistedAssociation: $purchase->openSessionAssociation,
            requestContext: $purchase->requestContext,
            sessionRequest: $purchase->sessionRequest,
        );

        return $this->associatedCheckoutStatus($sessionRecord);
    }

    public function create(
        CheckoutContext $checkoutContext,
        ?InitiatingShippingSnapshot $initiatingShippingSnapshot,
        AttemptBinding $binding,
        AttemptToken $token,
        ?string $guestReference,
        DateTimeImmutable $now,
        ?string $initiatingUrl = null,
        ?BrowserAttemptStore $attemptStore = null,
    ): CheckoutSessionPresentation {
        $binding->assertCompatibleCheckout($checkoutContext, $guestReference);

        // Only the winner of the locked recheck formats the Order number and customizes the request.
        $prepareAttempt = function () use (
            $checkoutContext,
            $initiatingShippingSnapshot,
            $binding,
            $token,
            $guestReference,
            $now,
            $initiatingUrl,
            $attemptStore,
        ): CheckoutAttempt {
            // A concurrent request may have saved the Order since authorization, even if it is now unreadable.
            if ($attemptStore?->orderPersisted($token, $now)) {
                throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }

            $order = $this->checkoutPreparationFactory->orderCreationContext(
                uuid: $token->orderUuid(),
                checkoutContext: $checkoutContext,
                cartRevision: $binding->cartRevision(),
            );
            $requestContext = $this->requestContextFactory->create(
                order: $order,
                configuration: $this->configuration,
                createdAt: $now,
                initiatingUrl: $initiatingUrl,
            );
            $sessionRequest = $this->checkoutPreparationFactory->sessionRequest($requestContext, $initiatingShippingSnapshot);

            return new CheckoutAttempt(
                order: $order,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
                binding: $binding,
                token: $token,
                guestReference: $guestReference,
                stripeApiVersion: $this->stripeApiVersion,
                credentialMode: $this->configuration->stripe()->secretKeyMode(),
                credentialFingerprint: $this->credentialFingerprint($order),
                createdAt: $now,
            );
        };

        $checkoutAttempt = $this->orderPageStore->createAttemptOnce(
            orderUuid: $token->orderUuid(),
            prepare: $prepareAttempt,
        );

        if ($checkoutAttempt instanceof SavedPurchase) {
            return $this->reuse(
                purchase: $checkoutAttempt,
                context: $checkoutContext,
                binding: $binding,
                token: $token,
                attemptStore: $attemptStore,
                now: $now,
            );
        }

        // A lost response must never let a later submission rebuild the request under the same key.
        $attemptStore?->markOrderPersisted($token, $binding, $now);

        return $this->createSession(
            requestContext: $checkoutAttempt->requestContext(),
            sessionRequest: $checkoutAttempt->sessionRequest(),
            idempotencyKey: $checkoutAttempt->idempotencyKey(),
            reused: false,
        );
    }

    private function reuse(
        SavedPurchase $purchase,
        CheckoutContext|BrowserAttemptContext $context,
        AttemptBinding $binding,
        AttemptToken $token,
        ?BrowserAttemptStore $attemptStore,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $this->assertSameAttempt(
            purchase: $purchase,
            context: $context,
            binding: $binding,
            token: $token,
        );

        // Creation may have stopped between saving the Order and updating the browser attempt.
        $attemptStore?->markOrderPersisted($token, $binding, $now);

        if ($purchase->checkoutStatus === CheckoutStatus::Creating && $now < $purchase->retryUntil) {
            // Either POST can be rejected while the other succeeds. Record the uncertainty before replaying.
            // https://docs.stripe.com/error-low-level#post-requests
            $purchase = $this->markCreationUncertain($purchase->requestContext->order()->pageUuid());
        }

        if ($purchase->openSessionAssociation !== null) {
            // Presentation credentials are intentionally not order content.
            // Retrieve the Session again to return a current URL/client secret.
            return $this->retrievePresentation(
                persistedAssociation: $purchase->openSessionAssociation,
                requestContext: $purchase->requestContext,
                sessionRequest: $purchase->sessionRequest,
            );
        }

        if (in_array($purchase->checkoutStatus, [CheckoutStatus::Creating, CheckoutStatus::CreationUncertain], true) === false) {
            throw CheckoutSessionException::closed($purchase->checkoutStatus);
        }

        if ($purchase->nonRetryableFailure !== null) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::forSessionFailure($purchase->nonRetryableFailure),
                retryable: false,
            );
        }

        if ($now >= $purchase->retryUntil) {
            // A webhook or another retry may have associated the Session since the first read.
            // Look up the UUID again because Kirby caches content on the original Page instance.
            $data = $this->orderPageStore->orderData($purchase->requestContext->order()->pageUuid())
                ?? throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            return $this->recoverRecordedOutcome(
                data: $data,
                requestContext: $purchase->requestContext,
                sessionRequest: $purchase->sessionRequest,
            ) ?? throw new CheckoutSessionException(CheckoutErrorCode::ATTEMPT_RETRY_EXPIRED);
        }

        // The original POST may still be in flight or its response may have been lost.
        // Reuse the saved request and key so both submissions address the same Stripe operation.
        // https://docs.stripe.com/api/idempotent_requests
        return $this->createSession(
            requestContext: $purchase->requestContext,
            sessionRequest: $purchase->sessionRequest,
            idempotencyKey: $purchase->idempotencyKey,
            reused: true,
        );
    }

    private function markCreationUncertain(string $orderPageUuid): SavedPurchase
    {
        $orderPage = $this->orderPageStore->update($orderPageUuid, static function (array $data): array {
            // The original request or a webhook may have settled creation since the first read.
            if ($data['checkoutStatus'] === CheckoutStatus::Creating->value) {
                $data['checkoutStatus'] = CheckoutStatus::CreationUncertain->value;
                $data['creationUncertainAt'] = OrderData::timestamp(new DateTimeImmutable());
            }

            return $data;
        });

        return new SavedPurchase($this->orderPageStore->data($orderPage));
    }

    private function assertSameBrowserAttempt(SavedPurchase $purchase, BrowserAttempt $browserAttempt): void
    {
        $this->assertSameAttempt(
            purchase: $purchase,
            context: $browserAttempt->context(),
            binding: AttemptBinding::fromBrowserAttempt($browserAttempt),
            token: $browserAttempt->token(),
        );
    }

    private function assertSameAttempt(
        SavedPurchase $purchase,
        CheckoutContext|BrowserAttemptContext $context,
        AttemptBinding $binding,
        AttemptToken $token,
    ): void {
        $persistedOrder = $purchase->requestContext->order();
        $binding->assertCompatibleOrder($persistedOrder, $purchase->guestReference);
        $binding->assertMatchesFingerprint($purchase->bindingFingerprint);

        // The embedded UUID locates a candidate Page; the nonce-bearing full token hash proves that candidate belongs to this exact attempt.
        if (hash_equals($purchase->tokenHash, $token->hash()) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uuid() !== $token->orderUuid()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $currency = $context instanceof CheckoutContext
            ? $context->currency()->getCurrencyCode()
            : $this->configuration->settings()->currency();

        if ($persistedOrder->currency() !== $currency) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uiMode() !== $context->uiMode() || $persistedOrder->languageCode() !== $context->languageCode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // A runtime upgrade must not retry the saved request under different API semantics.
        if ($purchase->stripeApiVersion !== $this->stripeApiVersion) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($purchase->credentialMode !== $this->configuration->stripe()->secretKeyMode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // Matching test/live mode does not prove that the current credential belongs to the original attempt.
        if (hash_equals($purchase->credentialFingerprint, $this->credentialFingerprint($persistedOrder)) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    // A slower submission can recover an Order created after that submission began.
    // Timestamp Stripe outcomes when recording them under the Order lock.
    private function createSession(
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
        string $idempotencyKey,
        bool $reused,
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
            );
            return $this->recoverRecordedOutcome(
                data: $this->orderPageStore->data($page),
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
                previous: $error,
            ) ?? throw $this->sessionException($error);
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
            );
            return $this->recoverRecordedOutcome(
                data: $this->orderPageStore->data($page),
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
                previous: $error,
            ) ?? throw $error;
        }

        try {
            $page = $this->associate(
                orderPageUuid: $orderPageUuid,
                session: $session,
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
            throw CheckoutSessionException::closed($status);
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
        CheckoutSessionAssociation $persistedAssociation,
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
    ): CheckoutSessionPresentation {
        $sessionRecord = $this->retrieveAssociatedSession($persistedAssociation, $requestContext, $sessionRequest);
        $checkoutStatus = $this->associatedCheckoutStatus($sessionRecord);

        if ($checkoutStatus !== CheckoutStatus::Open) {
            // Canonical state remains with reconciliation; this read only blocks presentation of a closed Session.
            throw CheckoutSessionException::closed($checkoutStatus);
        }

        return $this->presentation(
            requestContext: $requestContext,
            session: $this->sessionFactory->forPresentation($sessionRecord, $requestContext, $persistedAssociation),
            reused: true,
        );
    }

    private function retrieveAssociatedSession(
        CheckoutSessionAssociation $persistedAssociation,
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
    ): CheckoutSessionRecord {
        try {
            $sessionRecord = $this->sessionGateway->retrieve(sessionId: $persistedAssociation->sessionId());
        } catch (CheckoutSessionGatewayException $error) {
            throw $this->sessionException($error);
        }

        $association = $this->sessionFactory->association(
            record: $sessionRecord,
            order: $requestContext->order(),
            request: $sessionRequest,
            liveMode: $this->liveMode(),
        );

        if ($persistedAssociation->equals($association) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        return $sessionRecord;
    }

    private function associatedCheckoutStatus(CheckoutSessionRecord $sessionRecord): CheckoutStatus
    {
        return match ($sessionRecord->status) {
            Session::STATUS_OPEN => CheckoutStatus::Open,
            Session::STATUS_COMPLETE => CheckoutStatus::Complete,
            Session::STATUS_EXPIRED => CheckoutStatus::Expired,
            default => throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE),
        };
    }

    private function associate(string $orderPageUuid, CheckoutSession $session): OrderPage
    {
        $association = $session->association();
        $sessionId = $association->sessionId();
        $reduceOrder = function (array $data) use ($association): array {
            /** @var array<string, mixed> $data */
            return $this->associateOrderData($data, $association);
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
    private function associateOrderData(array $data, CheckoutSessionAssociation $association): array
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
        $data['checkoutOpenedAt'] = OrderData::timestamp(new DateTimeImmutable());

        return $data;
    }

    private function recordFailure(string $orderPageUuid, CheckoutSessionFailure $failure): OrderPage
    {
        $reduceOrder = function (array $data) use ($failure): array {
            /** @var array<string, mixed> $data */
            return $this->reduceFailure($data, $failure);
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
    private function reduceFailure(array $data, CheckoutSessionFailure $failure): array
    {
        $status = CheckoutStatus::from(OrderData::text($data['checkoutStatus']));

        // A concurrent request or webhook owns the stronger observation.
        // Late local failures must not age or modify that record.
        if (in_array($status, [CheckoutStatus::Creating, CheckoutStatus::CreationUncertain], true) === false) {
            return $data;
        }

        // A late timeout cannot lift a retry prohibition already saved by an overlapping request.
        // https://docs.stripe.com/error-low-level#should-retry
        if (SavedPurchase::nonRetryableFailureFromOrderData($data) !== null) {
            return $data;
        }

        $observedAt = OrderData::timestamp(new DateTimeImmutable());
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $checkoutAttempt['providerFailure'] = [
            ...$failure->toArray(),
            'occurredAt' => $observedAt,
        ];
        $data['checkoutAttempt'] = $checkoutAttempt;

        // Outcome certainty controls state; retry permission remains a separate persisted decision consulted by attempt reuse.
        if ($failure->type() === CheckoutSessionFailureType::Uncertain || $failure->type() === CheckoutSessionFailureType::Incompatible) {
            $data['checkoutStatus'] = CheckoutStatus::CreationUncertain->value;
            $data['creationUncertainAt'] ??= $observedAt;
        } elseif ($status === CheckoutStatus::Creating && $failure->isRetryable() === false) {
            $data['checkoutStatus'] = CheckoutStatus::CreationFailed->value;
            $data['creationFailedAt'] ??= $observedAt;
        }

        return $data;
    }

    /** @param array<string, mixed> $data Fresh Order data after a failed or expired creation attempt. */
    private function recoverRecordedOutcome(
        array $data,
        SessionRequestContext $requestContext,
        SessionRequest $sessionRequest,
        ?Throwable $previous = null,
    ): ?CheckoutSessionPresentation {
        $status = CheckoutStatus::from(OrderData::string($data['checkoutStatus']));

        if ($status === CheckoutStatus::Open) {
            try {
                $persistedAssociation = CheckoutSessionAssociation::fromOrderData($data, $sessionRequest);
            } catch (OrderDataException $error) {
                throw new CheckoutSessionException(
                    errorCode: CheckoutErrorCode::SESSION_INCOMPATIBLE,
                    previous: $error,
                );
            }

            return $this->retrievePresentation(
                persistedAssociation: $persistedAssociation,
                requestContext: $requestContext,
                sessionRequest: $sessionRequest,
            );
        }

        if (in_array($status, [CheckoutStatus::Complete, CheckoutStatus::Expired], true)) {
            throw CheckoutSessionException::closed($status);
        }

        // A concurrent submission may have recorded a stronger outcome than the failure we just observed.
        $nonRetryableFailure = SavedPurchase::nonRetryableFailureFromOrderData($data);

        if ($nonRetryableFailure !== null) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::forSessionFailure($nonRetryableFailure),
                previous: $previous,
                checkoutStatus: $status,
            );
        }

        // A temporary failure on replay says nothing about whether the original POST succeeded.
        if ($status === CheckoutStatus::CreationUncertain && $previous instanceof CheckoutSessionGatewayException) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::SESSION_UNCERTAIN,
                retryable: $previous->failure()->isRetryable(),
                previous: $previous,
                checkoutStatus: $status,
            );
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
