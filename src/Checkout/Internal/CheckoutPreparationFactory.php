<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;

/** @internal Freezes one resolved purchase into matching order, shipping and request evidence. */
final readonly class CheckoutPreparationFactory
{
    public function __construct(
        private CheckoutResolver $resolver,
        private OrderNumberFormatter $orderNumbers,
        private SessionRequestBuilder $requestBuilder,
        private SessionRequestCustomizer $requestCustomizer,
    ) {}

    public function initiatingShippingSnapshot(
        CheckoutContext $checkoutContext,
        ShippingContext $shippingContext,
    ): ?InitiatingShippingSnapshot {
        $shippingQuote = $this->resolver->resolveShippingQuote($checkoutContext, $shippingContext);

        if ($shippingQuote === null) {
            return null;
        }

        if ($shippingQuote->status() !== ShippingQuoteStatus::Available) {
            throw new CheckoutInputException($shippingQuote->reasonCode() ?? ShippingErrorCode::UNAVAILABLE);
        }

        return InitiatingShippingSnapshot::fromQuote($checkoutContext, $shippingContext, $shippingQuote);
    }

    public function orderCreationContext(
        string $uuid,
        CheckoutContext $checkoutContext,
        ?string $cartRevision = null,
    ): OrderCreationContext {
        return new OrderCreationContext(
            uuid: $uuid,
            orderNumber: $this->orderNumbers->format($uuid),
            checkoutSource: $checkoutContext->checkoutSource(),
            cartRevision: $cartRevision,
            userUuid: $checkoutContext->userUuid(),
            languageCode: $checkoutContext->languageCode(),
            uiMode: $checkoutContext->uiMode(),
            currency: $checkoutContext->currency()->getCurrencyCode(),
            lineItems: array_map(OrderLineItemSnapshot::fromCheckoutLineItem(...), $checkoutContext->items()),
        );
    }

    public function sessionRequest(
        SessionRequestContext $context,
        ?InitiatingShippingSnapshot $initiatingShipping,
    ): SessionRequest {
        foreach ($context->order()->lineItems() as $lineItem) {
            $taxCode = $lineItem->taxCode();

            if ($taxCode !== null) {
                // Frozen local classifications are checked before a new attempt is persisted.
                // Exact saved retries bypass request preparation entirely.
                $this->resolver->validateTaxCode($taxCode);
            }
        }

        $request = $this->requestBuilder->build($context, $initiatingShipping);

        return $this->requestCustomizer->customize($context, $request);
    }
}
