<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultStore;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class CheckoutResultStoreTest extends KirbyTestCase
{
    public function testResultRequiresItsActorAndDestinationAndIsConsumedOnce(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutResultStore = new CheckoutResultStore($this->kirby->session());
        $browserAttemptContext = $this->browserAttemptContext();
        $reference = $checkoutResultStore->save(
            reason: CheckoutResultReason::HostedCancel,
            browserAttemptContext: $browserAttemptContext,
            pageUuid: null,
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled?from=checkout',
            savedAt: $savedAt,
        );

        $this->assertNull($checkoutResultStore->consume(
            reference: $reference,
            userUuid: null,
            guestReference: 'another-browser',
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled?from=checkout',
            checkedAt: $savedAt,
        ));
        $this->assertNull($checkoutResultStore->consume(
            reference: $reference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/another-page',
            checkedAt: $savedAt,
        ));

        $result = $checkoutResultStore->consume(
            reference: $reference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled?from=checkout',
            checkedAt: $savedAt,
        );
        $this->assertNotNull($result);
        $this->assertSame(CheckoutResultReason::HostedCancel, $result->reason());
        $this->assertNull($checkoutResultStore->consume(
            reference: $reference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled?from=checkout',
            checkedAt: $savedAt,
        ));
    }

    public function testExpiredAndCapacityResultsArePrunedWithoutChangingOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->data()->set('other', 'keep');
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutResultStore = new CheckoutResultStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $firstReference = $checkoutResultStore->save(
            reason: CheckoutResultReason::HostedCancel,
            browserAttemptContext: $browserAttemptContext,
            pageUuid: null,
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
            savedAt: $savedAt,
        );

        for ($index = 1; $index <= 100; $index++) {
            $latestReference = $checkoutResultStore->save(
                reason: CheckoutResultReason::HostedCancel,
                browserAttemptContext: $browserAttemptContext,
                pageUuid: null,
                destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
                savedAt: $savedAt,
            );
        }

        $this->assertNull($checkoutResultStore->consume(
            reference: $firstReference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
            checkedAt: $savedAt,
        ));
        $this->assertNotNull($checkoutResultStore->consume(
            reference: $latestReference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
            checkedAt: $savedAt,
        ));

        $expiredReference = $checkoutResultStore->save(
            reason: CheckoutResultReason::HostedCancel,
            browserAttemptContext: $browserAttemptContext,
            pageUuid: null,
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
            savedAt: $savedAt,
        );
        $this->assertNull($checkoutResultStore->consume(
            reference: $expiredReference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/cancelled',
            checkedAt: $savedAt->modify('+15 minutes'),
        ));
        $this->assertSame('keep', $session->data()->get('other'));
    }

    public function testResultPreservesOnePaymentIntentBoundAction(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutResultStore = new CheckoutResultStore($this->kirby->session());
        $browserAttemptContext = $this->browserAttemptContext();
        $nextAction = PaymentAction::fromArray([
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => [
                'reference' => '123456789',
            ],
        ]);
        $this->assertNotNull($nextAction);
        $reference = $checkoutResultStore->save(
            reason: CheckoutResultReason::HostedSuccess,
            browserAttemptContext: $browserAttemptContext,
            pageUuid: 'page://Abc123def456GHI7',
            destinationUrl: 'https://kirby-stripe-checkout.test/completed',
            savedAt: $savedAt,
            paymentIntentId: 'pi_current',
            nextAction: $nextAction,
        );

        $result = $checkoutResultStore->consume(
            reference: $reference,
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            destinationUrl: 'https://kirby-stripe-checkout.test/completed',
            checkedAt: $savedAt,
        );
        $this->assertNotNull($result);
        $this->assertSame('pi_current', $result->paymentIntentId());
        $this->assertSame($nextAction->toArray(), $result->nextAction()?->toArray());
    }

    private function browserAttemptContext(): BrowserAttemptContext
    {
        return BrowserAttemptContext::capture(
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
            languageCode: null,
            userUuid: null,
            csrf: 'native-csrf',
            cart: null,
        );
    }
}
