<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Http\Environment;
use Kirby\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmission;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionParser;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\NewPurchase;
use ProgrammatorDev\StripeCheckout\Checkout\RequestErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ReflectionProperty;

final class CheckoutSubmissionTest extends KirbyTestCase
{
    /** @var array<array-key, mixed> */
    private array $server;
    /** @var list<string> */
    private array $resolved = [];
    private string $price = '10.00';
    private ?Closure $onResolve = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->server = $_SERVER;
        $this->restart();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $_SERVER = $this->server;
    }

    public function testDirectSubmissionBindsCanonicalFactsWithoutCreatingAnOrderOrQuotingShipping(): void
    {
        $body = [
            ...$this->bootstrapData(),
            'items' => [
                // These distinct option IDs compare equal numerically. Their order must not affect merging or retries.
                ['reference' => 'sized-shirt', 'options' => (object) ['01' => 'large', '001' => 'blue']],
                ['reference' => 'sized-shirt', 'options' => (object) ['001' => 'blue', '01' => 'large']],
            ],
            'shippingCountry' => 'PT',
        ];
        $this->request($body);
        $acceptedAt = new DateTimeImmutable();
        $submission = $this->createSubmission($acceptedAt);
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $lineItem = $purchase->checkoutContext->items()[0];
        $this->assertSame('sized-shirt', $lineItem->productReference());
        $this->assertSame(2, $lineItem->quantity());
        $this->assertSame(['001' => 'blue', '01' => 'large'], $lineItem->productRequest()->selectedOptions());
        $this->assertSame('20.00', (string) $purchase->checkoutContext->subtotal()->getAmount());
        $this->assertNull($purchase->initiatingShippingSnapshot);
        $this->assertSame($acceptedAt->getTimestamp(), $submission->attempt()->boundAt());
        $this->assertCount(1, $this->resolved);
        $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());
        $state = json_encode($this->kirby->session()->data()->get(BrowserAttemptStore::KEY), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('sized-shirt', $state);
        $this->assertStringNotContainsString($body['attemptToken'], $state);
        $this->assertStringNotContainsString('sk_test_server', $state);

        $body['items'] = [[
            'reference' => 'sized-shirt',
            'quantity' => 2,
            'options' => (object) ['001' => 'blue', '01' => 'large'],
        ]];
        $this->request($body);
        $duplicate = $this->createSubmission($acceptedAt->modify('+1 minute'));
        $duplicatePurchase = $duplicate->purchase();
        $this->assertInstanceOf(NewPurchase::class, $duplicatePurchase);
        $this->assertSame($purchase->attemptBinding->fingerprint(), $duplicatePurchase->attemptBinding->fingerprint());
        $this->assertSame($acceptedAt->getTimestamp(), $duplicate->attempt()->boundAt());
    }

    public function testCartSubmissionUsesOnlySavedSelections(): void
    {
        $cart = new CartSnapshot('cart', 'revision', [new CartEntry('line', new ProductRequest('shirt', 3))], 1, 1, 'PT');
        $store = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
        $store->mutate(static fn(CartSnapshot $current): CartSnapshot => $cart);
        $this->request($this->bootstrapData(CheckoutSource::Cart));
        $submission = $this->createSubmission();
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $this->assertSame(CheckoutSource::Cart, $purchase->checkoutContext->checkoutSource());
        $this->assertSame('revision', $purchase->attemptBinding->cartRevision());
        $this->assertNull($purchase->initiatingShippingSnapshot);
        $this->assertSame(3, $purchase->checkoutContext->items()[0]->quantity());
        $this->assertCount(1, $this->resolved);
        $this->assertSame('revision', $store->read()->revision());
    }

    public function testInvalidSecondCartSelectionStopsBeforePurchaseHooks(): void
    {
        $cart = new CartSnapshot('cart', 'revision', [
            new CartEntry('first', new ProductRequest('shirt')),
            new CartEntry('second', new ProductRequest('sized-shirt', selectedOptions: ['01' => 'removed'])),
        ], 1, 1);
        $store = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
        $store->mutate(static fn(): CartSnapshot => $cart);
        $validated = [];
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function (ProductRequest $request) use (&$validated): void {
                $validated[] = $request->reference();
            },
        ]]);
        $this->request($this->bootstrapData(CheckoutSource::Cart));

        try {
            $this->createSubmission();
            $this->fail('Expected the removed option to block Checkout.');
        } catch (InvalidProductException $error) {
            $this->assertSame(ProductErrorCode::SELECTED_OPTIONS_INVALID, $error->errorCode());
            $this->assertSame([], $validated);
        }
    }

    public function testSeparateCartFormsBindIndependentlyBeforeAnOrderExists(): void
    {
        $cart = new CartSnapshot('cart', 'revision', [new CartEntry('line', new ProductRequest('shirt', 3))], 1, 1, 'PT');
        $store = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
        $store->mutate(static fn(CartSnapshot $current): CartSnapshot => $cart);
        $firstBody = $this->bootstrapData(CheckoutSource::Cart);
        $secondBody = $this->bootstrapData(CheckoutSource::Cart);
        $this->assertNotSame($firstBody['attemptToken'], $secondBody['attemptToken']);

        $acceptedAt = new DateTimeImmutable();
        $this->request($firstBody);
        $first = $this->createSubmission($acceptedAt);
        $this->request($secondBody);
        $second = $this->createSubmission($acceptedAt->modify('+1 second'));

        $this->assertSame($firstBody['attemptToken'], $first->attempt()->token()->value());
        $this->assertSame($secondBody['attemptToken'], $second->attempt()->token()->value());
        $this->assertSame($acceptedAt->getTimestamp(), $first->attempt()->boundAt());
        $this->assertSame($acceptedAt->getTimestamp() + 1, $second->attempt()->boundAt());
        $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());

        $state = json_encode($this->kirby->session()->data()->get(BrowserAttemptStore::KEY), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString($firstBody['attemptToken'], $state);
        $this->assertStringNotContainsString($secondBody['attemptToken'], $state);
    }

    #[DataProvider('physicalCheckoutSources')]
    public function testPhysicalSubmissionBindsTheItemPriceAndShippingCountryBeforeOrderPersistence(CheckoutSource $checkoutSource): void
    {
        if ($checkoutSource === CheckoutSource::Cart) {
            $cart = new CartSnapshot('cart', 'revision', [new CartEntry('line', new ProductRequest('physical', 2))], 1, 1, 'PT');
            $store = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
            $store->mutate(static fn(CartSnapshot $current): CartSnapshot => $cart);
        }

        $body = $this->bootstrapData($checkoutSource, json: false);

        if ($checkoutSource === CheckoutSource::Direct) {
            $body['items'] = [['reference' => 'physical', 'quantity' => '2']];
            $body['shippingCountry'] = 'PT';
        }

        $formBody = http_build_query($body);
        $headers = [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-CSRF' => null,
        ];
        $this->request($formBody, $headers);
        $acceptedAt = new DateTimeImmutable();
        $submission = $this->createSubmission($acceptedAt);
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $this->assertCount(1, $purchase->checkoutContext->shippableItems());
        $this->assertSame('physical', $purchase->checkoutContext->shippableItems()[0]->productReference());
        $this->assertSame(2, $purchase->checkoutContext->shippableItems()[0]->quantity());
        $this->assertSame(['PT'], $purchase->initiatingShippingSnapshot?->allowedCountries());
        $this->assertSame($acceptedAt->getTimestamp(), $submission->attempt()->boundAt());

        // The shipping rate stays fixed when the product price changes.
        $this->price = '12.00';
        $this->request($formBody, $headers);

        try {
            $this->createSubmission($acceptedAt->modify('+1 second'));
            $this->fail('The same attempt cannot accept a different item price before the Order is saved.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());
    }

    /** @return iterable<string, array{CheckoutSource}> */
    public static function physicalCheckoutSources(): iterable
    {
        yield 'Cart' => [CheckoutSource::Cart];
        yield 'Direct' => [CheckoutSource::Direct];
    }

    public function testDirectAliasIsRejectedBeforePurchaseHooksAndLeavesTheTokenAvailable(): void
    {
        $validated = [];
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function (ProductRequest $request) use (&$validated): void {
                $validated[] = $request->reference();
            },
        ]]);
        $body = $this->bootstrapData();
        $this->request([...$body, 'items' => [['reference' => 'alias']]]);

        try {
            $this->createSubmission();
            $this->fail('A Direct submission must use the product reference returned by the resolver.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(SelectionErrorCode::INVALID, $error->errorCode());
        }

        $this->request([...$body, 'items' => [['reference' => 'shirt']]]);
        $this->createSubmission();
        $this->assertSame(['shirt'], $validated);
    }

    public function testDirectDuplicatesArePricedTogether(): void
    {
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => [
                function (Money $price, ProductRequest $request): Money {
                    if ($request->reference() !== 'shirt' || $request->quantity() !== 3) {
                        throw new ProductUnavailableException();
                    }

                    return $price->minus(Money::of('1.50', 'EUR'));
                },
                fn(Money $price): Money => $price->minus(Money::of('0.50', 'EUR')),
            ],
        ]]);
        $this->request([...$this->bootstrapData(), 'items' => [
            ['reference' => 'shirt'],
            ['reference' => 'shirt', 'quantity' => 2],
        ]]);
        $submission = $this->createSubmission();
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $this->assertCount(1, $purchase->checkoutContext->items());
        $lineItem = $purchase->checkoutContext->items()[0];
        $this->assertSame('shirt', $lineItem->productReference());
        $this->assertSame(3, $lineItem->quantity());
        $this->assertSame('8.00', (string) $lineItem->price()->getAmount());
        $this->assertSame('24.00', (string) $purchase->checkoutContext->subtotal()->getAmount());
    }

    public function testDirectDuplicatesCannotBypassAQuantityLimit(): void
    {
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function (ProductRequest $request): void {
                if ($request->quantity() > 2) {
                    throw new ProductUnavailableException();
                }
            },
        ]]);
        $this->expectException(ProductUnavailableException::class);
        (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('shirt'),
            new ProductRequest('shirt', 2),
        ]));
    }

    #[DataProvider('cartOverrides')]
    public function testCartSubmissionCannotOverrideSavedPurchaseInput(string $field): void
    {
        $body = [...$this->bootstrapData(CheckoutSource::Cart), $field => $field === 'items' ? [['reference' => 'other']] : 'PT'];
        $this->request($body);
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(RequestErrorCode::INVALID_BODY);
        CheckoutSubmissionParser::parse($this->kirby);
    }

    /** @return iterable<string, array{string}> */
    public static function cartOverrides(): iterable
    {
        yield 'products' => ['items'];
        yield 'country' => ['shippingCountry'];
    }

    public function testAnUnavailableProductLeavesTheIssuedActionUnbound(): void
    {
        $this->onResolve = static function (): never {
            throw new \ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException();
        };
        $submissionData = $this->bootstrapData();
        $this->request([...$submissionData, 'items' => [['reference' => 'shirt']]]);

        try {
            $this->createSubmission();
            $this->fail('An unavailable product cannot accept the action.');
        } catch (\ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException) {
            /** @var array{attempts: array<string, array{boundAt: int|null}>} $state */
            $state = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);
            $this->assertNull($state['attempts'][hash('sha256', $submissionData['attemptToken'])]['boundAt']);
            $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());
        }
    }

    public function testProjectResolutionRunsWithoutHoldingTheNativeSessionLock(): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->onResolve = function (): void {
            $paths = glob($this->environment->workspace()->roots()['sessions'] . '/*.sess');
            $this->assertIsArray($paths);
            $this->assertCount(1, $paths);
            $handle = fopen($paths[0], 'r+');
            $this->assertIsResource($handle);

            try {
                // Probe the actual native file lock without blocking the suite if the workflow regresses.
                $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            } finally {
                flock($handle, LOCK_UN);
                fclose($handle);
            }
        };
        $this->request($body);
        $this->createSubmission();
        $this->assertCount(1, $this->resolved);
    }

    #[DataProvider('changedPurchases')]
    public function testBoundDirectPurchaseCannotChangeBeforeOrderPersistence(string $change): void
    {
        $body = [
            ...$this->bootstrapData(),
            'items' => [['reference' => 'shirt'], ['reference' => 'book']],
            'shippingCountry' => 'PT',
        ];
        $this->request($body);
        $acceptedAt = new DateTimeImmutable();
        $submission = $this->createSubmission($acceptedAt);

        if ($change === 'country') {
            $body['shippingCountry'] = 'ES';
        } elseif ($change === 'quantity') {
            $body['items'][0]['quantity'] = 2;
        } elseif ($change === 'options') {
            $body['items'][0]['options'] = (object) ['size' => 'large'];
        } elseif ($change === 'order') {
            $body['items'] = array_reverse($body['items']);
        } elseif ($change === 'price') {
            $this->price = '12.00';
        } elseif ($change === 'purchase price') {
            $this->kirby->extend(['hooks' => [
                'programmatordev.stripe-checkout.purchase.price' => fn(): Money => Money::of('8.00', 'EUR'),
            ]]);
        } else {
            $body['items'][0]['reference'] = 'other';
        }

        $this->request($body);

        try {
            $this->createSubmission($acceptedAt->modify('+1 second'));
            $this->fail('An accepted purchase must remain bound.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());

            if (in_array($change, ['price', 'purchase price'], true) === false) {
                $this->assertSame(['shirt', 'book'], $this->resolved);
            }
        }

        /** @var array{attempts: array<string, array{bindingFingerprint: string}>} $state */
        $state = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $this->assertSame($purchase->attemptBinding->fingerprint(), $state['attempts'][$submission->attempt()->token()->hash()]['bindingFingerprint']);
        $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());
    }

    /** @return iterable<string, array{string}> */
    public static function changedPurchases(): iterable
    {
        yield 'country' => ['country'];
        yield 'quantity' => ['quantity'];
        yield 'options' => ['options'];
        yield 'order' => ['order'];
        yield 'price' => ['price'];
        yield 'purchase price' => ['purchase price'];
        yield 'selection' => ['selection'];
    }

    #[DataProvider('shippingTaxPolicyChanges')]
    public function testShippingTaxPolicyChangesCannotRetargetAnAcceptedAction(string $settingName, string $settingValue): void
    {
        $this->restart(['settings' => ['automaticTax' => true]]);
        // Scoped operator edits preserve the submitting guest's actor and native CSRF context.
        /** @var Page $settingsPage */
        $settingsPage = $this->kirby->impersonate('kirby', fn(): Page => (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'shippingTaxBehavior' => 'inclusive',
            'shippingTaxCode' => 'shipping',
        ]));
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'physical']], 'shippingCountry' => 'PT'];
        $this->request($body);
        $acceptedAt = new DateTimeImmutable();
        $submission = $this->createSubmission($acceptedAt);
        $purchase = $submission->purchase();
        $this->assertInstanceOf(NewPurchase::class, $purchase);
        $this->assertNotNull($purchase->initiatingShippingSnapshot);
        $shippingOption = $purchase->initiatingShippingSnapshot->options()[0];
        $this->assertSame(TaxBehavior::Inclusive, $shippingOption->taxBehavior());
        $this->assertSame('txcd_92010001', $shippingOption->taxCode());
        $this->kirby->impersonate('kirby', fn(): Page => $settingsPage->update([$settingName => $settingValue]));
        $this->request($body);

        try {
            $this->createSubmission($acceptedAt->modify('+1 minute'));
            $this->fail('Changed shipping tax policy must not rebind an accepted purchase.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        /** @var array{attempts: array<string, array{bindingFingerprint: string, boundAt: int}>} $state */
        $state = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);
        $attempt = $state['attempts'][$submission->attempt()->token()->hash()];
        $this->assertSame($purchase->attemptBinding->fingerprint(), $attempt['bindingFingerprint']);
        $this->assertSame($acceptedAt->getTimestamp(), $attempt['boundAt']);
        $this->assertCount(0, (new StripeCheckout($this->kirby))->orders());
    }

    /** @return iterable<string, array{string, string}> */
    public static function shippingTaxPolicyChanges(): iterable
    {
        yield 'tax behavior' => ['shippingTaxBehavior', 'exclusive'];
        yield 'tax code' => ['shippingTaxCode', 'nontaxable'];
    }

    public function testCartChangesRejectBeforeProductResolution(): void
    {
        $store = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
        $cart = new CartSnapshot('cart', 'revision', [new CartEntry('line', new ProductRequest('shirt'))], 1, 1);
        $store->mutate(static fn(CartSnapshot $current): CartSnapshot => $cart);
        $body = $this->bootstrapData(CheckoutSource::Cart);
        $store->mutate(static fn(CartSnapshot $current): CartSnapshot => new CartSnapshot('cart', 'changed', $current->entries(), 1, 2));
        $this->request($body);

        try {
            $this->createSubmission();
            $this->fail('The issued revision must match.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CartErrorCode::REVISION_CONFLICT, $error->errorCode());
            $this->assertSame([], $this->resolved);
        }
    }

    public function testAnotherActorCannotResolveOrBindTheIssuedAction(): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->kirby->impersonate('kirby');
        $this->request($body);

        try {
            $this->createSubmission();
            $this->fail('Changing actor cannot reuse guest authority.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
            $this->assertSame([], $this->resolved);
        }
    }

    public function testAChangedLanguageCannotReuseTheIssuedAction(): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->kirby->setCurrentLanguage('pt');
        $this->request($body);
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_CONFLICT);
        $this->createSubmission();
    }

    public function testAnUnissuedTokenCannotResolveProducts(): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->kirby->session()->data()->remove(BrowserAttemptStore::KEY);
        $this->request($body);

        try {
            $this->createSubmission();
            $this->fail('A valid token must also be issued in this browser.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, $error->errorCode());
            $this->assertSame([], $this->resolved);
        }
    }

    public function testFormNormalizationPreservesOnlyTheDocumentedTransportValues(): void
    {
        $body = [...$this->bootstrapData(json: false), 'items' => [['reference' => 'shirt', 'quantity' => '2', 'options' => ['size' => 'large']]], 'shippingCountry' => ''];
        $this->request(http_build_query($body), headers: ['Content-Type' => 'application/x-www-form-urlencoded', 'X-CSRF' => null]);
        $input = CheckoutSubmissionParser::parse($this->kirby);
        $directSelection = $input->directSelection();
        $this->assertSame(2, $directSelection->items[0]->quantity());
        $this->assertSame(['size' => 'large'], $directSelection->items[0]->selectedOptions());
        $this->assertNull($directSelection->shippingCountry);
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidInput')]
    public function testInvalidInputDoesNotResolveOrBind(array $changes, string $errorCode): void
    {
        $submissionData = $this->bootstrapData();
        $body = [...$submissionData, 'items' => [['reference' => 'shirt']], ...$changes];
        $this->request($body);

        try {
            $this->createSubmission();
            $this->fail('Expected invalid input.');
        } catch (CheckoutInputException $error) {
            $this->assertSame($errorCode, $error->errorCode());
            $this->assertSame([], $this->resolved);
            /** @var array{attempts: array<string, array{boundAt: int|null}>} $state */
            $state = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);
            $this->assertNull($state['attempts'][hash('sha256', $submissionData['attemptToken'])]['boundAt']);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidInput(): iterable
    {
        yield 'protected currency' => [['currency' => 'USD'], RequestErrorCode::INVALID_BODY];
        yield 'protected actor' => [['userUuid' => 'user://other'], RequestErrorCode::INVALID_BODY];
        yield 'JSON CSRF belongs in header' => [['csrf' => 'body-token'], RequestErrorCode::INVALID_BODY];
        yield 'direct revision' => [['revision' => 'revision'], RequestErrorCode::INVALID_BODY];
        yield 'unknown source' => [['source' => 'unknown'], RequestErrorCode::INVALID_BODY];
        yield 'empty items' => [['items' => []], SelectionErrorCode::INVALID];
        yield 'object instead of items list' => [['items' => (object) ['first' => (object) ['reference' => 'shirt']]], SelectionErrorCode::INVALID];
        yield 'too many inputs' => [['items' => array_fill(0, 101, ['reference' => 'shirt'])], SelectionErrorCode::LINE_LIMIT_EXCEEDED];
        yield 'JSON string quantity' => [['items' => [['reference' => 'shirt', 'quantity' => '2']]], SelectionErrorCode::QUANTITY_INVALID];
        yield 'JSON options list' => [['items' => [['reference' => 'shirt', 'options' => []]]], SelectionErrorCode::INVALID];
        yield 'protected line price' => [['items' => [['reference' => 'shirt', 'price' => '0.01']]], SelectionErrorCode::INVALID];
        yield 'internal options key' => [['items' => [['reference' => 'shirt', 'selectedOptions' => []]]], SelectionErrorCode::INVALID];
        yield 'array country' => [['shippingCountry' => []], ShippingErrorCode::COUNTRY_INVALID];
        yield 'integer country' => [['shippingCountry' => 1], ShippingErrorCode::COUNTRY_INVALID];
        yield 'empty JSON country' => [['shippingCountry' => ''], ShippingErrorCode::COUNTRY_INVALID];
        yield 'lowercase country code' => [['shippingCountry' => 'pt'], ShippingErrorCode::COUNTRY_INVALID];
        yield 'unsupported country code' => [['shippingCountry' => 'CU'], ShippingErrorCode::COUNTRY_INVALID];
    }

    #[DataProvider('invalidBodies')]
    public function testMalformedBodiesAreRejectedWithoutKirbyFallback(string $body, string $contentType): void
    {
        $this->bootstrapData();
        $this->request($body, headers: ['Content-Type' => $contentType]);
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(RequestErrorCode::INVALID_BODY);
        CheckoutSubmissionParser::parse($this->kirby);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidBodies(): iterable
    {
        yield 'JSON array' => ['[]', 'application/json'];
        yield 'form body labelled JSON' => ['source=direct&items[0][reference]=shirt', 'application/json'];
        yield 'JSON body labelled form' => ['{"source":"direct"}', 'application/x-www-form-urlencoded'];
        yield 'invalid JSON' => ['{', 'application/json'];
    }

    /** @param array<string, string|null> $headers */
    #[DataProvider('requestSecurity')]
    public function testRequestSecurityRejectsBeforeResolution(array $headers, string $errorCode): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->request($body, $headers);

        try {
            $this->createSubmission();
            $this->fail('Request security must reject this submission.');
        } catch (CheckoutInputException $error) {
            $this->assertSame($errorCode, $error->errorCode());
            $this->assertSame([], $this->resolved);
        }
    }

    /** @return iterable<string, array{array<string, string|null>, string}> */
    public static function requestSecurity(): iterable
    {
        yield 'missing CSRF' => [['X-CSRF' => null], RequestErrorCode::CSRF_INVALID];
        yield 'wrong CSRF' => [['X-CSRF' => 'wrong'], RequestErrorCode::CSRF_INVALID];
        yield 'foreign origin' => [['Origin' => 'https://other.test'], RequestErrorCode::ORIGIN_INVALID];
        yield 'foreign origin with good referer' => [['Origin' => 'https://other.test', 'Referer' => 'https://kirby-stripe-checkout.test/shop'], RequestErrorCode::ORIGIN_INVALID];
        yield 'opaque origin' => [['Origin' => 'null'], RequestErrorCode::ORIGIN_INVALID];
        yield 'different scheme' => [['Origin' => 'http://kirby-stripe-checkout.test'], RequestErrorCode::ORIGIN_INVALID];
        yield 'different port' => [['Origin' => 'https://kirby-stripe-checkout.test:444'], RequestErrorCode::ORIGIN_INVALID];
        yield 'foreign referer fallback' => [['Origin' => null, 'Referer' => 'https://other.test/shop'], RequestErrorCode::ORIGIN_INVALID];
        yield 'unsupported media' => [['Content-Type' => 'text/plain'], RequestErrorCode::UNSUPPORTED_MEDIA_TYPE];
    }

    #[DataProvider('sameOriginHeaders')]
    public function testValidCsrfWorksWithTheSupportedOriginHeaderContexts(?string $origin, ?string $referer): void
    {
        $body = [...$this->bootstrapData(), 'items' => [['reference' => 'shirt']]];
        $this->request($body, ['Origin' => $origin, 'Referer' => $referer]);
        $input = CheckoutSubmissionParser::parse($this->kirby);
        $this->assertSame(CheckoutSource::Direct, $input->checkoutSource());
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function sameOriginHeaders(): iterable
    {
        yield 'explicit default port' => ['https://KIRBY-STRIPE-CHECKOUT.test:443', null];
        yield 'same-origin referer' => [null, 'https://kirby-stripe-checkout.test/shop'];
        yield 'browser omits both' => [null, null];
    }

    private function createSubmission(?DateTimeImmutable $acceptedAt = null): CheckoutSubmission
    {
        $acceptedAt ??= new DateTimeImmutable();
        $checkoutSubmissionResolver = (new RuntimeFactory($this->kirby))->checkoutSubmissionResolver(CheckoutSubmissionParser::parse($this->kirby));
        $checkoutSubmissionAuthorization = $checkoutSubmissionResolver->authorize($acceptedAt);

        return $checkoutSubmissionResolver->resolve($checkoutSubmissionAuthorization, $acceptedAt);
    }

    /**
     * @return array{
     *     csrf?: string,
     *     source: string,
     *     attemptToken: string,
     *     revision?: string,
     *     items?: list<array{reference: string, quantity: int, options?: array<string, string>}>,
     *     shippingCountry?: string
     * }
     */
    private function bootstrapData(CheckoutSource $checkoutSource = CheckoutSource::Direct, bool $json = true): array
    {
        $data = (new StripeCheckout($this->kirby))->checkout($checkoutSource)->submissionData();

        if ($json) {
            unset($data['csrf']);
        }

        return $data;
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string|null> $headers
     */
    private function request(array|string $body, array $headers = []): void
    {
        $_SERVER = $this->server;
        $keys = ['HTTP_ACCEPT', 'HTTP_CONTENT_TYPE', 'HTTP_X_CSRF', 'HTTP_ORIGIN', 'HTTP_REFERER', 'CONTENT_TYPE'];

        foreach ($keys as $key) {
            unset($_SERVER[$key]);
        }

        $headers = array_replace([
            'Content-Type' => 'application/json',
            'X-CSRF' => (string) $this->kirby->csrf(),
            'Origin' => 'https://kirby-stripe-checkout.test',
        ], $headers);

        foreach ($headers as $key => $value) {
            if ($value !== null) {
                $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $key))] = $value;
            }
        }

        (new ReflectionProperty(Environment::class, 'info'))->setValue($this->kirby->environment(), $_SERVER);
        (new ReflectionProperty(App::class, 'request'))->setValue($this->kirby, new Request([
            'method' => 'POST',
            'url' => 'https://kirby-stripe-checkout.test/en/stripe-checkout/checkout',
            'body' => is_array($body) ? json_encode((object) $body, JSON_THROW_ON_ERROR) : $body,
        ]));
    }

    /** @param array<string, mixed> $options */
    private function restart(array $options = []): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout' => array_replace_recursive([
                'settings' => [
                    'currency' => 'EUR',
                    'successDestination' => '/complete',
                    'cancelDestination' => '/cart',
                    'defaultRequiresShipping' => false,
                    'shippingZones' => [[
                        'name' => 'Portugal',
                        'scope' => 'selected_countries',
                        'countries' => ['PT'],
                        'options' => [[
                            'key' => 'standard',
                            'label' => 'Standard delivery',
                            'amount' => '4.90',
                        ]],
                    ]],
                ],
                'stripe' => ['secretKey' => 'sk_test_server', 'webhookSecret' => 'whsec_test_hook'],
                'products' => ['resolver' => function (string $reference): Product {
                    $this->resolved[] = $reference;
                    $this->onResolve?->__invoke();
                    $price = new Price(Money::of($this->price, 'EUR'));
                    $reference = $reference === 'alias' ? 'shirt' : $reference;

                    return new Product(
                        reference: $reference,
                        name: 'Product',
                        requiresShipping: $reference === 'physical',
                        price: $price,
                        productOptions: $reference === 'sized-shirt'
                            ? ProductFixture::singleVariant([
                                new SelectedOption('01', 'Size', 'large', 'Large'),
                                new SelectedOption('001', 'Colour', 'blue', 'Blue'),
                            ], $price, false, 'large-blue')
                            : new ProductOptions([], []),
                    );
                }],
            ], $options)],
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
            impersonate: null,
        );
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('en');
    }
}
