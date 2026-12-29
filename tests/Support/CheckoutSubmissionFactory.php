<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Support;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Uuid\Uuid;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptBinding;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutContextFingerprint;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutDestinations;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmission;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\InitiatingShippingSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\NewPurchase;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/** Binds an already resolved purchase to a real Kirby session without running storefront product resolution. */
final class CheckoutSubmissionFactory
{
    public const ORDER_UUID = 'checkoutorder001';

    public static function fromCheckout(
        App $kirby,
        CheckoutContext $checkoutContext,
        DateTimeImmutable $now,
        string $orderUuid = self::ORDER_UUID,
        ?InitiatingShippingSnapshot $initiatingShippingSnapshot = null,
    ): CheckoutSubmission {
        /** @var non-empty-list<ProductRequest> $items */
        $items = array_map(static fn(CheckoutLineItem $item): ProductRequest => $item->productRequest(), $checkoutContext->items());
        $cart = null;

        if ($checkoutContext->checkoutSource() === CheckoutSource::Cart) {
            $entries = [];

            foreach ($items as $index => $item) {
                $entries[] = new CartEntry('item-' . $index, $item);
            }

            $cart = new CartSnapshot('cart', 'revision', $entries, 1, 1);
        }

        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: $checkoutContext->checkoutSource(),
            uiMode: $checkoutContext->uiMode(),
            languageCode: $checkoutContext->languageCode(),
            userUuid: $checkoutContext->userUuid(),
            csrf: 'test-csrf',
            cart: $cart,
        );
        $browserAttemptStore = new BrowserAttemptStore($kirby->session());
        // Fake provider records reference a known Order UUID. Each issued token still has its own nonce.
        $previousGenerator = Uuid::$generator;

        try {
            Uuid::$generator = static fn(): string => $orderUuid;
            $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://kirby-stripe-checkout.test/product', $now);
        } finally {
            Uuid::$generator = $previousGenerator;
        }

        $checkoutSubmissionInput = new CheckoutSubmissionInput(
            checkoutSource: $checkoutContext->checkoutSource(),
            attemptToken: $browserAttempt->token(),
            cartRevision: $cart?->revision(),
            directSelection: $cart === null ? new DirectSelection($items) : null,
        );
        $contextFingerprint = CheckoutContextFingerprint::fromCheckout($checkoutContext);
        $attemptBinding = $cart === null
            ? AttemptBinding::direct(
                items: $items,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            )
            : AttemptBinding::cart(
                cart: $cart,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            );
        $boundAttempt = $browserAttemptStore->bindAttempt($checkoutSubmissionInput, $browserAttemptContext, $now, $attemptBinding);

        if ($checkoutContext->shippableItems() !== []) {
            $initiatingShippingSnapshot ??= InitiatingShippingSnapshotFactory::fromCheckout($checkoutContext);
        }

        return new CheckoutSubmission($boundAttempt, new NewPurchase(
            checkoutContext: $checkoutContext,
            destinations: self::destinations($checkoutContext->uiMode()),
            initiatingShippingSnapshot: $initiatingShippingSnapshot,
            attemptBinding: $attemptBinding,
        ));
    }

    public static function destinations(UiMode $uiMode = UiMode::Hosted): CheckoutDestinations
    {
        return new CheckoutDestinations(
            successDestination: 'https://kirby-stripe-checkout.test/complete',
            cancelDestination: $uiMode === UiMode::Hosted ? 'https://kirby-stripe-checkout.test/cart' : null,
            returnDestination: $uiMode === UiMode::Embedded ? 'https://kirby-stripe-checkout.test/continue' : null,
        );
    }
}
