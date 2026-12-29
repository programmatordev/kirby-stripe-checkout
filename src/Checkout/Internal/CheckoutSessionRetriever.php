<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\FinalLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\PaymentSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionReconciliationRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\Exception\CheckoutSessionGatewayException;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\Internal\CheckoutSessionSnapshotNormalizer;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\LineItem;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod;
use Stripe\Price;
use Throwable;

/**
 * @internal Reads and correlates a complete provider observation against frozen purchase evidence.
 * No current product/settings resolution, persistence, state reduction or observer dispatch occurs here.
 */
final class CheckoutSessionRetriever
{
    public function __construct(
        private readonly CheckoutSessionGatewayInterface $checkoutSessionGateway,
        private readonly CheckoutSessionSnapshotNormalizer $checkoutSessionSnapshotNormalizer = new CheckoutSessionSnapshotNormalizer(),
        private readonly CheckoutSessionFactory $checkoutSessionFactory = new CheckoutSessionFactory(),
    ) {}

    public function sessionForPaymentIntent(string $paymentIntentId): ?string
    {
        try {
            return $this->checkoutSessionGateway->sessionForPaymentIntent($paymentIntentId);
        } catch (CheckoutSessionGatewayException $error) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::forSessionFailure($error->failure()->type()),
                retryable: $error->failure()->isRetryable(),
                previous: $error,
            );
        }
    }

    /**
     * $orderCreationContext and $sessionRequest are the saved attempt's frozen purchase evidence,
     * not a fresh projection of the current storefront.
     */
    public function retrieve(
        string $sessionId,
        OrderCreationContext $orderCreationContext,
        SessionRequest $sessionRequest,
        CredentialMode $credentialMode,
        ?CheckoutSessionAssociation $savedAssociation = null,
    ): CheckoutSessionObservation {
        try {
            $checkoutSessionReconciliationRecord = $this->checkoutSessionGateway->retrieveForReconciliation($sessionId);
        } catch (CheckoutSessionGatewayException $error) {
            throw new CheckoutSessionException(
                errorCode: CheckoutErrorCode::forSessionFailure($error->failure()->type()),
                retryable: $error->failure()->isRetryable(),
                previous: $error,
            );
        }

        try {
            $parameters = $sessionRequest->parameters();
            $checkoutSessionRecord = $checkoutSessionReconciliationRecord->session;

            if ($checkoutSessionRecord->id !== $sessionId) {
                throw new OrderDataException();
            }

            $currentAssociation = $this->checkoutSessionFactory->association(
                checkoutSessionRecord: $checkoutSessionRecord,
                orderCreationContext: $orderCreationContext,
                sessionRequest: $sessionRequest,
                liveMode: match ($credentialMode) {
                    CredentialMode::Test => false,
                    CredentialMode::Live => true,
                    CredentialMode::Unknown => null,
                },
            );

            // A read can precede local association, but an existing association's Session and generated Rate references must never be replaced.
            if ($savedAssociation !== null && $savedAssociation->equals($currentAssociation) === false) {
                throw new OrderDataException();
            }

            $finalLineItems = $this->finalLineItems($checkoutSessionReconciliationRecord, $orderCreationContext, $parameters);
            $checkoutSessionSnapshot = $this->checkoutSessionSnapshotNormalizer->normalizeForReconciliation($checkoutSessionReconciliationRecord);
            $this->validateShipping($checkoutSessionRecord, $checkoutSessionSnapshot, $currentAssociation, $parameters);
            $subtotal = $this->amount($checkoutSessionRecord->amountSubtotal, $orderCreationContext->currency());
            $total = $this->amount($checkoutSessionRecord->amountTotal, $orderCreationContext->currency());
            $lineSubtotal = Money::zero($orderCreationContext->currency());
            $lineTotal = Money::zero($orderCreationContext->currency());

            foreach ($finalLineItems as $finalLineItemSnapshot) {
                $lineSubtotal = $lineSubtotal->plus($finalLineItemSnapshot->subtotal());
                $lineTotal = $lineTotal->plus($finalLineItemSnapshot->total());
            }

            $shippingTotal = $checkoutSessionSnapshot->shippingTotal();

            if ($shippingTotal !== null) {
                $lineTotal = $lineTotal->plus(Money::of($shippingTotal, $orderCreationContext->currency()));
            }

            // Compare returned allocations, not a locally reconstructed VAT equation.
            if ($subtotal->isEqualTo($lineSubtotal) === false || $total->isEqualTo($lineTotal) === false) {
                throw new OrderDataException();
            }

            return new CheckoutSessionObservation(
                association: $currentAssociation,
                status: $checkoutSessionRecord->status ?? throw new OrderDataException(),
                paymentStatus: $checkoutSessionRecord->paymentStatus ?? throw new OrderDataException(),
                liveMode: $checkoutSessionRecord->liveMode ?? throw new OrderDataException(),
                createdAt: $checkoutSessionRecord->createdAt ?? throw new OrderDataException(),
                expiresAt: $checkoutSessionRecord->expiresAt ?? throw new OrderDataException(),
                requestId: $checkoutSessionRecord->requestId,
                stripeInvoiceId: $checkoutSessionRecord->invoiceId === null ? null : OrderData::nonEmptyString($checkoutSessionRecord->invoiceId),
                subtotal: $subtotal,
                total: $total,
                lineItems: $finalLineItems,
                payment: $this->payment($checkoutSessionReconciliationRecord, $orderCreationContext, $parameters, $total),
                snapshot: $checkoutSessionSnapshot,
            );
        } catch (Throwable $error) {
            throw new CheckoutSessionException(CheckoutErrorCode::SESSION_INCOMPATIBLE, previous: $error);
        }
    }

    /** @param array<string, mixed> $parameters
     * @return list<FinalLineItemSnapshot>
     */
    private function finalLineItems(
        CheckoutSessionReconciliationRecord $checkoutSessionReconciliationRecord,
        OrderCreationContext $orderCreationContext,
        array $parameters,
    ): array {
        $stripeLineItems = $checkoutSessionReconciliationRecord->lineItems;
        $expectedLines = OrderData::list($parameters['line_items'] ?? null);
        $initiatingLineItems = $orderCreationContext->lineItems();

        if (count($stripeLineItems) !== count($expectedLines) || count($stripeLineItems) !== count($initiatingLineItems)) {
            throw new OrderDataException();
        }

        // Metadata identifies the initiating position even when provider pages arrive in another order or several lines reference the same product.
        $expectedByIdentity = [];

        foreach ($expectedLines as $index => $expectedLine) {
            $expectedLine = $this->map($expectedLine);
            $metadata = $this->map($expectedLine['metadata'] ?? null);
            $identity = OrderData::text($metadata[PluginMetadata::LINE_KEY] ?? null);

            if (isset($expectedByIdentity[$identity])) {
                throw new OrderDataException();
            }

            $expectedByIdentity[$identity] = $index;
        }

        $finalLineItems = [];
        $ids = [];

        foreach ($stripeLineItems as $stripeLineItem) {
            $stripeLineItem = $this->map($stripeLineItem);
            $lineId = OrderData::nonEmptyString($stripeLineItem['id'] ?? null);
            $metadata = $this->map($stripeLineItem['metadata'] ?? null);
            $identity = OrderData::text($metadata[PluginMetadata::LINE_KEY] ?? null);
            $index = $expectedByIdentity[$identity] ?? null;

            if ($index === null || isset($finalLineItems[$index]) || isset($ids[$lineId]) || ($stripeLineItem['object'] ?? null) !== LineItem::OBJECT_NAME) {
                throw new OrderDataException();
            }

            $ids[$lineId] = true;
            $expected = $this->map($expectedLines[$index]);
            $this->metadata($metadata, $expected['metadata'] ?? null, $orderCreationContext->pageUuid());
            $price = $this->map($stripeLineItem['price'] ?? null);
            $priceId = OrderData::nonEmptyString($price['id'] ?? null);
            $productId = OrderData::nonEmptyString($price['product'] ?? null);
            $initiatingLineItemSnapshot = $initiatingLineItems[$index];

            $this->validateLinePrice($price);

            if (
                strtoupper(OrderData::text($stripeLineItem['currency'] ?? null)) !== $orderCreationContext->currency()
                || strtoupper(OrderData::text($price['currency'] ?? null)) !== $orderCreationContext->currency()
            ) {
                throw new OrderDataException();
            }

            if (($stripeLineItem['quantity'] ?? null) !== $expected['quantity']) {
                throw new OrderDataException();
            }

            // The initiating price and subtotal are fixed; discounts and taxes are retained from the returned allocations below.
            if (
                ($price['unit_amount'] ?? null) !== $initiatingLineItemSnapshot->providerPriceAmount()
                || ($stripeLineItem['amount_subtotal'] ?? null) !== $initiatingLineItemSnapshot->providerSubtotalAmount()
            ) {
                throw new OrderDataException();
            }

            // Inline-price purchases have no initiating Price/Product IDs; their correlation uses line metadata and the fixed amounts above.
            if (isset($expected['price']) && $priceId !== $expected['price']) {
                throw new OrderDataException();
            }

            if ($initiatingLineItemSnapshot->stripeProductId() !== null && $productId !== $initiatingLineItemSnapshot->stripeProductId()) {
                throw new OrderDataException();
            }

            $currency = $orderCreationContext->currency();
            $discount = $this->amount($stripeLineItem['amount_discount'] ?? null, $currency);
            $discounts = $this->checkoutSessionSnapshotNormalizer->normalizeDiscounts(
                OrderData::list($stripeLineItem['discounts'] ?? []),
                OrderData::integer($stripeLineItem['amount_discount'] ?? null),
                $currency,
            );
            $finalLineItems[$index] = new FinalLineItemSnapshot(
                stripeLineItemId: $lineId,
                initiatingIndex: $index,
                stripePriceId: $priceId,
                stripeProductId: $productId,
                quantity: OrderData::integer($stripeLineItem['quantity']),
                // Stripe descriptions are arbitrary display text, not identifiers;
                // preserve line breaks and whitespace while checking type/UTF-8.
                // https://docs.stripe.com/api/checkout/sessions/object#checkout_session_object-line_items-data-description
                description: OrderData::nullableString($stripeLineItem['description'] ?? null),
                price: $this->amount($price['unit_amount'], $currency),
                subtotal: $this->amount($stripeLineItem['amount_subtotal'], $currency),
                discount: $discount,
                tax: $this->amount($stripeLineItem['amount_tax'] ?? null, $currency),
                total: $this->amount($stripeLineItem['amount_total'] ?? null, $currency),
                checkoutDiscounts: $discounts,
            );
        }

        ksort($finalLineItems);

        return array_values($finalLineItems);
    }

    /** @param array<string, mixed> $price */
    private function validateLinePrice(array $price): void
    {
        // Price/Product active flags describe today's catalogue, not whether the fixed purchase was valid.
        // Never re-resolve or require active resources.
        if (($price['object'] ?? null) !== Price::OBJECT_NAME) {
            throw new OrderDataException();
        }

        if (
            ($price['type'] ?? null) !== Price::TYPE_ONE_TIME
            || ($price['billing_scheme'] ?? null) !== Price::BILLING_SCHEME_PER_UNIT
            || ($price['recurring'] ?? null) !== null
            || ($price['transform_quantity'] ?? null) !== null
        ) {
            throw new OrderDataException();
        }
    }

    /** @param array<string, mixed> $parameters */
    private function validateShipping(
        CheckoutSessionRecord $checkoutSessionRecord,
        CheckoutSessionSnapshot $checkoutSessionSnapshot,
        CheckoutSessionAssociation $checkoutSessionAssociation,
        array $parameters,
    ): void {
        $selectedId = $checkoutSessionSnapshot->stripeShippingRateId();

        if ($selectedId === null) {
            // Open/expired Sessions need not have a selected rate.
            // A completed shipping checkout must have its authoritative selection available.
            if ($checkoutSessionRecord->status === Session::STATUS_COMPLETE && $checkoutSessionAssociation->shippingRateIds() !== []) {
                throw new OrderDataException();
            }

            return;
        }

        $index = array_search($selectedId, $checkoutSessionAssociation->shippingRateIds(), true);

        if ($index === false) {
            throw new OrderDataException();
        }

        // Association preserves request option order, linking a generated Rate to the exact saved quote without consulting current shipping settings.
        $options = OrderData::list($parameters['shipping_options'] ?? null);
        $expectedRate = $this->map($this->map($options[$index])['shipping_rate_data'] ?? null);
        $returnedRate = $this->map($this->map($checkoutSessionRecord->orderSnapshotSource['shipping_cost'] ?? null)['shipping_rate'] ?? null);
        $this->metadata($returnedRate['metadata'] ?? null, $expectedRate['metadata'] ?? null, $checkoutSessionRecord->clientReferenceId ?? '');

        $returnedAmount = $this->map($returnedRate['fixed_amount'] ?? null);
        $expectedAmount = $this->map($expectedRate['fixed_amount'] ?? null);

        // Correlate the quoted facts, not Stripe's complete response shape:
        // the provider can add fields such as currency_options to fixed_amount.
        if (
            ($returnedAmount['amount'] ?? null) !== ($expectedAmount['amount'] ?? null)
            || ($returnedAmount['currency'] ?? null) !== ($expectedAmount['currency'] ?? null)
        ) {
            throw new OrderDataException();
        }

        $address = $checkoutSessionSnapshot->shippingAddress()?->toArray();
        $collection = $this->map($parameters['shipping_address_collection'] ?? null);

        if ($address !== null && in_array($address['country'], OrderData::list($collection['allowed_countries'] ?? null), true) === false) {
            throw new OrderDataException();
        }
    }

    /** @param array<string, mixed> $parameters */
    private function payment(
        CheckoutSessionReconciliationRecord $checkoutSessionReconciliationRecord,
        OrderCreationContext $orderCreationContext,
        array $parameters,
        Money $total,
    ): PaymentSnapshot {
        $source = $checkoutSessionReconciliationRecord->paymentSource;

        if ($source === null) {
            // A completed, non-zero payment-mode Session must have a payment observation even while an asynchronous payment remains unpaid.
            // https://docs.stripe.com/api/checkout/sessions/object#checkout_session_object-payment_intent
            if ($checkoutSessionReconciliationRecord->session->status === Session::STATUS_COMPLETE && $total->isZero() === false) {
                throw new OrderDataException();
            }

            // The Session total is known, but it is not evidence that a PaymentIntent exists or has an amount of its own.
            return new PaymentSnapshot();
        }

        $payment = $this->map($source);
        $paymentIntentId = OrderData::nonEmptyString($payment['id'] ?? null);
        $this->metadata($payment['metadata'] ?? null, $this->map($parameters['payment_intent_data'] ?? null)['metadata'] ?? null, $orderCreationContext->pageUuid());
        $currency = $orderCreationContext->currency();
        $amount = $this->amount($payment['amount'] ?? null, $currency);
        $received = $this->amount($payment['amount_received'] ?? null, $currency);
        $status = OrderData::string($payment['status'] ?? null);
        $statuses = [PaymentIntent::STATUS_CANCELED, PaymentIntent::STATUS_PROCESSING, PaymentIntent::STATUS_REQUIRES_ACTION, PaymentIntent::STATUS_REQUIRES_CONFIRMATION, PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD, PaymentIntent::STATUS_SUCCEEDED];

        if (($payment['object'] ?? null) !== PaymentIntent::OBJECT_NAME) {
            throw new OrderDataException();
        }

        if (($payment['livemode'] ?? null) !== $checkoutSessionReconciliationRecord->session->liveMode) {
            throw new OrderDataException();
        }

        if (strtoupper(OrderData::text($payment['currency'] ?? null)) !== $currency) {
            throw new OrderDataException();
        }

        if ($amount->isEqualTo($total) === false) {
            throw new OrderDataException();
        }

        if (in_array($status, $statuses, true) === false) {
            throw new OrderDataException();
        }

        if (in_array($payment['capture_method'] ?? null, [PaymentIntent::CAPTURE_METHOD_AUTOMATIC, PaymentIntent::CAPTURE_METHOD_AUTOMATIC_ASYNC], true) === false) {
            throw new OrderDataException();
        }

        $method = isset($payment['payment_method']) ? $this->map($payment['payment_method']) : null;
        $methodId = $method === null ? null : OrderData::nonEmptyString($method['id'] ?? null);
        $methodType = $method === null ? null : OrderData::nonEmptyString($method['type'] ?? null);

        if ($method !== null && ($method['object'] ?? null) !== PaymentMethod::OBJECT_NAME) {
            throw new OrderDataException();
        }

        // No Charge is not evidence of failure.
        // Leave charge-specific facts absent instead of inferring them from PaymentIntent status or amounts.
        $charge = isset($payment['latest_charge']) ? $this->map($payment['latest_charge']) : null;
        $chargeId = null;
        $chargeStatus = null;
        $chargeCreatedAt = null;
        $chargePaid = null;
        $chargeCaptured = null;
        $amountCaptured = null;
        $failureCode = OrderData::nullableString($payment['failure_code'] ?? null);
        $failureMessage = OrderData::nullableString($payment['failure_message'] ?? null);

        if ($charge !== null) {
            $chargeId = OrderData::nonEmptyString($charge['id'] ?? null);
            $chargeStatus = OrderData::string($charge['status'] ?? null);
            $chargeMethodType = OrderData::nullableString($charge['method_type'] ?? null);
            $chargeMethodId = ($charge['payment_method'] ?? null) === null
                ? null
                : OrderData::nonEmptyString($charge['payment_method']);

            if (
                ($charge['object'] ?? null) !== Charge::OBJECT_NAME
                || ($charge['payment_intent'] ?? null) !== $paymentIntentId
            ) {
                throw new OrderDataException();
            }

            if (($charge['livemode'] ?? null) !== $checkoutSessionReconciliationRecord->session->liveMode) {
                throw new OrderDataException();
            }

            if (strtoupper(OrderData::text($charge['currency'] ?? null)) !== $currency) {
                throw new OrderDataException();
            }

            if ($this->amount($charge['amount'] ?? null, $currency)->isEqualTo($amount) === false) {
                throw new OrderDataException();
            }

            if (in_array($chargeStatus, [Charge::STATUS_FAILED, Charge::STATUS_PENDING, Charge::STATUS_SUCCEEDED], true) === false) {
                throw new OrderDataException();
            }

            // The latest Charge can describe a previous failed attempt while the PaymentIntent already has a different method for its next try.
            // Prefer the current method; use Charge details only when it is absent.
            // https://docs.stripe.com/api/payment_intents/object#payment_intent_object-latest_charge
            if ($method === null) {
                $methodId = $chargeMethodId;
                $methodType = $chargeMethodType;
            }

            $chargeCreatedAt = $this->timestamp($charge['created'] ?? null);
            $chargePaid = OrderData::boolean($charge['paid'] ?? null);
            // Automatic asynchronous capture can leave capture facts incomplete after payment succeeds.
            // Preserve them; do not infer capture from paid.
            // https://docs.stripe.com/payments/payment-intents/asynchronous-capture
            $chargeCaptured = OrderData::boolean($charge['captured'] ?? null);
            $amountCaptured = $this->amount($charge['amount_captured'] ?? null, $currency);
        }

        return new PaymentSnapshot(
            amount: $amount,
            amountReceived: $received,
            stripePaymentIntentId: $paymentIntentId,
            stripeChargeId: $chargeId,
            stripePaymentMethodId: $methodId,
            paymentIntentStatus: $status,
            chargeStatus: $chargeStatus,
            methodType: $methodType,
            createdAt: $this->timestamp($payment['created'] ?? null),
            chargeCreatedAt: $chargeCreatedAt,
            chargePaid: $chargePaid,
            chargeCaptured: $chargeCaptured,
            amountCaptured: $amountCaptured,
            failureCode: $failureCode,
            failureMessage: $failureMessage,
            nextAction: $checkoutSessionReconciliationRecord->nextAction,
        );
    }

    private function timestamp(mixed $value): int
    {
        $timestamp = OrderData::integer($value);

        return $timestamp < 0 ? throw new OrderDataException() : $timestamp;
    }

    private function amount(mixed $value, string $currency): Money
    {
        $amount = OrderData::integer($value);

        if ($amount < 0) {
            throw new OrderDataException();
        }

        $registry = new StripeCurrencyRegistry();

        return $registry->toMoney($registry->fromProviderAmount($amount, $currency));
    }

    private function metadata(mixed $actual, mixed $expected, string $orderPageUuid): void
    {
        $actual = $this->map($actual);
        $expected = $this->map($expected);

        if (($actual[PluginMetadata::OWNER_KEY] ?? null) !== PluginMetadata::NAME || ($actual[PluginMetadata::ORDER_KEY] ?? null) !== $orderPageUuid) {
            throw new OrderDataException();
        }

        foreach ($expected as $key => $value) {
            if (str_starts_with($key, PluginMetadata::KEY_PREFIX) && ($actual[$key] ?? null) !== $value) {
                throw new OrderDataException();
            }
        }
    }

    /** @return array<string, mixed> */
    private function map(mixed $value): array
    {
        if (is_array($value) === false) {
            throw new OrderDataException();
        }

        foreach (array_keys($value) as $key) {
            if (is_string($key) === false) {
                throw new OrderDataException();
            }
        }

        /** @var array<string, mixed> $value */
        return $value;
    }
}
