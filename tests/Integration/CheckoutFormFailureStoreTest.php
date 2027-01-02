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
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutFormFailureStore;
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

final class CheckoutFormFailureStoreTest extends KirbyTestCase
{
    public function testExpiredFailuresArePrunedWithoutRemovingOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->set('other', 'keep');
        $issuedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutRecovery = $this->recovery($issuedAt);
        $savedAt = $issuedAt->modify('+2 hours');
        $checkoutFormFailureStore = new CheckoutFormFailureStore($session);
        $reference = $checkoutFormFailureStore->save($this->error(), $checkoutRecovery, $savedAt);
        $laterReference = $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt), $savedAt);
        $expiresAt = $issuedAt->modify('+24 hours');

        $this->assertNotNull($checkoutFormFailureStore->find($reference, $issuedAt->modify('+23 hours 59 minutes 59 seconds')));
        $this->assertNotNull($checkoutFormFailureStore->find($laterReference, $expiresAt));

        $payload = $session->get(CheckoutFormFailureStore::KEY);
        $this->assertIsArray($payload);
        $this->assertIsArray($payload['results']);
        $this->assertArrayNotHasKey($reference, $payload['results']);
        $this->assertNull($checkoutFormFailureStore->find($reference, $expiresAt));
        $this->assertSame('keep', $session->get('other'));
    }

    public function testLookupDefersValidationOfUnrelatedFailuresUntilSave(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $session = $this->kirby->session();
        $checkoutFormFailureStore = new CheckoutFormFailureStore($session);
        $checkoutRecovery = $this->recovery($savedAt);
        $reference = $checkoutFormFailureStore->save($this->error(), $checkoutRecovery, $savedAt);
        $original = $session->get(CheckoutFormFailureStore::KEY);

        $this->assertIsArray($original);
        $this->assertIsArray($original['results']);

        // The extra entry survives expiry pruning but cannot be restored as a failure.
        $payload = $original;
        $payload['results'][str_repeat('a', 64)] = ['expiresAt' => $savedAt->modify('+1 hour')->getTimestamp()];
        $session->set(CheckoutFormFailureStore::KEY, $payload);

        $this->assertNotNull($checkoutFormFailureStore->find($reference, $savedAt));
        $this->assertSame($payload, $session->get(CheckoutFormFailureStore::KEY));

        $checkoutFormFailureStore->save($this->error(), $checkoutRecovery, $savedAt);
        $this->assertSame($original, $session->get(CheckoutFormFailureStore::KEY));
    }

    public function testCapacitySkipsAnExactRetryAndEvictsTheOldestOrdinaryFailure(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutFormFailureStore = new CheckoutFormFailureStore($this->kirby->session());
        $protectedReference = $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        $oldestOrdinaryReference = $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt), $savedAt);

        for ($index = 2; $index < 100; $index++) {
            $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt), $savedAt);
        }

        $latestReference = $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt), $savedAt);
        $this->assertNotNull($checkoutFormFailureStore->find($protectedReference, $savedAt));
        $this->assertNull($checkoutFormFailureStore->find($oldestOrdinaryReference, $savedAt));
        $this->assertNotNull($checkoutFormFailureStore->find($latestReference, $savedAt));
    }

    public function testRepeatedFailuresUpdateOneAttemptEvenAtCapacity(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $checkoutFormFailureStore = new CheckoutFormFailureStore($this->kirby->session());
        $checkoutRecovery = $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse);
        $firstReference = $checkoutFormFailureStore->save($this->error(), $checkoutRecovery, $savedAt);

        for ($index = 1; $index < 100; $index++) {
            $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        }

        $stopped = new CheckoutRecovery($checkoutRecovery->browserAttempt, CheckoutRecoveryDecision::Stop, $checkoutRecovery->submittedInput);
        $updated = $checkoutFormFailureStore->save($this->error(), $stopped, $savedAt);
        $this->assertSame($firstReference, $updated);
        $this->assertSame(CheckoutRecoveryDecision::Stop, $checkoutFormFailureStore->find($firstReference, $savedAt)?->decision);

        try {
            $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt), $savedAt);
            $this->fail('A failure requiring an exact retry must not be evicted.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, $error->errorCode());
        }

        $this->assertNotNull($checkoutFormFailureStore->find($firstReference, $savedAt));
    }

    public function testFullStorePreservesProtectedFailuresAndShowsTheOriginalFormErrorWithoutRedirecting(): void
    {
        $savedAt = new DateTimeImmutable('2026-10-16T10:00:00Z');
        $session = $this->kirby->session();
        $checkoutFormFailureStore = new CheckoutFormFailureStore($session);

        for ($index = 0; $index < 100; $index++) {
            $checkoutFormFailureStore->save($this->error(), $this->recovery($savedAt, CheckoutRecoveryDecision::Reuse), $savedAt);
        }

        $protectedFailures = $session->data()->get(CheckoutFormFailureStore::KEY);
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
        $this->assertSame($protectedFailures, $session->data()->get(CheckoutFormFailureStore::KEY));
    }

    private function browserAttempt(DateTimeImmutable $issuedAt): BrowserAttempt
    {
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
            languageCode: null,
            userUuid: null,
            csrf: 'native-csrf',
            cart: null,
        );

        return (new BrowserAttemptStore($this->kirby->session()))->issue(
            browserAttemptContext: $browserAttemptContext,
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
        $browserAttempt = $this->browserAttempt($issuedAt);
        $submittedInput = new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $browserAttempt->token(),
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('shirt')]),
        );

        return new CheckoutRecovery($browserAttempt, $decision, $submittedInput);
    }
}
