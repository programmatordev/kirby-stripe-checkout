<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSessionPresentation;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\CheckoutSettings;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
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
use Throwable;

/** Creates, resumes, and repairs one persisted idempotent Checkout Session attempt. */
final class CheckoutSessionCreator
{
    /** @param Closure(): CheckoutPreparationFactory $checkoutPreparationFactory */
    public function __construct(
        private readonly CheckoutSettings $checkoutSettings,
        private readonly StripeConfiguration $stripeConfiguration,
        private readonly SessionRequestContextFactory $sessionRequestContextFactory,
        private readonly OrderPageStore $orderPageStore,
        private readonly BrowserAttemptStore $browserAttemptStore,
        private readonly CheckoutSessionGatewayInterface $sessionGateway,
        private readonly Closure $checkoutPreparationFactory,
        private readonly string $stripeApiVersion,
        private readonly CheckoutSessionFactory $checkoutSessionFactory = new CheckoutSessionFactory(),
    ) {}

    public function submit(
        CheckoutSubmission $checkoutSubmission,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $browserAttempt = $checkoutSubmission->attempt();
        $purchase = $checkoutSubmission->purchase();

        // Another request may have saved the Order while we resolved products or quoted shipping.
        // Once binding confirms persistence, only the saved request can be used, even if the Order is temporarily unreadable.
        if ($purchase instanceof NewPurchase && $browserAttempt->orderPersisted()) {
            $data = $this->orderPageStore->orderData(OrderData::pageUuid($browserAttempt->token()->orderUuid()))
                ?? throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            $purchase = new SavedPurchase($data);
        }

        if ($purchase instanceof SavedPurchase) {
            return $this->reuse(
                purchase: $purchase,
                browserAttempt: $browserAttempt,
                submissionContext: $browserAttempt->context(),
                attemptBinding: AttemptBinding::fromBrowserAttempt($browserAttempt),
                now: $now,
            );
        }

        return $this->create($purchase, $browserAttempt, $now);
    }

    /** A failed validation can consult the winning Order, but must never contact Stripe. */
    public function verifiedSavedPurchase(BrowserAttempt $browserAttempt): ?SavedPurchase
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

            $savedPurchase = new SavedPurchase($data);
            $this->assertSameBrowserAttempt($savedPurchase, $browserAttempt);
            return $savedPurchase;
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
        $checkoutSessionRecord = $this->retrieveAssociatedSession(
            persistedAssociation: $purchase->openSessionAssociation,
            sessionRequestContext: $purchase->sessionRequestContext,
            sessionRequest: $purchase->sessionRequest,
        );

        return $this->associatedCheckoutStatus($checkoutSessionRecord);
    }

    private function create(
        NewPurchase $purchase,
        BrowserAttempt $browserAttempt,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $purchase->attemptBinding->assertCompatibleCheckout($purchase->checkoutContext, $browserAttempt->context()->guestReference());

        // Only the winner of the locked recheck formats the Order number and customizes the request.
        $prepareAttempt = function () use ($purchase, $browserAttempt, $now): CheckoutAttempt {
            // A concurrent request may have saved the Order since authorization, even if it is now unreadable.
            if ($this->browserAttemptStore->orderPersisted($browserAttempt->token(), $now)) {
                throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }

            $checkoutPreparationFactory = ($this->checkoutPreparationFactory)();
            $orderCreationContext = $checkoutPreparationFactory->orderCreationContext(
                orderUuid: $browserAttempt->token()->orderUuid(),
                checkoutContext: $purchase->checkoutContext,
                cartRevision: $purchase->attemptBinding->cartRevision(),
            );
            $sessionRequestContext = $this->sessionRequestContextFactory->create(
                orderCreationContext: $orderCreationContext,
                checkoutSettings: $this->checkoutSettings,
                createdAt: $now,
                destinations: $purchase->destinations,
                initiatingUrl: $browserAttempt->initiatingUrl(),
            );
            $sessionRequest = $checkoutPreparationFactory->sessionRequest(
                $sessionRequestContext,
                $purchase->initiatingShippingSnapshot,
            );

            return new CheckoutAttempt(
                orderCreationContext: $orderCreationContext,
                sessionRequestContext: $sessionRequestContext,
                sessionRequest: $sessionRequest,
                attemptBinding: $purchase->attemptBinding,
                attemptToken: $browserAttempt->token(),
                guestReference: $browserAttempt->context()->guestReference(),
                stripeApiVersion: $this->stripeApiVersion,
                credentialMode: $this->stripeConfiguration->secretKeyMode(),
                credentialFingerprint: $this->credentialFingerprint($orderCreationContext),
                createdAt: $now,
            );
        };

        $checkoutAttempt = $this->orderPageStore->createAttemptOnce(
            orderUuid: $browserAttempt->token()->orderUuid(),
            prepare: $prepareAttempt,
        );

        if ($checkoutAttempt instanceof SavedPurchase) {
            // This submission bound a live purchase before it knew about the saved Order.
            // Compare those facts with the winning Order, including the prices resolved for this submission.
            return $this->reuse(
                purchase: $checkoutAttempt,
                browserAttempt: $browserAttempt,
                submissionContext: $purchase->checkoutContext,
                attemptBinding: $purchase->attemptBinding,
                now: $now,
            );
        }

        // A lost response must never let a later submission rebuild the request under the same key.
        $this->browserAttemptStore->markOrderPersisted($browserAttempt->token(), $purchase->attemptBinding, $now);

        return $this->createSession(
            sessionRequestContext: $checkoutAttempt->sessionRequestContext(),
            sessionRequest: $checkoutAttempt->sessionRequest(),
            idempotencyKey: $checkoutAttempt->idempotencyKey(),
            reused: false,
        );
    }

    private function reuse(
        SavedPurchase $purchase,
        BrowserAttempt $browserAttempt,
        CheckoutContext|BrowserAttemptContext $submissionContext,
        AttemptBinding $attemptBinding,
        DateTimeImmutable $now,
    ): CheckoutSessionPresentation {
        $this->assertSameAttempt($purchase, $submissionContext, $attemptBinding, $browserAttempt->token());

        // Creation may have stopped between saving the Order and updating the browser attempt.
        if ($browserAttempt->orderPersisted() === false) {
            $this->browserAttemptStore->markOrderPersisted($browserAttempt->token(), $attemptBinding, $now);
        }

        if ($purchase->checkoutStatus === CheckoutStatus::Creating && $now < $purchase->retryUntil) {
            // Either POST can be rejected while the other succeeds. Record the uncertainty before replaying.
            // https://docs.stripe.com/error-low-level#post-requests
            $purchase = $this->markCreationUncertain($purchase->sessionRequestContext->order()->pageUuid());
        }

        if ($purchase->openSessionAssociation !== null) {
            // Presentation credentials are intentionally not order content.
            // Retrieve the Session again to return a current URL/client secret.
            return $this->retrievePresentation(
                persistedAssociation: $purchase->openSessionAssociation,
                sessionRequestContext: $purchase->sessionRequestContext,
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
            $data = $this->orderPageStore->orderData($purchase->sessionRequestContext->order()->pageUuid())
                ?? throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            return $this->recoverRecordedOutcome(
                data: $data,
                sessionRequestContext: $purchase->sessionRequestContext,
                sessionRequest: $purchase->sessionRequest,
            ) ?? throw new CheckoutSessionException(CheckoutErrorCode::ATTEMPT_RETRY_EXPIRED);
        }

        // The original POST may still be in flight or its response may have been lost.
        // Reuse the saved request and key so both submissions address the same Stripe operation.
        // https://docs.stripe.com/api/idempotent_requests
        return $this->createSession(
            sessionRequestContext: $purchase->sessionRequestContext,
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
            submissionContext: $browserAttempt->context(),
            attemptBinding: AttemptBinding::fromBrowserAttempt($browserAttempt),
            attemptToken: $browserAttempt->token(),
        );
    }

    private function assertSameAttempt(
        SavedPurchase $purchase,
        CheckoutContext|BrowserAttemptContext $submissionContext,
        AttemptBinding $attemptBinding,
        AttemptToken $attemptToken,
    ): void {
        $persistedOrder = $purchase->sessionRequestContext->order();
        $attemptBinding->assertCompatibleOrder($persistedOrder, $purchase->guestReference);
        $attemptBinding->assertMatchesFingerprint($purchase->bindingFingerprint);

        // The embedded UUID locates a candidate Page; the nonce-bearing full token hash proves that candidate belongs to this exact attempt.
        if (hash_equals($purchase->tokenHash, $attemptToken->hash()) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uuid() !== $attemptToken->orderUuid()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $currency = $submissionContext instanceof CheckoutContext
            ? $submissionContext->currency()->getCurrencyCode()
            : $this->checkoutSettings->currency;

        if ($persistedOrder->currency() !== $currency) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($persistedOrder->uiMode() !== $submissionContext->uiMode() || $persistedOrder->languageCode() !== $submissionContext->languageCode()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // A runtime upgrade must not retry the saved request under different API semantics.
        if ($purchase->stripeApiVersion !== $this->stripeApiVersion) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($purchase->credentialMode !== $this->stripeConfiguration->secretKeyMode()) {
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
        SessionRequestContext $sessionRequestContext,
        SessionRequest $sessionRequest,
        string $idempotencyKey,
        bool $reused,
    ): CheckoutSessionPresentation {
        $orderPageUuid = $sessionRequestContext->order()->pageUuid();

        try {
            $checkoutSessionRecord = $this->sessionGateway->create(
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
                sessionRequestContext: $sessionRequestContext,
                sessionRequest: $sessionRequest,
                previous: $error,
            ) ?? throw $this->sessionException($error);
        }

        try {
            // Treat every SDK response as untrusted until its correlation and presentation facts agree with the exact persisted request.
            $checkoutSession = $this->checkoutSessionFactory->fromRecord(
                checkoutSessionRecord: $checkoutSessionRecord,
                sessionRequestContext: $sessionRequestContext,
                sessionRequest: $sessionRequest,
                liveMode: $this->liveMode(),
            );
        } catch (CheckoutSessionException $error) {
            $page = $this->recordFailure(
                orderPageUuid: $orderPageUuid,
                failure: CheckoutSessionFailure::fromProvider(
                    type: CheckoutSessionFailureType::Incompatible,
                    retryable: false,
                    requestId: $checkoutSessionRecord->requestId,
                ),
            );
            return $this->recoverRecordedOutcome(
                data: $this->orderPageStore->data($page),
                sessionRequestContext: $sessionRequestContext,
                sessionRequest: $sessionRequest,
                previous: $error,
            ) ?? throw $error;
        }

        try {
            $page = $this->associate(
                orderPageUuid: $orderPageUuid,
                checkoutSession: $checkoutSession,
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

        if ($persistedAssociation->equals($checkoutSession->association()) === false) {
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
            sessionRequestContext: $sessionRequestContext,
            checkoutSession: $checkoutSession,
            reused: $reused,
        );
    }

    private function retrievePresentation(
        CheckoutSessionAssociation $persistedAssociation,
        SessionRequestContext $sessionRequestContext,
        SessionRequest $sessionRequest,
    ): CheckoutSessionPresentation {
        $checkoutSessionRecord = $this->retrieveAssociatedSession($persistedAssociation, $sessionRequestContext, $sessionRequest);
        $checkoutStatus = $this->associatedCheckoutStatus($checkoutSessionRecord);

        if ($checkoutStatus !== CheckoutStatus::Open) {
            // Canonical state remains with reconciliation; this read only blocks presentation of a closed Session.
            throw CheckoutSessionException::closed($checkoutStatus);
        }

        return $this->presentation(
            sessionRequestContext: $sessionRequestContext,
            checkoutSession: $this->checkoutSessionFactory->forPresentation($checkoutSessionRecord, $sessionRequestContext, $persistedAssociation),
            reused: true,
        );
    }

    private function retrieveAssociatedSession(
        CheckoutSessionAssociation $persistedAssociation,
        SessionRequestContext $sessionRequestContext,
        SessionRequest $sessionRequest,
    ): CheckoutSessionRecord {
        try {
            $checkoutSessionRecord = $this->sessionGateway->retrieve(sessionId: $persistedAssociation->sessionId());
        } catch (CheckoutSessionGatewayException $error) {
            throw $this->sessionException($error);
        }

        $association = $this->checkoutSessionFactory->association(
            checkoutSessionRecord: $checkoutSessionRecord,
            orderCreationContext: $sessionRequestContext->order(),
            sessionRequest: $sessionRequest,
            liveMode: $this->liveMode(),
        );

        if ($persistedAssociation->equals($association) === false) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        }

        return $checkoutSessionRecord;
    }

    private function associatedCheckoutStatus(CheckoutSessionRecord $checkoutSessionRecord): CheckoutStatus
    {
        return CheckoutStatus::fromStripe($checkoutSessionRecord->status)
            ?? throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE);
    }

    private function associate(string $orderPageUuid, CheckoutSession $checkoutSession): OrderPage
    {
        $association = $checkoutSession->association();
        $sessionId = $association->sessionId();
        $reduceOrder = function (array $data) use ($association): array {
            /** @var array<string, mixed> $data */
            return $this->associateOrderData($data, $association);
        };
        // A matching concurrent association is reuse, not a second Session-created notification.
        $selectNotifications = static fn(array $before, array $after): array => isset($before['stripeCheckoutSessionId']) === false && isset($after['stripeCheckoutSessionId'])
            ? [new LifecycleNotification(LifecycleEventType::SessionCreated)] : [];

        return $this->orderPageStore->update(
            orderPageUuid: $orderPageUuid,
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
            orderPageUuid: $orderPageUuid,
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
        SessionRequestContext $sessionRequestContext,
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
                sessionRequestContext: $sessionRequestContext,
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
        SessionRequestContext $sessionRequestContext,
        CheckoutSession $checkoutSession,
        bool $reused,
    ): CheckoutSessionPresentation {
        $uiMode = $sessionRequestContext->uiMode();

        return new CheckoutSessionPresentation(
            uiMode: $uiMode,
            orderPageUuid: $sessionRequestContext->order()->pageUuid(),
            reused: $reused,
            redirectUrl: $uiMode === UiMode::Hosted ? $checkoutSession->url() : null,
            clientSecret: $uiMode === UiMode::Embedded ? $checkoutSession->clientSecret() : null,
        );
    }

    private function liveMode(): ?bool
    {
        return match ($this->stripeConfiguration->secretKeyMode()) {
            CredentialMode::Live => true,
            CredentialMode::Test => false,
            CredentialMode::Unknown => null,
        };
    }

    private function credentialFingerprint(OrderCreationContext $orderCreationContext): string
    {
        return $this->stripeConfiguration->secretKeyFingerprint($orderCreationContext->pageUuid());
    }
}
