<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutFormResultStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class CheckoutFormResultStoreTest extends KirbyTestCase
{
    public function testExpiredResultsArePrunedWithoutRemovingOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->data()->set('other', 'keep');
        $issuedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $attempt = $this->attempt($issuedAt);
        $savedAt = $issuedAt->modify('+2 hours');
        $store = new CheckoutFormResultStore($session);
        $reference = $store->save($this->error(), $attempt, null, $savedAt);
        $this->assertNotNull($store->find($reference, $issuedAt->modify('+23 hours 59 minutes 59 seconds')));
        $this->assertNull($store->find($reference, $issuedAt->modify('+24 hours')));
        $this->assertSame('keep', $session->data()->get('other'));
    }

    public function testCapacitySkipsAnExactRetryAndEvictsTheOldestOrdinaryResult(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $attempt = $this->attempt($savedAt);
        $store = new CheckoutFormResultStore($this->kirby->session());
        $protectedReference = $store->save($this->error(), $attempt, $this->retryInput($attempt), $savedAt);
        $oldestOrdinaryReference = $store->save($this->error(), $attempt, null, $savedAt);

        for ($index = 2; $index < 100; $index++) {
            $store->save($this->error(), $attempt, null, $savedAt);
        }

        $latestReference = $store->save($this->error(), $attempt, null, $savedAt);
        $this->assertNotNull($store->find($protectedReference, $savedAt));
        $this->assertNull($store->find($oldestOrdinaryReference, $savedAt));
        $this->assertNotNull($store->find($latestReference, $savedAt));
    }

    public function testCapacityNeverEvictsAnExactRetryResult(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $attempt = $this->attempt($savedAt);
        $store = new CheckoutFormResultStore($this->kirby->session());
        $retryInput = $this->retryInput($attempt);
        $firstReference = $store->save($this->error(), $attempt, $retryInput, $savedAt);

        for ($index = 1; $index < 100; $index++) {
            $store->save($this->error(), $attempt, $retryInput, $savedAt);
        }

        try {
            $store->save($this->error(), $attempt, null, $savedAt);
            $this->fail('An exact retry result must not be evicted.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, $error->errorCode());
        }

        $this->assertNotNull($store->find($firstReference, $savedAt));
    }

    private function attempt(DateTimeImmutable $issuedAt): BrowserAttempt
    {
        $context = BrowserAttemptContext::capture(
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
            languageCode: null,
            userUuid: null,
            csrf: 'native-csrf',
            cart: null,
        );

        return (new BrowserAttemptStore($this->kirby->session()))->issue(
            context: $context,
            initiatingUrl: 'https://kirby-stripe-checkout.test/product',
            issuedAt: $issuedAt,
        );
    }

    private function error(): CheckoutError
    {
        return new CheckoutError(
            code: CheckoutErrorCode::SESSION_UNCERTAIN,
            message: 'Checkout could not be confirmed.',
            retryable: true,
        );
    }

    private function retryInput(BrowserAttempt $attempt): CheckoutSubmissionInput
    {
        return new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $attempt->token(),
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('shirt')]),
        );
    }
}
