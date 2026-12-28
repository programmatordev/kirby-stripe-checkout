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
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutHtmlResponse;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutHttpFailure;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutRecovery;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutRecoveryDecision;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutUrlBuilder;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class CheckoutFormResultStoreTest extends KirbyTestCase
{
    public function testExpiredResultsArePrunedWithoutRemovingOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->data()->set('other', 'keep');
        $issuedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutRecovery = $this->recovery($issuedAt);
        $savedAt = $issuedAt->modify('+2 hours');
        $store = new CheckoutFormResultStore($session);
        $reference = $store->save($this->error(), $checkoutRecovery, $savedAt);
        $this->assertNotNull($store->find($reference, $issuedAt->modify('+23 hours 59 minutes 59 seconds')));
        $this->assertNull($store->find($reference, $issuedAt->modify('+24 hours')));
        $this->assertSame('keep', $session->data()->get('other'));
    }

    public function testCapacitySkipsAnExactRetryAndEvictsTheOldestOrdinaryResult(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $store = new CheckoutFormResultStore($this->kirby->session());
        $protectedReference = $store->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        $oldestOrdinaryReference = $store->save($this->error(), $this->recovery($savedAt), $savedAt);

        for ($index = 2; $index < 100; $index++) {
            $store->save($this->error(), $this->recovery($savedAt), $savedAt);
        }

        $latestReference = $store->save($this->error(), $this->recovery($savedAt), $savedAt);
        $this->assertNotNull($store->find($protectedReference, $savedAt));
        $this->assertNull($store->find($oldestOrdinaryReference, $savedAt));
        $this->assertNotNull($store->find($latestReference, $savedAt));
    }

    public function testRepeatedFailuresUpdateOneAttemptEvenAtCapacity(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $store = new CheckoutFormResultStore($this->kirby->session());
        $checkoutRecovery = $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse);
        $firstReference = $store->save($this->error(), $checkoutRecovery, $savedAt);

        for ($index = 1; $index < 100; $index++) {
            $store->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        }

        $stopped = new CheckoutRecovery($checkoutRecovery->browserAttempt, CheckoutRecoveryDecision::Stop, $checkoutRecovery->submittedInput);
        $updated = $store->save($this->error(), $stopped, $savedAt);
        $this->assertSame($firstReference, $updated);
        $this->assertSame(CheckoutRecoveryDecision::Stop, $store->find($firstReference, $savedAt)?->decision);

        try {
            $store->save($this->error(), $this->recovery($savedAt), $savedAt);
            $this->fail('An exact retry result must not be evicted.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, $error->errorCode());
        }

        $this->assertNotNull($store->find($firstReference, $savedAt));
    }

    public function testFullStorePreservesProtectedResultsAndShowsTheOriginalFormErrorWithoutRedirecting(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $session = $this->kirby->session();
        $store = new CheckoutFormResultStore($session);

        for ($index = 0; $index < 100; $index++) {
            $store->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        }

        $protectedResults = $session->data()->get(CheckoutFormResultStore::KEY);
        $checkoutHtmlResponse = new CheckoutHtmlResponse(
            kirby: $this->kirby,
            runtimeFactory: new RuntimeFactory($this->kirby),
            checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
            acceptedAt: $savedAt,
        );
        $error = $this->error();
        $response = $checkoutHtmlResponse->failure(
            new CheckoutHttpFailure(error: $error, httpStatus: 202, canSubmit: true),
            $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse),
        );

        $this->assertSame(202, $response->code());
        $this->assertArrayNotHasKey('Location', $response->headers());
        $this->assertStringContainsString($error->message(), $response->body());
        $this->assertSame($protectedResults, $session->data()->get(CheckoutFormResultStore::KEY));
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

    private function recovery(DateTimeImmutable $issuedAt, CheckoutRecoveryDecision $decision = CheckoutRecoveryDecision::Fresh): CheckoutRecovery
    {
        $attempt = $this->attempt($issuedAt);
        $submittedInput = new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $attempt->token(),
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('shirt')]),
        );

        return new CheckoutRecovery($attempt, $decision, $submittedInput);
    }
}
