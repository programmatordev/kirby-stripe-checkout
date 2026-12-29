<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use Stripe\Checkout\Session;
use Stripe\Dispute;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\Refund;

/** @internal Selected, order-correlated facts from a verified Event; never its raw provider graph. */
final readonly class ReconciliationEvent
{
    public const REFUND_TYPES = [Event::REFUND_CREATED, Event::REFUND_UPDATED, Event::REFUND_FAILED];

    public const DISPUTE_TYPES = [Event::CHARGE_DISPUTE_CREATED, Event::CHARGE_DISPUTE_UPDATED, Event::CHARGE_DISPUTE_CLOSED, Event::CHARGE_DISPUTE_FUNDS_WITHDRAWN, Event::CHARGE_DISPUTE_FUNDS_REINSTATED];

    public const FINANCIAL_TYPES = [...self::REFUND_TYPES, ...self::DISPUTE_TYPES];

    public const CHECKOUT_SESSION_TYPES = [
        Event::CHECKOUT_SESSION_COMPLETED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
        Event::CHECKOUT_SESSION_ASYNC_PAYMENT_FAILED,
        Event::CHECKOUT_SESSION_EXPIRED,
    ];

    public const TYPES = [
        ...self::CHECKOUT_SESSION_TYPES,
        Event::PAYMENT_INTENT_REQUIRES_ACTION,
        ...self::FINANCIAL_TYPES,
    ];

    private function __construct(
        public string $id,
        public string $type,
        public int $createdAt,
        public string $resourceId,
        public ?PaymentAction $nextAction,
        public ?string $stripePaymentIntentId = null,
        public ?string $stripeChargeId = null,
    ) {}

    /** Selected financial envelopes establish identity before current parent ownership can be read. */
    public static function refundEnvelope(Event $stripeEvent, CredentialMode $credentialMode): self
    {
        return self::resourceEnvelope($stripeEvent, $credentialMode, Refund::OBJECT_NAME, self::REFUND_TYPES);
    }

    public static function disputeEnvelope(Event $stripeEvent, CredentialMode $credentialMode): self
    {
        return self::resourceEnvelope($stripeEvent, $credentialMode, Dispute::OBJECT_NAME, self::DISPUTE_TYPES);
    }

    /** @param list<string> $types */
    private static function resourceEnvelope(Event $stripeEvent, CredentialMode $credentialMode, string $objectName, array $types): self
    {
        $data = $stripeEvent->toArray();
        $object = self::financialObject($stripeEvent);
        $id = OrderData::string($data['id'] ?? null);
        $type = OrderData::string($data['type'] ?? null);
        $createdAt = OrderData::integer($data['created'] ?? null);
        $resourceId = OrderData::string($object['id'] ?? null);

        if (($data['object'] ?? null) !== Event::OBJECT_NAME || ($object['object'] ?? null) !== $objectName) {
            throw new OrderDataException();
        }

        if (in_array($type, $types, true) === false) {
            throw new OrderDataException();
        }

        if ($id === '') {
            throw new OrderDataException();
        }

        if ($resourceId === '') {
            throw new OrderDataException();
        }

        if ($createdAt < 0) {
            throw new OrderDataException();
        }

        if ($credentialMode === CredentialMode::Unknown || OrderData::boolean($data['livemode'] ?? null) !== ($credentialMode === CredentialMode::Live)) {
            throw new OrderDataException();
        }

        return new self(
            id: $id,
            type: $type,
            createdAt: $createdAt,
            resourceId: $resourceId,
            nextAction: null,
        );
    }

    public static function fromRefund(Event $stripeEvent, RefundSnapshot $refundSnapshot, CredentialMode $credentialMode): self
    {
        $eventEnvelope = self::refundEnvelope($stripeEvent, $credentialMode);
        $object = self::financialObject($stripeEvent);

        if ($eventEnvelope->resourceId !== $refundSnapshot->stripeRefundId()) {
            throw new OrderDataException();
        }

        if (strtoupper(OrderData::string($object['currency'] ?? null)) !== $refundSnapshot->amount()->getCurrency()->getCurrencyCode()) {
            throw new OrderDataException();
        }

        if (isset($object['payment_intent']) && $object['payment_intent'] !== $refundSnapshot->stripePaymentIntentId()) {
            throw new OrderDataException();
        }

        if (isset($object['charge']) && $object['charge'] !== $refundSnapshot->stripeChargeId()) {
            throw new OrderDataException();
        }

        return new self(
            id: $eventEnvelope->id,
            type: $eventEnvelope->type,
            createdAt: $eventEnvelope->createdAt,
            resourceId: $eventEnvelope->resourceId,
            nextAction: null,
            stripePaymentIntentId: $refundSnapshot->stripePaymentIntentId(),
            stripeChargeId: $refundSnapshot->stripeChargeId(),
        );
    }

    /** Historical payloads establish identity and parents; current reads supply status, amount, evidence and balance facts. */
    public static function fromDispute(Event $stripeEvent, DisputeSnapshot $disputeSnapshot, CredentialMode $credentialMode): self
    {
        $eventEnvelope = self::disputeEnvelope($stripeEvent, $credentialMode);
        $object = self::financialObject($stripeEvent);

        if ($eventEnvelope->resourceId !== $disputeSnapshot->stripeDisputeId()) {
            throw new OrderDataException();
        }

        if (strtoupper(OrderData::string($object['currency'] ?? null)) !== $disputeSnapshot->amount()->getCurrency()->getCurrencyCode()) {
            throw new OrderDataException();
        }

        if (isset($object['payment_intent']) && $object['payment_intent'] !== $disputeSnapshot->stripePaymentIntentId()) {
            throw new OrderDataException();
        }

        if (isset($object['charge']) && $object['charge'] !== $disputeSnapshot->stripeChargeId()) {
            throw new OrderDataException();
        }

        return new self(
            id: $eventEnvelope->id,
            type: $eventEnvelope->type,
            createdAt: $eventEnvelope->createdAt,
            resourceId: $eventEnvelope->resourceId,
            nextAction: null,
            stripePaymentIntentId: $disputeSnapshot->stripePaymentIntentId(),
            stripeChargeId: $disputeSnapshot->stripeChargeId(),
        );
    }

    /**
     * Signature verification belongs to the HTTP edge; this boundary checks ownership, mode and purchase identity.
     * Instruction-capture envelopes can be checked before a Session ID is available;
     * the reconciler must still prove their PaymentIntent backlink before processing them.
     */
    public static function fromStripe(Event $stripeEvent, OrderCreationContext $orderCreationContext, ?string $sessionId, CredentialMode $credentialMode): self
    {
        $data = $stripeEvent->toArray();
        $type = OrderData::string($data['type'] ?? null);
        $id = OrderData::string($data['id'] ?? null);
        $created = OrderData::integer($data['created'] ?? null);
        $eventData = $data['data'] ?? null;

        if (is_array($eventData) === false) {
            throw new OrderDataException();
        }

        $object = $eventData['object'] ?? null;

        if (is_array($object) === false) {
            throw new OrderDataException();
        }

        // Validate the selected envelope, not the full provider graph; action details use their own JSON boundary below.
        $metadata = OrderData::map($object['metadata'] ?? null);
        $liveMode = OrderData::boolean($data['livemode'] ?? null);
        $isAction = $type === Event::PAYMENT_INTENT_REQUIRES_ACTION;
        $resourceId = OrderData::nonEmptyString($object['id'] ?? null);

        if (in_array($type, self::TYPES, true) === false || in_array($type, self::FINANCIAL_TYPES, true)) {
            throw new OrderDataException();
        }

        if ($id === '') {
            throw new OrderDataException();
        }

        if ($created < 0) {
            throw new OrderDataException();
        }

        if (($data['object'] ?? null) !== Event::OBJECT_NAME) {
            throw new OrderDataException();
        }

        if (
            ($object['livemode'] ?? null) !== $liveMode
            || $credentialMode === CredentialMode::Unknown
            || $liveMode !== ($credentialMode === CredentialMode::Live)
        ) {
            throw new OrderDataException();
        }

        if (
            ($metadata[PluginMetadata::OWNER_KEY] ?? null) !== PluginMetadata::NAME
            || ($metadata[PluginMetadata::ORDER_KEY] ?? null) !== $orderCreationContext->pageUuid()
        ) {
            throw new OrderDataException();
        }

        if ($isAction) {
            // The reconciler checks the PaymentIntent backlink against saved or freshly retrieved Session evidence.
            if (($object['object'] ?? null) !== PaymentIntent::OBJECT_NAME) {
                throw new OrderDataException();
            }

            if (($object['status'] ?? null) !== PaymentIntent::STATUS_REQUIRES_ACTION) {
                throw new OrderDataException();
            }

            if (strtoupper(OrderData::text($object['currency'] ?? null)) !== $orderCreationContext->currency()) {
                throw new OrderDataException();
            }
        } else {
            if (
                ($object['object'] ?? null) !== Session::OBJECT_NAME
                || $resourceId !== $sessionId
                || ($object['client_reference_id'] ?? null) !== $orderCreationContext->pageUuid()
            ) {
                throw new OrderDataException();
            }
        }

        $action = $isAction ? ($object['next_action'] ?? null) : null;

        if ($action !== null && is_array($action) === false) {
            throw new OrderDataException();
        }

        return new self($id, $type, $created, $resourceId, PaymentAction::fromArray($action));
    }

    /** @return array<array-key, mixed> Selected fields are validated by the financial envelope/correlation rules. */
    private static function financialObject(Event $stripeEvent): array
    {
        $data = $stripeEvent->toArray()['data'] ?? null;

        if (is_array($data) === false) {
            throw new OrderDataException();
        }

        $object = $data['object'] ?? null;

        if (is_array($object) === false) {
            throw new OrderDataException();
        }

        // The Event can contain unrelated provider graphs; only the fields used above belong to this boundary.
        return $object;
    }
}
