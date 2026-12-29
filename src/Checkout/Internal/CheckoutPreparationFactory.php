<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;

/** @internal Freezes one resolved purchase into matching order, shipping and request evidence. */
final readonly class CheckoutPreparationFactory
{
    public function __construct(
        private CheckoutResolver $checkoutResolver,
        private OrderNumberFormatter $orderNumberFormatter,
        private SessionRequestBuilder $sessionRequestBuilder,
        private SessionRequestCustomizer $sessionRequestCustomizer,
    ) {}

    public function newPurchase(
        CartSnapshot|DirectSelection $selection,
        BrowserAttemptContext $browserAttemptContext,
        CheckoutDestinations $destinations,
    ): NewPurchase {
        // Validate the country before resolving products or running purchase hooks.
        if ($selection instanceof CartSnapshot) {
            $shippingContext = $this->checkoutResolver->shippingContext($selection->shippingCountry());
            $checkoutContext = $this->checkoutResolver->resolveCheckoutContext(
                array_map(static fn(CartEntry $cartEntry): ProductRequest => $cartEntry->request(), $selection->entries()),
                CheckoutSource::Cart,
            );
        } else {
            $shippingContext = $this->checkoutResolver->directShippingContext($selection->shippingCountry);
            $checkoutContext = $this->checkoutResolver->resolveDirectCheckoutContext($selection);
        }

        // Check shipping before binding so the customer can correct the country on the same form.
        $initiatingShippingSnapshot = $this->initiatingShippingSnapshot($checkoutContext, $shippingContext);

        // Use the checkout fingerprint here. Different item prices can produce the same shipping quote.
        $checkoutFingerprint = $initiatingShippingSnapshot?->checkoutFingerprint()
            ?? CheckoutContextFingerprint::fromCheckout($checkoutContext);

        // Country and shipping tax inputs can change the request even when the items stay the same.
        $contextFingerprint = hash('sha256', json_encode([
            'checkout' => $checkoutFingerprint,
            'shippingCountry' => $shippingContext->shippingCountry(),
            'shippingTaxBehavior' => $shippingContext->taxBehavior()->value,
            'shippingTaxCode' => $shippingContext->taxCode(),
        ], JSON_THROW_ON_ERROR));
        $attemptBinding = $selection instanceof CartSnapshot
            ? AttemptBinding::cart(
                cart: $selection,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            )
            : AttemptBinding::direct(
                items: $selection->items,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            );

        return new NewPurchase(
            checkoutContext: $checkoutContext,
            destinations: $destinations,
            initiatingShippingSnapshot: $initiatingShippingSnapshot,
            attemptBinding: $attemptBinding,
        );
    }

    public function initiatingShippingSnapshot(
        CheckoutContext $checkoutContext,
        ShippingContext $shippingContext,
    ): ?InitiatingShippingSnapshot {
        $shippingQuote = $this->checkoutResolver->resolveShippingQuote($checkoutContext, $shippingContext);

        if ($shippingQuote === null) {
            return null;
        }

        if ($shippingQuote->status() !== ShippingQuoteStatus::Available) {
            throw new CheckoutInputException($shippingQuote->reasonCode() ?? ShippingErrorCode::UNAVAILABLE);
        }

        return InitiatingShippingSnapshot::fromQuote($checkoutContext, $shippingContext, $shippingQuote);
    }

    public function orderCreationContext(
        string $orderUuid,
        CheckoutContext $checkoutContext,
        ?string $cartRevision = null,
    ): OrderCreationContext {
        return new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: $this->orderNumberFormatter->format($orderUuid),
            checkoutSource: $checkoutContext->checkoutSource(),
            cartRevision: $cartRevision,
            userUuid: $checkoutContext->userUuid(),
            languageCode: $checkoutContext->languageCode(),
            uiMode: $checkoutContext->uiMode(),
            currency: $checkoutContext->currency()->getCurrencyCode(),
            lineItems: array_map(InitiatingLineItemSnapshot::fromCheckoutLineItem(...), $checkoutContext->items()),
        );
    }

    public function sessionRequest(
        SessionRequestContext $sessionRequestContext,
        ?InitiatingShippingSnapshot $initiatingShippingSnapshot,
    ): SessionRequest {
        $sessionRequest = $this->sessionRequestBuilder->build($sessionRequestContext, $initiatingShippingSnapshot);

        return $this->sessionRequestCustomizer->customize($sessionRequestContext, $sessionRequest);
    }
}
