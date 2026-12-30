<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\App;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ReconciliationEvent;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\StripeEventLedger;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Webhook\WebhookErrorCode;
use Stripe\Event;
use Stripe\Webhook;
use Throwable;
use UnexpectedValueException;

/** @internal Signed HTTP adapter; the reconciler owns purchase validation, provider reads and canonical commits. */
final class WebhookEndpoint
{
    public const HEADERS = ['Cache-Control' => 'no-store'];

    private const HTTP_NO_CONTENT = 204;
    private const HTTP_BAD_REQUEST = 400;
    private const HTTP_INTERNAL_SERVER_ERROR = 500;
    private const HTTP_SERVICE_UNAVAILABLE = 503;

    private readonly OrderPageStore $orderPageStore;

    public function __construct(private readonly App $kirby)
    {
        $this->orderPageStore = new OrderPageStore($kirby);
    }

    public function respond(): Response
    {
        try {
            $webhookSecret = (new ConfigurationResolver())->stripeWebhookSecret($this->kirby->options());
        } catch (ConfigurationException $error) {
            return $this->response(self::HTTP_INTERNAL_SERVER_ERROR, $error->errorCode());
        }

        if ($webhookSecret === null) {
            return $this->response(self::HTTP_SERVICE_UNAVAILABLE, WebhookErrorCode::PROCESSING_UNAVAILABLE);
        }

        // Body parsing/string conversion changes signed bytes; use Kirby's original contents exactly once.
        try {
            $body = $this->kirby->request()->body()->contents();
            $signature = $this->kirby->request()->header('Stripe-Signature');
        } catch (Throwable) {
            return $this->response(self::HTTP_INTERNAL_SERVER_ERROR, WebhookErrorCode::PROCESSING_UNAVAILABLE);
        }

        if (is_string($body) === false || is_string($signature) === false) {
            return $this->response(self::HTTP_BAD_REQUEST, WebhookErrorCode::SIGNATURE_INVALID);
        }

        // The Stripe SDK can emit PHP warnings for header fragments without '='.
        // Contain that reproduced parsing gap inside verification without retaining payload-bearing SDK errors.
        set_error_handler(static function (): never {
            throw new UnexpectedValueException();
        });

        try {
            // Keep Stripe's five-minute replay tolerance and support for overlapping v1 signatures.
            // https://docs.stripe.com/webhooks#preventing-replay-attacks
            $stripeEvent = Webhook::constructEvent($body, $signature, $webhookSecret);
        } catch (Throwable) {
            return $this->response(self::HTTP_BAD_REQUEST, WebhookErrorCode::SIGNATURE_INVALID);
        } finally {
            restore_error_handler();
        }

        try {
            $httpStatus = $this->process($stripeEvent);
        } catch (Throwable) {
            return $this->response(self::HTTP_INTERNAL_SERVER_ERROR, WebhookErrorCode::PROCESSING_UNAVAILABLE);
        }

        return $this->response($httpStatus, $httpStatus === self::HTTP_BAD_REQUEST ? WebhookErrorCode::PAYLOAD_INVALID : null);
    }

    private function process(Event $stripeEvent): int
    {
        $stripeEventData = $stripeEvent->toArray();
        $stripeEventId = $stripeEventData['id'] ?? null;
        $stripeEventType = $stripeEventData['type'] ?? null;
        $payload = $stripeEventData['data'] ?? null;

        if (($stripeEventData['object'] ?? null) !== Event::OBJECT_NAME) {
            return self::HTTP_BAD_REQUEST;
        }

        if (is_string($stripeEventId) === false || $stripeEventId === '') {
            return self::HTTP_BAD_REQUEST;
        }

        if (is_string($stripeEventType) === false || $stripeEventType === '') {
            return self::HTTP_BAD_REQUEST;
        }

        if (in_array($stripeEventType, ReconciliationEvent::TYPES, true) === false) {
            return self::HTTP_NO_CONTENT;
        }

        if (is_array($payload) === false) {
            return self::HTTP_BAD_REQUEST;
        }

        $object = $payload['object'] ?? null;

        if (is_array($object) === false) {
            return self::HTTP_BAD_REQUEST;
        }

        if (in_array($stripeEventType, ReconciliationEvent::FINANCIAL_TYPES, true)) {
            return $this->processFinancialEvent($stripeEvent);
        }

        $metadata = $object['metadata'] ?? [];

        if (is_array($metadata) === false) {
            return self::HTTP_BAD_REQUEST;
        }

        if (($metadata[PluginMetadata::OWNER_KEY] ?? null) !== PluginMetadata::NAME) {
            return self::HTTP_NO_CONTENT;
        }

        $orderPageUuid = $metadata[PluginMetadata::ORDER_KEY] ?? null;
        $orderPageUuid = is_string($orderPageUuid) ? $orderPageUuid : null;

        try {
            $storedOrder = $orderPageUuid === null ? null : $this->orderPageStore->readOrder($orderPageUuid);

            if ($storedOrder === null) {
                return $this->failure($stripeEvent, $orderPageUuid, self::HTTP_INTERNAL_SERVER_ERROR);
            }

            if ($stripeEventType === Event::PAYMENT_INTENT_REQUIRES_ACTION) {
                $orderData = $storedOrder->data;
                $sessionId = $orderData['stripeCheckoutSessionId'] ?? null;

                // An early action needs the saved Session backlink, not completion or a pending-payment transition.
                if ($sessionId === null) {
                    $checkoutAttemptData = OrderData::map($orderData['checkoutAttempt']);
                    // Missing association is temporary only if the selected Event facts fit the saved purchase.
                    // The action envelope does not need a Session ID; its eventual backlink remains the reconciler's rule.
                    ReconciliationEvent::fromStripe(
                        stripeEvent: $stripeEvent,
                        orderCreationContext: OrderSerializer::orderCreationContext($orderData),
                        sessionId: null,
                        credentialMode: CredentialMode::from(OrderData::string($checkoutAttemptData['credentialMode'])),
                    );

                    return $this->failure($stripeEvent, $orderPageUuid, self::HTTP_SERVICE_UNAVAILABLE);
                }
            } else {
                $sessionId = $object['id'] ?? null;
            }

            if (is_string($sessionId) === false || $sessionId === '') {
                return $this->failure($stripeEvent, $orderPageUuid, self::HTTP_INTERNAL_SERVER_ERROR);
            }

            (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcileResult($storedOrder, $sessionId, $stripeEvent);

            return self::HTTP_NO_CONTENT;
        } catch (Throwable $error) {
            return $this->processingFailure($stripeEvent, $orderPageUuid, $error);
        }
    }

    private function processFinancialEvent(Event $stripeEvent): int
    {
        $orderPageUuid = null;

        try {
            $checkoutSessionReconciler = (new RuntimeFactory($this->kirby))->checkoutSessionReconciler();
            $financialCorrelation = $checkoutSessionReconciler->financialCorrelation($stripeEvent);

            if ($financialCorrelation === null) {
                return self::HTTP_NO_CONTENT;
            }

            $orderPageUuid = $financialCorrelation->orderPageUuid;
            $checkoutSessionReconciler->reconcileFinancialEvent($financialCorrelation);

            return self::HTTP_NO_CONTENT;
        } catch (Throwable $error) {
            return $this->processingFailure($stripeEvent, $orderPageUuid, $error);
        }
    }

    private function processingFailure(Event $stripeEvent, ?string $orderPageUuid, Throwable $error): int
    {
        if ($error instanceof ConfigurationException) {
            // Invalid payload retention can block the Order write after event correlation succeeds.
            // Preserve the configuration error so the store can correct it before redelivery.
            $httpStatus = $error->errorCode() === ConfigurationErrorCode::CREDENTIAL_MISSING
                ? self::HTTP_SERVICE_UNAVAILABLE : self::HTTP_INTERNAL_SERVER_ERROR;

            return $this->failure($stripeEvent, $orderPageUuid, $httpStatus, $error->errorCode());
        }

        $retryable = ($error instanceof CheckoutSessionException || $error instanceof OrderStorageException)
            && $error->isRetryable();

        return $this->failure($stripeEvent, $orderPageUuid, $retryable ? self::HTTP_SERVICE_UNAVAILABLE : self::HTTP_INTERNAL_SERVER_ERROR);
    }

    private function failure(Event $stripeEvent, ?string $orderPageUuid, int $httpStatus, ?string $errorCode = null): int
    {
        // A concurrent processor may have committed before this processor failed or lost its response.
        // Acknowledge that durable outcome; Stripe retries every non-2xx response, including 400/500.
        // https://docs.stripe.com/webhooks#automatic-retries
        if ($this->isStripeEventProcessed($stripeEvent, $orderPageUuid)) {
            return self::HTTP_NO_CONTENT;
        }

        $errorCode ??= $httpStatus === self::HTTP_SERVICE_UNAVAILABLE ? WebhookErrorCode::PROCESSING_UNAVAILABLE : WebhookErrorCode::CORRELATION_INVALID;
        error_log('Stripe Checkout: ' . $errorCode);

        return $httpStatus;
    }

    /**
     * Exceptional-path check; the reconciler owns normal duplicate handling.
     * Reload current order evidence through the shared store because another processor may have committed since the initial lookup.
     */
    private function isStripeEventProcessed(Event $stripeEvent, ?string $orderPageUuid): bool
    {
        try {
            $orderData = $orderPageUuid === null ? null : $this->orderPageStore->orderData($orderPageUuid);

            if ($orderData === null) {
                return false;
            }

            $checkoutAttemptData = OrderData::map($orderData['checkoutAttempt']);
            $credentialMode = CredentialMode::from(OrderData::string($checkoutAttemptData['credentialMode']));
            $stripeEventType = $stripeEvent->toArray()['type'] ?? null;

            if (in_array($stripeEventType, ReconciliationEvent::REFUND_TYPES, true)) {
                $eventEnvelope = ReconciliationEvent::refundEnvelope($stripeEvent, $credentialMode);

                foreach (OrderData::list($orderData['refunds'] ?? []) as $item) {
                    $refundSnapshot = RefundSnapshot::fromArray(OrderData::map($item));

                    if ($refundSnapshot->stripeRefundId() === $eventEnvelope->resourceId) {
                        $reconciliationEvent = ReconciliationEvent::fromFinancialSnapshot($stripeEvent, $refundSnapshot, $credentialMode);
                        /** @var list<array<string, mixed>> $stripeEvents */
                        $stripeEvents = $orderData['events'] ?? [];

                        return StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent);
                    }
                }

                return false;
            }

            if (in_array($stripeEventType, ReconciliationEvent::DISPUTE_TYPES, true)) {
                $eventEnvelope = ReconciliationEvent::disputeEnvelope($stripeEvent, $credentialMode);

                foreach (OrderData::list($orderData['disputes'] ?? []) as $item) {
                    $disputeSnapshot = DisputeSnapshot::fromArray(OrderData::map($item));

                    if ($disputeSnapshot->stripeDisputeId() === $eventEnvelope->resourceId) {
                        $reconciliationEvent = ReconciliationEvent::fromFinancialSnapshot($stripeEvent, $disputeSnapshot, $credentialMode);
                        /** @var list<array<string, mixed>> $stripeEvents */
                        $stripeEvents = $orderData['events'] ?? [];

                        return StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent);
                    }
                }

                return false;
            }

            $payload = $stripeEvent->toArray()['data'] ?? null;
            $object = is_array($payload) ? $payload['object'] ?? null : null;
            $resourceId = is_array($object) ? $object['id'] ?? null : null;
            $sessionId = $orderData['stripeCheckoutSessionId'] ?? $resourceId;

            if (is_string($sessionId) === false) {
                return false;
            }

            // Reuse the owning boundary before acknowledging exceptional-path evidence.
            // Matching only an Event ID would hide contradictions in a reused ID's time, mode or purchase identity.
            $reconciliationEvent = ReconciliationEvent::fromStripe($stripeEvent, OrderSerializer::orderCreationContext($orderData), $sessionId, $credentialMode);

            if ($reconciliationEvent->type === Event::PAYMENT_INTENT_REQUIRES_ACTION && $reconciliationEvent->resourceId !== ($orderData['stripePaymentIntentId'] ?? null)) {
                return false;
            }

            /** @var list<array<string, mixed>> $stripeEvents Validated by the persistence boundary. */
            $stripeEvents = $orderData['events'] ?? [];

            return StripeEventLedger::isComplete($stripeEvents, $reconciliationEvent);
        } catch (Throwable) {
            // Without validated durable evidence, preserve the processing failure for Stripe's retry.
        }

        return false;
    }

    private function response(int $httpStatus, ?string $errorCode = null): Response
    {
        if ($errorCode !== null) {
            error_log('Stripe Checkout: ' . $errorCode);
        }

        return new Response('', code: $httpStatus, headers: self::HEADERS);
    }
}
