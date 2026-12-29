<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptBinding;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class BrowserAttemptStoreTest extends KirbyTestCase
{
    public function testEarlierStartedIssuancePreservesTheActionCommittedByALaterRequest(): void
    {
        $session = $this->manualSessions()->create();
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $earlierIssuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $laterIssuedAt = $earlierIssuedAt->modify('+1 second');
        $laterAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/later', $laterIssuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $earlierRequestSession = $this->manualSessions()->find($nativeToken);
        $earlierRequestStore = new BrowserAttemptStore($earlierRequestSession);

        try {
            // The earlier request reaches the session lock after the later request has committed.
            $earlierAttempt = $earlierRequestStore->issue($browserAttemptContext, 'https://shop.test/earlier', $earlierIssuedAt);
            $checkedAt = $laterIssuedAt->modify('+1 second');
            $this->assertSame($laterAttempt->token()->value(), $browserAttemptStore->loadByToken($laterAttempt->token(), $browserAttemptContext, $checkedAt)->token()->value());
            $this->assertSame($earlierAttempt->token()->value(), $browserAttemptStore->loadByToken($earlierAttempt->token(), $browserAttemptContext, $checkedAt)->token()->value());
        } finally {
            $session->destroy();
            $earlierRequestSession->destroy();
        }
    }

    public function testEarlierStartedBindingPreservesTheFirstAcceptanceCommittedByALaterRequest(): void
    {
        $session = $this->manualSessions()->create();
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/product', $issuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $earlierRequestSession = $this->manualSessions()->find($nativeToken);
        $earlierRequestStore = new BrowserAttemptStore($earlierRequestSession);
        $earlierBoundAt = $issuedAt->modify('+1 second');
        $boundAt = $issuedAt->modify('+2 seconds');
        $attemptBinding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
        $acceptedInput = $this->acceptedInput($browserAttempt);

        try {
            $earlierRequestStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $earlierBoundAt);
            $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt, $attemptBinding);
            // Reload must retain the newer first binding even when this request captured an earlier time.
            $duplicate = $earlierRequestStore->bindAttempt($acceptedInput, $browserAttemptContext, $earlierBoundAt, $attemptBinding);
            $this->assertSame($boundAt->getTimestamp(), $duplicate->boundAt());
            $this->assertSame($boundAt->getTimestamp(), $browserAttemptStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $boundAt->modify('+1 second'))->boundAt());
        } finally {
            $session->destroy();
            $earlierRequestSession->destroy();
        }
    }

    public function testIndependentRequestsPreserveBothActionsAndBindOnlyTheFirstPurchase(): void
    {
        $session = $this->manualSessions()->create();
        $first = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $browserAttempt = $first->issue($browserAttemptContext, 'https://shop.test/product', $issuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $secondSession = $this->manualSessions()->find($nativeToken);
        $second = new BrowserAttemptStore($secondSession);
        $second->loadByToken($browserAttempt->token(), $browserAttemptContext, $issuedAt);
        $other = $first->issue($browserAttemptContext, 'https://shop.test/other', $issuedAt);
        $this->assertSame($other->token()->value(), $second->loadByToken($other->token(), $browserAttemptContext, $issuedAt)->token()->value());
        $attemptBinding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
        $acceptedInput = $this->acceptedInput($browserAttempt);
        $boundAt = $issuedAt->modify('+1 minute');
        $first->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt, $attemptBinding);
        $duplicate = $second->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt->modify('+1 hour'), $attemptBinding);
        $this->assertSame($boundAt->getTimestamp(), $duplicate->boundAt());
        $this->assertSame('https://shop.test/product', $duplicate->initiatingUrl());

        try {
            $changedBinding = AttemptBinding::direct([new ProductRequest('other')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
            $second->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt, $changedBinding);
            $this->fail('An action cannot be rebound to another purchase.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        $this->assertSame($boundAt->getTimestamp(), $first->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt, $attemptBinding)->boundAt());
        $this->assertSame($other->token()->value(), $first->loadByToken($other->token(), $browserAttemptContext, $boundAt)->token()->value());
        $session->destroy();
    }

    public function testTheSameTokenAndContextInAnotherBrowserGrantNoAccess(): void
    {
        $firstSession = $this->manualSessions()->create();
        $otherSession = $this->manualSessions()->create();
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable();
        $browserAttempt = (new BrowserAttemptStore($firstSession))->issue($browserAttemptContext, 'https://shop.test', $issuedAt);

        try {
            (new BrowserAttemptStore($otherSession))->loadByToken($browserAttempt->token(), $browserAttemptContext, $issuedAt);
            $this->fail('A token alone cannot authorize a different browser.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
            $this->assertNull($otherSession->data()->get(BrowserAttemptStore::KEY));
        } finally {
            $firstSession->destroy();
            $otherSession->destroy();
        }
    }

    public function testEmbeddedAcceptanceRetainsOnlyItsExactResumableInput(): void
    {
        $browserAttemptStore = new BrowserAttemptStore($this->kirby->session());
        $browserAttemptContext = $this->browserAttemptContext(uiMode: UiMode::Embedded);
        $acceptedAt = new DateTimeImmutable();
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/product', $acceptedAt);
        $attemptBinding = AttemptBinding::direct(
            [new ProductRequest('shirt')],
            str_repeat('a', 64),
            guestReference: $browserAttemptContext->guestReference(),
        );
        $acceptedInput = $this->acceptedInput($browserAttempt);
        $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $acceptedAt, $attemptBinding);
        $orderPageUuid = OrderData::pageUuid($browserAttempt->token()->orderUuid());

        $resumed = $browserAttemptStore->findAcceptedAttemptForOrder($orderPageUuid, $browserAttemptContext, $acceptedAt);
        $this->assertNotNull($resumed);
        $resumedInput = $resumed->acceptedInput();
        $this->assertNotNull($resumedInput);
        $this->assertSame($browserAttempt->token()->value(), $resumedInput->attemptToken()->value());
        $this->assertSame(['shirt'], array_map(
            static fn(ProductRequest $productRequest): string => $productRequest->reference(),
            $resumedInput->directSelection()->items,
        ));
    }

    public function testMatchingOrderUuidCannotAuthorizeADifferentAttemptToken(): void
    {
        $session = $this->kirby->session();
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext(uiMode: UiMode::Embedded);
        $now = new DateTimeImmutable();
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/product', $now);
        $acceptedInput = $this->acceptedInput($browserAttempt);
        $attemptBinding = AttemptBinding::direct(
            items: $acceptedInput->directSelection()->items,
            contextFingerprint: str_repeat('a', 64),
            guestReference: $browserAttemptContext->guestReference(),
        );
        $boundAttempt = $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $now, $attemptBinding);
        $orderPageUuid = OrderData::pageUuid($browserAttempt->token()->orderUuid());
        $otherToken = AttemptToken::forOrder($browserAttempt->token()->orderUuid());

        $this->assertNull($browserAttemptStore->findBoundContextForOrder(
            pageUuid: $orderPageUuid,
            tokenHash: $otherToken->hash(),
            bindingFingerprint: $attemptBinding->fingerprint(),
            userUuid: null,
            guestReference: $browserAttemptContext->guestReference(),
            checkedAt: $now,
        ));

        // An Embedded return must also reject an accepted input stored under the wrong token hash.
        $session->data()->set(BrowserAttemptStore::KEY, [
            'schema' => 1,
            'attempts' => [$otherToken->hash() => $boundAttempt->toArray()],
        ]);
        $this->assertNull($browserAttemptStore->findAcceptedAttemptForOrder($orderPageUuid, $browserAttemptContext, $now));

        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $browserAttemptStore->loadByToken($otherToken, $browserAttemptContext, $now);
    }

    #[DataProvider('changedContexts')]
    public function testChangedBrowserContextCannotReuseTheAction(string $change): void
    {
        $issuedAt = new DateTimeImmutable();
        $browserAttemptContext = $this->browserAttemptContext(cartSnapshot: new CartSnapshot('cart', 'revision', [], 1, 1));
        $browserAttemptStore = new BrowserAttemptStore($this->kirby->session());
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
        $cartSnapshot = match ($change) {
            'source' => null,
            'cart id' => new CartSnapshot('other-cart', 'revision', [], 1, 1),
            'cart revision' => new CartSnapshot('cart', 'new-revision', [], 1, 1),
            default => new CartSnapshot('cart', 'revision', [], 1, 1),
        };
        $changed = BrowserAttemptContext::capture(
            checkoutSource: $change === 'source' ? CheckoutSource::Direct : CheckoutSource::Cart,
            uiMode: $change === 'mode' ? UiMode::Embedded : UiMode::Hosted,
            languageCode: $change === 'language' ? 'pt' : null,
            userUuid: $change === 'actor' ? 'user://member' : null,
            csrf: $change === 'csrf' ? 'different-native-csrf' : 'native-csrf',
            cart: $cartSnapshot,
        );
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_CONFLICT);
        $browserAttemptStore->loadByToken($browserAttempt->token(), $changed, $issuedAt);
    }

    /** @return iterable<string, array{string}> */
    public static function changedContexts(): iterable
    {
        $changes = ['source', 'mode', 'language', 'actor', 'csrf', 'cart id', 'cart revision'];

        foreach ($changes as $change) {
            yield $change => [$change];
        }
    }

    public function testAFullCollectionOfAcceptedPurchasesRejectsIssuanceWithoutEviction(): void
    {
        $browserAttemptStore = new BrowserAttemptStore($this->kirby->session());
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable();
        $attemptBinding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
        $first = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
        $browserAttemptStore->bindAttempt($this->acceptedInput($first), $browserAttemptContext, $issuedAt, $attemptBinding);

        for ($index = 0; $index < 99; $index++) {
            $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
            $browserAttemptStore->bindAttempt($this->acceptedInput($browserAttempt), $browserAttemptContext, $issuedAt, $attemptBinding);
        }

        try {
            $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
            $this->fail('Accepted purchases must not be evicted.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, $error->errorCode());
        }

        $this->assertSame($first->token()->value(), $browserAttemptStore->loadByToken($first->token(), $browserAttemptContext, $issuedAt)->token()->value());
    }

    public function testRetentionNeverRenewsOnDuplicateBindingAndPreservesOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->data()->set('other', 'keep');
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
        $unused = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/unused', $issuedAt);
        $attemptBinding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
        $acceptedInput = $this->acceptedInput($browserAttempt);
        $boundAt = $issuedAt->modify('+1 hour');
        $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $boundAt, $attemptBinding);
        $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $issuedAt->modify('+23 hours'), $attemptBinding);
        $this->assertSame($boundAt->getTimestamp(), $browserAttemptStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $issuedAt->modify('+24 hours'))->boundAt());

        try {
            $browserAttemptStore->loadByToken($unused->token(), $browserAttemptContext, $issuedAt->modify('+24 hours'));
            $this->fail('Unused form must expire.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
        }

        try {
            $browserAttemptStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $boundAt->modify('+24 hours'));
            $this->fail('Duplicate binding must not renew browser retention.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
        }

        $this->assertSame('keep', $session->data()->get('other'));
    }

    public function testIssuingManyFormsRetiresUnusedActionsButPreservesAnAcceptedPurchase(): void
    {
        $browserAttemptStore = new BrowserAttemptStore($this->kirby->session());
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable();
        $accepted = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/accepted', $issuedAt);
        $attemptBinding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $browserAttemptContext->guestReference());
        $browserAttemptStore->bindAttempt($this->acceptedInput($accepted), $browserAttemptContext, $issuedAt, $attemptBinding);
        $oldestUnused = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/unused', $issuedAt);

        for ($index = 0; $index < 99; $index++) {
            $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/form', $issuedAt);
        }

        $this->assertSame($accepted->token()->value(), $browserAttemptStore->loadByToken($accepted->token(), $browserAttemptContext, $issuedAt)->token()->value());
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $browserAttemptStore->loadByToken($oldestUnused->token(), $browserAttemptContext, $issuedAt);
    }

    #[DataProvider('corruptedDirectAttempts')]
    public function testCorruptedDirectAttemptsCannotAuthorizeARetry(UiMode $uiMode): void
    {
        $session = $this->kirby->session();
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext(uiMode: $uiMode);
        $acceptedAt = new DateTimeImmutable();
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test/product', $acceptedAt);
        $acceptedInput = $this->acceptedInput($browserAttempt);
        $attemptBinding = AttemptBinding::direct(
            items: $acceptedInput->directSelection()->items,
            contextFingerprint: str_repeat('a', 64),
            guestReference: $browserAttemptContext->guestReference(),
        );
        $bound = $browserAttemptStore->bindAttempt($acceptedInput, $browserAttemptContext, $acceptedAt, $attemptBinding);
        $data = $bound->toArray();

        if ($uiMode === UiMode::Hosted) {
            unset($data['directFingerprint']);
        } else {
            $data['acceptedInput'] = [
                ...$acceptedInput->toSessionData(),
                'shippingCountry' => 'PT',
            ];
        }

        $session->data()->set(BrowserAttemptStore::KEY, [
            'schema' => 1,
            'attempts' => [$browserAttempt->token()->hash() => $data],
        ]);

        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $browserAttemptStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $acceptedAt);
    }

    /** @return iterable<string, array{UiMode}> */
    public static function corruptedDirectAttempts(): iterable
    {
        yield 'Hosted without a selection fingerprint' => [UiMode::Hosted];
        yield 'Embedded with a changed shipping country' => [UiMode::Embedded];
    }

    public function testCorruptedStorageCannotAuthorizeTheActionAndDoesNotEraseUnrelatedData(): void
    {
        $session = $this->kirby->session();
        $browserAttemptStore = new BrowserAttemptStore($session);
        $browserAttemptContext = $this->browserAttemptContext();
        $issuedAt = new DateTimeImmutable();
        $browserAttempt = $browserAttemptStore->issue($browserAttemptContext, 'https://shop.test', $issuedAt);
        $data = $browserAttempt->toArray();
        $data['context'] = [...$browserAttemptContext->toArray(), 'userUuid' => ['untrusted']];
        $session->data()->set(BrowserAttemptStore::KEY, [
            'schema' => 1,
            'attempts' => [$browserAttempt->token()->hash() => $data],
        ]);
        $session->data()->set('other', 'keep');

        try {
            $browserAttemptStore->loadByToken($browserAttempt->token(), $browserAttemptContext, $issuedAt);
            $this->fail('Corrupted actor state must be rejected.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
            $this->assertSame('keep', $session->data()->get('other'));
        }
    }

    private function browserAttemptContext(?CartSnapshot $cartSnapshot = null, UiMode $uiMode = UiMode::Hosted): BrowserAttemptContext
    {
        return BrowserAttemptContext::capture(
            checkoutSource: $cartSnapshot === null ? CheckoutSource::Direct : CheckoutSource::Cart,
            uiMode: $uiMode,
            languageCode: null,
            userUuid: null,
            csrf: 'native-csrf',
            cart: $cartSnapshot,
        );
    }

    private function acceptedInput(BrowserAttempt $browserAttempt): CheckoutSubmissionInput
    {
        return new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $browserAttempt->token(),
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('shirt')]),
        );
    }
}
