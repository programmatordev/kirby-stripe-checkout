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
        $store = new BrowserAttemptStore($session);
        $context = $this->context();
        $earlierIssuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $laterIssuedAt = $earlierIssuedAt->modify('+1 second');
        $laterAttempt = $store->issue($context, 'https://shop.test/later', $laterIssuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $earlierRequestSession = $this->manualSessions()->find($nativeToken);
        $earlierRequestStore = new BrowserAttemptStore($earlierRequestSession);

        try {
            // The earlier request reaches the session lock after the later request has committed.
            $earlierAttempt = $earlierRequestStore->issue($context, 'https://shop.test/earlier', $earlierIssuedAt);
            $checkedAt = $laterIssuedAt->modify('+1 second');
            $this->assertSame($laterAttempt->token()->value(), $store->loadByToken($laterAttempt->token(), $context, $checkedAt)->token()->value());
            $this->assertSame($earlierAttempt->token()->value(), $store->loadByToken($earlierAttempt->token(), $context, $checkedAt)->token()->value());
        } finally {
            $session->destroy();
            $earlierRequestSession->destroy();
        }
    }

    public function testEarlierStartedBindingPreservesTheFirstAcceptanceCommittedByALaterRequest(): void
    {
        $session = $this->manualSessions()->create();
        $store = new BrowserAttemptStore($session);
        $context = $this->context();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $attempt = $store->issue($context, 'https://shop.test/product', $issuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $earlierRequestSession = $this->manualSessions()->find($nativeToken);
        $earlierRequestStore = new BrowserAttemptStore($earlierRequestSession);
        $earlierBoundAt = $issuedAt->modify('+1 second');
        $boundAt = $issuedAt->modify('+2 seconds');
        $binding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $context->guestReference());
        $acceptedInput = $this->acceptedInput($attempt);

        try {
            $earlierRequestStore->loadByToken($attempt->token(), $context, $earlierBoundAt);
            $store->bindAttempt($acceptedInput, $context, $boundAt, $binding);
            // Reload must retain the newer first binding even when this request captured an earlier time.
            $duplicate = $earlierRequestStore->bindAttempt($acceptedInput, $context, $earlierBoundAt, $binding);
            $this->assertSame($boundAt->getTimestamp(), $duplicate->boundAt());
            $this->assertSame($boundAt->getTimestamp(), $store->loadByToken($attempt->token(), $context, $boundAt->modify('+1 second'))->boundAt());
        } finally {
            $session->destroy();
            $earlierRequestSession->destroy();
        }
    }

    public function testIndependentRequestsPreserveBothActionsAndBindOnlyTheFirstPurchase(): void
    {
        $session = $this->manualSessions()->create();
        $first = new BrowserAttemptStore($session);
        $context = $this->context();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $attempt = $first->issue($context, 'https://shop.test/product', $issuedAt);
        $nativeToken = $session->token();
        $this->assertNotNull($nativeToken);
        $secondSession = $this->manualSessions()->find($nativeToken);
        $second = new BrowserAttemptStore($secondSession);
        $second->loadByToken($attempt->token(), $context, $issuedAt);
        $other = $first->issue($context, 'https://shop.test/other', $issuedAt);
        $this->assertSame($other->token()->value(), $second->loadByToken($other->token(), $context, $issuedAt)->token()->value());
        $binding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $context->guestReference());
        $acceptedInput = $this->acceptedInput($attempt);
        $boundAt = $issuedAt->modify('+1 minute');
        $first->bindAttempt($acceptedInput, $context, $boundAt, $binding);
        $duplicate = $second->bindAttempt($acceptedInput, $context, $boundAt->modify('+1 hour'), $binding);
        $this->assertSame($boundAt->getTimestamp(), $duplicate->boundAt());
        $this->assertSame('https://shop.test/product', $duplicate->initiatingUrl());

        try {
            $changedBinding = AttemptBinding::direct([new ProductRequest('other')], str_repeat('a', 64), guestReference: $context->guestReference());
            $second->bindAttempt($acceptedInput, $context, $boundAt, $changedBinding);
            $this->fail('An action cannot be rebound to another purchase.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        $this->assertSame($boundAt->getTimestamp(), $first->bindAttempt($acceptedInput, $context, $boundAt, $binding)->boundAt());
        $this->assertSame($other->token()->value(), $first->loadByToken($other->token(), $context, $boundAt)->token()->value());
        $session->destroy();
    }

    public function testTheSameTokenAndContextInAnotherBrowserGrantNoAccess(): void
    {
        $firstSession = $this->manualSessions()->create();
        $otherSession = $this->manualSessions()->create();
        $context = $this->context();
        $issuedAt = new DateTimeImmutable();
        $attempt = (new BrowserAttemptStore($firstSession))->issue($context, 'https://shop.test', $issuedAt);

        try {
            (new BrowserAttemptStore($otherSession))->loadByToken($attempt->token(), $context, $issuedAt);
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
        $store = new BrowserAttemptStore($this->kirby->session());
        $context = $this->context(uiMode: UiMode::Embedded);
        $acceptedAt = new DateTimeImmutable();
        $attempt = $store->issue($context, 'https://shop.test/product', $acceptedAt);
        $binding = AttemptBinding::direct(
            [new ProductRequest('shirt')],
            str_repeat('a', 64),
            guestReference: $context->guestReference(),
        );
        $acceptedInput = $this->acceptedInput($attempt);
        $store->bindAttempt($acceptedInput, $context, $acceptedAt, $binding);
        $pageUuid = OrderData::pageUuid($attempt->token()->orderUuid());

        $resumed = $store->findAcceptedAttemptForOrder($pageUuid, $context, $acceptedAt);
        $this->assertNotNull($resumed);
        $resumedInput = $resumed->acceptedInput();
        $this->assertNotNull($resumedInput);
        $this->assertSame($attempt->token()->value(), $resumedInput->attemptToken()->value());
        $this->assertSame(['shirt'], array_map(
            static fn(ProductRequest $item): string => $item->reference(),
            $resumedInput->directSelection()->items,
        ));
    }

    public function testMatchingOrderUuidCannotAuthorizeADifferentAttemptToken(): void
    {
        $session = $this->kirby->session();
        $store = new BrowserAttemptStore($session);
        $context = $this->context(uiMode: UiMode::Embedded);
        $now = new DateTimeImmutable();
        $attempt = $store->issue($context, 'https://shop.test/product', $now);
        $acceptedInput = $this->acceptedInput($attempt);
        $binding = AttemptBinding::direct(
            items: $acceptedInput->directSelection()->items,
            contextFingerprint: str_repeat('a', 64),
            guestReference: $context->guestReference(),
        );
        $boundAttempt = $store->bindAttempt($acceptedInput, $context, $now, $binding);
        $pageUuid = OrderData::pageUuid($attempt->token()->orderUuid());
        $otherToken = AttemptToken::forOrder($attempt->token()->orderUuid());

        $this->assertNull($store->findBoundContextForOrder(
            pageUuid: $pageUuid,
            tokenHash: $otherToken->hash(),
            bindingFingerprint: $binding->fingerprint(),
            userUuid: null,
            guestReference: $context->guestReference(),
            checkedAt: $now,
        ));

        // An Embedded return must also reject an accepted input stored under the wrong token hash.
        $session->data()->set(BrowserAttemptStore::KEY, [
            'schema' => 1,
            'attempts' => [$otherToken->hash() => $boundAttempt->toArray()],
        ]);
        $this->assertNull($store->findAcceptedAttemptForOrder($pageUuid, $context, $now));

        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $store->loadByToken($otherToken, $context, $now);
    }

    #[DataProvider('changedContexts')]
    public function testChangedBrowserContextCannotReuseTheAction(string $change): void
    {
        $issuedAt = new DateTimeImmutable();
        $context = $this->context(cart: new CartSnapshot('cart', 'revision', [], 1, 1));
        $store = new BrowserAttemptStore($this->kirby->session());
        $attempt = $store->issue($context, 'https://shop.test', $issuedAt);
        $cart = match ($change) {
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
            cart: $cart,
        );
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_CONFLICT);
        $store->loadByToken($attempt->token(), $changed, $issuedAt);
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
        $store = new BrowserAttemptStore($this->kirby->session());
        $context = $this->context();
        $issuedAt = new DateTimeImmutable();
        $binding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $context->guestReference());
        $first = $store->issue($context, 'https://shop.test', $issuedAt);
        $store->bindAttempt($this->acceptedInput($first), $context, $issuedAt, $binding);

        for ($index = 0; $index < 99; $index++) {
            $attempt = $store->issue($context, 'https://shop.test', $issuedAt);
            $store->bindAttempt($this->acceptedInput($attempt), $context, $issuedAt, $binding);
        }

        try {
            $store->issue($context, 'https://shop.test', $issuedAt);
            $this->fail('Accepted purchases must not be evicted.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_LIMIT_REACHED, $error->errorCode());
        }

        $this->assertSame($first->token()->value(), $store->loadByToken($first->token(), $context, $issuedAt)->token()->value());
    }

    public function testRetentionNeverRenewsOnDuplicateBindingAndPreservesOtherSessionData(): void
    {
        $session = $this->kirby->session();
        $session->data()->set('other', 'keep');
        $store = new BrowserAttemptStore($session);
        $context = $this->context();
        $issuedAt = new DateTimeImmutable('2026-10-09T10:00:00Z');
        $attempt = $store->issue($context, 'https://shop.test', $issuedAt);
        $unused = $store->issue($context, 'https://shop.test/unused', $issuedAt);
        $binding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $context->guestReference());
        $acceptedInput = $this->acceptedInput($attempt);
        $boundAt = $issuedAt->modify('+1 hour');
        $store->bindAttempt($acceptedInput, $context, $boundAt, $binding);
        $store->bindAttempt($acceptedInput, $context, $issuedAt->modify('+23 hours'), $binding);
        $this->assertSame($boundAt->getTimestamp(), $store->loadByToken($attempt->token(), $context, $issuedAt->modify('+24 hours'))->boundAt());

        try {
            $store->loadByToken($unused->token(), $context, $issuedAt->modify('+24 hours'));
            $this->fail('Unused form must expire.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
        }

        try {
            $store->loadByToken($attempt->token(), $context, $boundAt->modify('+24 hours'));
            $this->fail('Duplicate binding must not renew browser retention.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
        }

        $this->assertSame('keep', $session->data()->get('other'));
    }

    public function testIssuingManyFormsRetiresUnusedActionsButPreservesAnAcceptedPurchase(): void
    {
        $store = new BrowserAttemptStore($this->kirby->session());
        $context = $this->context();
        $issuedAt = new DateTimeImmutable();
        $accepted = $store->issue($context, 'https://shop.test/accepted', $issuedAt);
        $binding = AttemptBinding::direct([new ProductRequest('shirt')], str_repeat('a', 64), guestReference: $context->guestReference());
        $store->bindAttempt($this->acceptedInput($accepted), $context, $issuedAt, $binding);
        $oldestUnused = $store->issue($context, 'https://shop.test/unused', $issuedAt);

        for ($index = 0; $index < 99; $index++) {
            $store->issue($context, 'https://shop.test/form', $issuedAt);
        }

        $this->assertSame($accepted->token()->value(), $store->loadByToken($accepted->token(), $context, $issuedAt)->token()->value());
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $store->loadByToken($oldestUnused->token(), $context, $issuedAt);
    }

    #[DataProvider('corruptedDirectAttempts')]
    public function testCorruptedDirectAttemptsCannotAuthorizeARetry(UiMode $uiMode): void
    {
        $session = $this->kirby->session();
        $store = new BrowserAttemptStore($session);
        $context = $this->context(uiMode: $uiMode);
        $acceptedAt = new DateTimeImmutable();
        $attempt = $store->issue($context, 'https://shop.test/product', $acceptedAt);
        $acceptedInput = $this->acceptedInput($attempt);
        $binding = AttemptBinding::direct(
            items: $acceptedInput->directSelection()->items,
            contextFingerprint: str_repeat('a', 64),
            guestReference: $context->guestReference(),
        );
        $bound = $store->bindAttempt($acceptedInput, $context, $acceptedAt, $binding);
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
            'attempts' => [$attempt->token()->hash() => $data],
        ]);

        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        $store->loadByToken($attempt->token(), $context, $acceptedAt);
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
        $store = new BrowserAttemptStore($session);
        $context = $this->context();
        $issuedAt = new DateTimeImmutable();
        $attempt = $store->issue($context, 'https://shop.test', $issuedAt);
        $data = $attempt->toArray();
        $data['context'] = [...$context->toArray(), 'userUuid' => ['untrusted']];
        $session->data()->set(BrowserAttemptStore::KEY, [
            'schema' => 1,
            'attempts' => [$attempt->token()->hash() => $data],
        ]);
        $session->data()->set('other', 'keep');

        try {
            $store->loadByToken($attempt->token(), $context, $issuedAt);
            $this->fail('Corrupted actor state must be rejected.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
            $this->assertSame('keep', $session->data()->get('other'));
        }
    }

    private function context(?CartSnapshot $cart = null, UiMode $uiMode = UiMode::Hosted): BrowserAttemptContext
    {
        return BrowserAttemptContext::capture(
            checkoutSource: $cart === null ? CheckoutSource::Direct : CheckoutSource::Cart,
            uiMode: $uiMode,
            languageCode: null,
            userUuid: null,
            csrf: 'native-csrf',
            cart: $cart,
        );
    }

    private function acceptedInput(BrowserAttempt $attempt): CheckoutSubmissionInput
    {
        return new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $attempt->token(),
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('shirt')]),
        );
    }
}
