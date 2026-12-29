<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Support;

use DateInterval;
use DateTimeImmutable;
use LogicException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptBinding;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/** Constructs complete deterministic attempts for order persistence tests. */
final class CheckoutAttemptFactory
{
    public static function create(
        OrderCreationContext $orderCreationContext,
        DateTimeImmutable $createdAt,
        ?string $guestReference = 'guest',
        ?AttemptToken $attemptToken = null,
        ?SessionRequest $sessionRequest = null,
        CredentialMode $credentialMode = CredentialMode::Test,
    ): CheckoutAttempt {
        $sessionRequestContext = new SessionRequestContext(
            order: $orderCreationContext,
            locale: 'auto',
            expiresAt: $createdAt->add(new DateInterval(CheckoutAttempt::SESSION_LIFETIME)),
            initiatingUrl: 'https://example.test/products',
            successDestination: 'https://example.test/success',
            cancelDestination: 'https://example.test/cancel',
            returnDestination: 'https://example.test/return',
        );
        $sessionRequest ??= new SessionRequest([
            'client_reference_id' => $orderCreationContext->pageUuid(),
            'currency' => strtolower($orderCreationContext->currency()),
            'expires_at' => $sessionRequestContext->expiresAt()->getTimestamp(),
            'mode' => 'payment',
        ]);
        $productRequest = new ProductRequest('product');
        // Keep the binding independently valid so malformed CheckoutAttempt actor combinations are rejected by the domain object under test.
        $bindingGuestReference = $orderCreationContext->userUuid() === null
            ? $guestReference ?? 'binding-guest'
            : null;
        $attemptBinding = $orderCreationContext->checkoutSource() === CheckoutSource::Cart
            ? AttemptBinding::cart(
                cart: new CartSnapshot(
                    id: 'cart',
                    revision: $orderCreationContext->cartRevision() ?? throw new LogicException('Cart attempts require a revision.'),
                    entries: [new CartEntry('item', $productRequest)],
                    createdAt: $createdAt->getTimestamp(),
                    updatedAt: $createdAt->getTimestamp(),
                ),
                contextFingerprint: hash('sha256', 'checkout-context'),
                userUuid: $orderCreationContext->userUuid(),
                guestReference: $bindingGuestReference,
            )
            : AttemptBinding::direct(
                items: [$productRequest],
                contextFingerprint: hash('sha256', 'checkout-context'),
                userUuid: $orderCreationContext->userUuid(),
                guestReference: $bindingGuestReference,
            );
        $attemptToken ??= AttemptToken::forOrder(
            $orderCreationContext->uuid(),
            static fn(int $length): string => str_repeat('a', $length),
        );

        return new CheckoutAttempt(
            orderCreationContext: $orderCreationContext,
            sessionRequestContext: $sessionRequestContext,
            sessionRequest: $sessionRequest,
            attemptBinding: $attemptBinding,
            attemptToken: $attemptToken,
            guestReference: $guestReference,
            stripeApiVersion: '2026-07-29.dahlia',
            credentialMode: $credentialMode,
            credentialFingerprint: hash('sha256', $credentialMode->value . '-credential'),
            createdAt: $createdAt,
        );
    }
}
