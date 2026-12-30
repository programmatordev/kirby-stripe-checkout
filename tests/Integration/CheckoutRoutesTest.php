<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Closure;
use DateTimeImmutable;
use Fiber;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\User;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use Kirby\Http\Environment;
use Kirby\Http\Request;
use Kirby\Http\Response;
use Kirby\Session\Session;
use Kirby\Session\Sessions;
use Kirby\Template\Snippet;
use Kirby\Toolkit\A;
use Kirby\Toolkit\Dom;
use PHPUnit\Framework\Attributes\BackupGlobals;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Exception\CartException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutFormFailureStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmission;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestCustomizer;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderWriteLock;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ShippingQuotePipeline;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;
use ReflectionProperty;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\Exception\ApiConnectionException;
use Stripe\HttpClient\ClientInterface;

final class CheckoutRoutesTest extends KirbyTestCase
{
    private const SHIRT_ITEM = [
        'reference' => 'shirt',
        'quantity' => 2,
        'options' => ['size' => 'large'],
    ];

    private const PORTUGAL_SHIPPING_ZONE = [
        'name' => 'Portugal',
        'scope' => 'selected_countries',
        'countries' => ['PT'],
        'options' => [[
            'key' => 'standard',
            'label' => 'Standard delivery',
            'amount' => '4.90',
        ]],
    ];

    /** @var list<array{method: string, url: string, parameters: array<array-key, mixed>, idempotencyKey: ?string}> */
    private array $requests = [];

    /** @var array<string, mixed>|null */
    private ?array $session = null;

    private int $resolutions = 0;
    private int $customizations = 0;
    private bool $pauseSessionCreation = false;
    private bool $uncertain = false;
    private bool $readUnavailable = false;
    private ?int $providerStatus = null;
    /** @var array<string, string> */
    private array $providerErrorHeaders = ['stripe-should-retry' => 'false'];
    private string $sessionStatus = 'open';
    private string $sessionPaymentStatus = 'unpaid';
    private string $paymentIntentStatus = 'requires_payment_method';
    private string $createdSessionId = 'cs_test_browser';
    /** @var array<string, mixed>|null */
    private ?array $paymentNextAction = null;
    private string $price = '16.00';

    /** @var array<string, mixed>|null */
    private ?array $sessionRequest = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->restart();
    }

    #[DataProvider('checkoutModesAndSources')]
    public function testCreatesAndReusesOnlyAuthorizedModeSpecificPresentation(UiMode $uiMode, CheckoutSource $checkoutSource): void
    {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $created = $this->send($body);

        $expected = [
            'ok' => true,
            'data' => $uiMode === UiMode::Hosted
                ? ['uiMode' => 'hosted', 'redirectUrl' => 'https://checkout.stripe.com/c/pay/cs_test_browser']
                : ['uiMode' => 'embedded', 'clientSecret' => 'cs_test_browser_secret_private'],
        ];
        $this->assertSame(201, $created->code());
        $this->assertSame($expected, $this->body($created));
        $this->assertPrivate($created);
        $this->assertSame(1, $this->resolutions);
        $this->assertSame(1, $this->customizations);
        $this->price = '19.00';
        $duplicate = $this->send($body);
        $this->assertSame(200, $duplicate->code());
        $this->assertSame($expected, $this->body($duplicate));
        $this->assertCount(2, $this->requests);
        $this->assertSame('post', $this->requests[0]['method']);
        $this->assertSame('get', $this->requests[1]['method']);
        $this->assertSame(1, $this->resolutions);
        $this->assertSame(1, $this->customizations);

        $data = $this->orderData($body);
        $this->assertSame(CheckoutStatus::Open->value, $data['checkoutStatus']);
        $this->assertSame($checkoutSource->value, OrderData::map($data['checkoutAttempt'])['source']);
        $stored = json_encode([$data, $this->kirby->session()->data()->get(BrowserAttemptStore::KEY)], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('https://checkout.stripe.com', $stored);
        $this->assertStringNotContainsString('cs_test_browser_secret_private', $stored);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{UiMode, CheckoutSource}> */
    public static function checkoutModesAndSources(): iterable
    {
        yield 'hosted cart' => [UiMode::Hosted, CheckoutSource::Cart];
        yield 'hosted direct' => [UiMode::Hosted, CheckoutSource::Direct];
        yield 'embedded cart' => [UiMode::Embedded, CheckoutSource::Cart];
        yield 'embedded direct' => [UiMode::Embedded, CheckoutSource::Direct];
    }

    /** @return iterable<string, array{UiMode}> */
    public static function uiModes(): iterable
    {
        foreach (UiMode::cases() as $uiMode) {
            yield $uiMode->value => [$uiMode];
        }
    }

    #[DataProvider('uiModes')]
    public function testChangedDirectSelectionStartsANewPurchaseWithoutRetargetingTheOriginalForm(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $original = $this->submission();
        $originalSessionId = $this->createdSessionId;
        $this->assertSame(201, $this->send($original)->code());
        $originalSession = $this->session;
        $originalSessionRequest = $this->sessionRequest;

        $changed = $original;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->price = '19.00';
        $this->createdSessionId = 'cs_test_changed';
        $this->assertSame(201, $this->sendForm($changed, 'application/json')->code());
        $this->assertSame(3, A::get($this->requests[2]['parameters'], 'line_items.0.quantity'));
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[2]['idempotencyKey']);

        // The old token still identifies only the original selection, even after the same change.
        $this->session = $originalSession;
        $this->sessionRequest = $originalSessionRequest;
        $this->createdSessionId = 'cs_test_another';
        $this->assertSame(201, $this->send($changed)->code());
        $this->assertNotSame($this->requests[2]['idempotencyKey'], $this->requests[4]['idempotencyKey']);
        $this->assertCount(3, (new OrderPageStore($this->kirby))->orders());

        $this->session = $originalSession;
        $this->sessionRequest = $originalSessionRequest;
        $original['items'] = [['reference' => 'product'], ['reference' => 'product']];
        $this->assertSame(200, $this->send($original)->code());
        $this->assertSame('32.00', $this->orderData($original)['subtotal']);
        $this->assertSame(['post', 'get', 'post', 'get', 'post', 'get'], array_column($this->requests, 'method'));

        // The fake returns the restored Session regardless of which Session ID the plugin requested.
        foreach ($this->requests as $request) {
            if ($request['method'] === 'get') {
                $this->assertSame('/v1/checkout/sessions/' . $originalSessionId, parse_url($request['url'], PHP_URL_PATH));
            }
        }
    }

    #[DataProvider('uiModes')]
    public function testChangedDirectSelectionAtCapacityPreservesTheOriginalCheckout(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $original = $this->submission();
        $this->assertSame(201, $this->send($original)->code());

        $this->bindRemainingBrowserAttempts();

        $changed = $original;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $response = $this->send($changed);
        $this->assertError($response, 409, 'checkout.attempt_conflict', false);
        $json = $this->body($response);
        $this->assertFalse($json['canSubmit']);
        $this->assertArrayNotHasKey('submissionData', $json);

        if ($uiMode === UiMode::Hosted) {
            $response = $this->sendForm($changed);
            $this->assertSame(303, $response->code());
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $checkoutBootstrap = $this->checkoutAt($location);
            $this->assertSame('checkout.attempt_conflict', $checkoutBootstrap->error()?->code());
            $this->assertFalse($checkoutBootstrap->canSubmit());
            $this->assertSame($original['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);
        }

        $this->assertSame(200, $this->send($original)->code());
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(1, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    #[DataProvider('uiModes')]
    public function testChangedDirectSelectionCannotReplaceACompletedSessionBeforeItsWebhook(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());

        $this->sessionStatus = 'complete';
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame(1, $this->resolutions);
    }

    #[DataProvider('uiModes')]
    public function testChangedDirectSelectionRequiresAMatchingSessionBeforeAcceptingExpiry(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());

        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->readUnavailable = true;
        $this->assertError($this->send($body), 503, 'checkout.session_unavailable', true);

        $this->readUnavailable = false;
        $this->sessionStatus = 'expired';
        $this->assertIsArray($this->session);
        $this->session['id'] = 'another-session';
        $this->assertError($this->send($body), 502, 'checkout.session_incompatible', false);
        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());

        $this->session['id'] = 'cs_test_browser';
        $this->createdSessionId = 'cs_test_changed';
        $this->assertSame(201, $this->send($body)->code());
        $this->assertSame(['post', 'get', 'get', 'get', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    public function testStripeCanRejectAnUncachedTaxCodeAfterThePurchaseIsSaved(): void
    {
        $this->restart(options: [
            'settings' => ['automaticTax' => true],
            'cache' => ['taxCodes' => false],
            'products' => ['resolver' => static fn(string $reference): Product => new Product(
                reference: $reference,
                name: 'Course',
                requiresShipping: false,
                price: new Price(Money::of('16', 'EUR')),
                description: "Part one\nPart two",
                taxCode: new TaxCode('txcd_removed'),
            )],
        ]);
        $body = $this->submission();
        $this->providerStatus = 400;
        $this->assertError($this->send($body), 502, 'checkout.session_rejected', false);

        $data = $this->orderData($body);
        $this->assertSame('creation_failed', $data['checkoutStatus']);
        $line = OrderData::map(OrderData::list($data['initiatingLineItems'])[0]);
        $this->assertSame("Part one\nPart two", $line['description']);
        $this->assertSame('txcd_removed', $line['taxCode']);
        $lineItem = OrderData::map(OrderData::list($this->requests[0]['parameters']['line_items'])[0]);
        $priceData = OrderData::map($lineItem['price_data']);
        $this->assertSame('txcd_removed', OrderData::map($priceData['product_data'])['tax_code']);
    }

    #[DataProvider('uiModes')]
    public function testChangedDirectSelectionCanReplaceADefinitivelyRejectedCreation(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->providerStatus = 400;
        $this->assertError($this->send($body), 502, 'checkout.session_rejected', false);

        $this->providerStatus = null;
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->assertSame(201, $this->send($body)->code());
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('uiModes')]
    public function testJsonRetriesTheChangedDirectPurchaseWithItsOwnToken(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());

        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->uncertain = true;
        $response = $this->send($body);
        $this->assertError($response, 202, 'checkout.session_uncertain', true);
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[2]['idempotencyKey']);

        $this->createdSessionId = 'cs_test_changed';
        $retry = $this->applySubmissionData($body, $response);
        $this->assertSame(200, $this->send($retry)->code());
        $this->assertSame($this->requests[2], $this->requests[3]);
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('uiModes')]
    public function testJsonCanRetrieveTheChangedDirectSessionAfterSuccess(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->createdSessionId = 'cs_test_changed';
        $response = $this->sendForm($body, 'application/json');
        $this->assertSame(201, $response->code());

        // The browser received the response but could not redirect or mount Checkout.
        $retry = $this->applySubmissionData($body, $response);
        $retrieved = $this->sendForm($retry, 'application/json');
        $this->assertSame(200, $retrieved->code());
        $this->assertSame($this->body($response)['data'], $this->body($retrieved)['data']);
        $this->assertArrayNotHasKey('submissionData', $this->body($retrieved));
        $this->assertSame(['post', 'get', 'post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHostedFormRetriesAChangedSelectionWithItsNewTokenAndSavedRequest(): void
    {
        $original = $this->submission();
        $this->assertSame(201, $this->send($original)->code());

        $changed = $original;
        $changed['items'] = [['reference' => 'other', 'quantity' => 1]];
        $this->uncertain = true;
        $location = $this->sendForm($changed)->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.session_uncertain', $checkout->error()?->code());
        $retryData = $checkout->submissionData();
        $this->assertNotSame($original['attemptToken'], $retryData['attemptToken']);
        $this->assertSame($changed['items'], $retryData['items'] ?? null);

        $this->price = '25.00';
        $this->createdSessionId = 'cs_test_changed';
        $response = $this->sendForm($retryData);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_changed', $response->headers()['Location']);
        $this->assertSame($this->requests[2], $this->requests[3]);
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    public function testJsonBlocksAnEvictedCheckoutFormBeforeCreatingAnOrder(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $stripeCheckout = new StripeCheckout($this->kirby);

        // Rendering a product listing can retire the oldest unused form in the same browser.
        for ($index = 0; $index < 100; $index++) {
            $stripeCheckout->checkout(CheckoutSource::Direct);
        }

        $response = $this->send($body);
        $this->assertError($response, 409, 'checkout.attempt_token_invalid', false);
        $json = $this->body($response);
        $this->assertFalse($json['canSubmit'] ?? null);
        $this->assertArrayNotHasKey('submissionData', $json);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(0, $this->requests);
    }

    public function testRejectedDirectChangeDoesNotEvictAnotherForm(): void
    {
        $this->restart(options: ['settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]]]);
        $original = $this->submission();
        $this->assertSame(201, $this->send($original)->code());
        $otherForm = $this->submission();

        // Fill the remaining browser slots so even one unused replacement would retire the other form.
        for ($index = 0; $index < 98; $index++) {
            $this->submission();
        }

        $original['items'] = [['reference' => 'physical']];
        $this->assertError($this->send($original), 409, 'shipping.country_required', false);
        $this->createdSessionId = 'cs_test_other';
        $this->assertSame(201, $this->send($otherForm)->code());
        $this->assertSame(['post', 'get', 'post'], array_column($this->requests, 'method'));
    }

    #[DataProvider('uiModes')]
    public function testIndependentFormsForTheSameCartCreateSeparateOrdersAndSessions(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $firstSubmissionData = $this->submission(CheckoutSource::Cart);
        $laterSubmissionData = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        unset($laterSubmissionData['csrf']);
        $this->assertNotSame($firstSubmissionData['attemptToken'], $laterSubmissionData['attemptToken']);
        $firstRevision = $firstSubmissionData['revision'] ?? null;
        $laterRevision = $laterSubmissionData['revision'] ?? null;
        $this->assertIsString($firstRevision);
        $this->assertSame($firstRevision, $laterRevision);

        $this->assertSame(201, $this->send($firstSubmissionData)->code());
        $this->price = '19.00';
        $this->createdSessionId = 'cs_test_later';
        $this->assertSame(201, $this->send($laterSubmissionData)->code());

        $firstOrder = $this->orderData($firstSubmissionData);
        $laterOrder = $this->orderData($laterSubmissionData);
        $this->assertSame('cs_test_browser', $firstOrder['stripeCheckoutSessionId']);
        $this->assertSame('cs_test_later', $laterOrder['stripeCheckoutSessionId']);
        $this->assertSame('32.00', $firstOrder['subtotal']);
        $this->assertSame('38.00', $laterOrder['subtotal']);
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertNotSame($this->requests[0]['parameters']['client_reference_id'], $this->requests[1]['parameters']['client_reference_id']);
        $this->assertNotNull($this->requests[0]['idempotencyKey']);
        $this->assertNotNull($this->requests[1]['idempotencyKey']);
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
    }

    #[DataProvider('cartRenderOrders')]
    public function testCheckoutUsesTheDisplayedCartRevisionWhenAnotherRequestChangesTheQuantity(bool $cartFirst): void
    {
        // A separate request shares the browser session, but not the page being rendered.
        $otherCart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($otherCart);
        $otherCart->add('product');
        $revision = $otherCart->revision();
        /** @phpstan-ignore-next-line method.notFound */
        $stripeCheckout = $this->kirby->site()->stripeCheckout();
        $this->assertInstanceOf(StripeCheckout::class, $stripeCheckout);

        if ($cartFirst) {
            $cart = $stripeCheckout->cart();
            $otherCart->add('product');
            $submissionData = $stripeCheckout->checkout()->submissionData();
        } else {
            $submissionData = $stripeCheckout->checkout()->submissionData();
            $otherCart->add('product');
            $cart = $stripeCheckout->cart();
        }

        $this->assertSame(1, $cart?->totalQuantity());
        $this->assertSame($revision, $submissionData['revision'] ?? null);
        $this->assertSame(2, $otherCart->totalQuantity());
        $this->assertError($this->sendForm($submissionData, 'application/json'), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, $stripeCheckout->orders());
    }

    /** @return iterable<string, array{bool}> */
    public static function cartRenderOrders(): iterable
    {
        yield 'Cart first' => [true];
        yield 'Checkout first' => [false];
    }

    public function testCheckoutUsesTheRefreshedRevisionAfterACartConflict(): void
    {
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $originalSubmissionData = $stripeCheckout->checkout()->submissionData();
        (new StripeCheckout($this->kirby))->cart()?->add('product');

        try {
            $cart->clear();
            $this->fail('Expected a revision conflict.');
        } catch (CartException $error) {
            $this->assertSame('cart.revision_conflict', $error->errorCode());
        }

        $this->assertSame($cart, $stripeCheckout->cart());
        $this->assertSame(2, $cart->totalQuantity());
        $submissionData = $stripeCheckout->checkout()->submissionData();
        $this->assertSame($cart->revision(), $submissionData['revision'] ?? null);
        $this->assertError($this->sendForm($originalSubmissionData, 'application/json'), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(0, $this->requests);
        $this->assertSame(201, $this->sendForm($submissionData, 'application/json')->code());
    }

    public function testChangedCartRevisionCreatesAnIndependentOrderAndSession(): void
    {
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('product', 2);
        $firstBody = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($firstBody['csrf']);
        $this->assertSame(201, $this->send($firstBody)->code());

        $item = $cart->items()[0];
        $cart->update($item->id(), 3);
        $secondBody = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        unset($secondBody['csrf']);
        $firstRevision = $firstBody['revision'] ?? null;
        $secondRevision = $secondBody['revision'] ?? null;
        $this->assertIsString($firstRevision);
        $this->assertIsString($secondRevision);
        $this->assertNotSame($firstRevision, $secondRevision);
        $this->createdSessionId = 'cs_test_changed_cart';

        $this->assertSame(201, $this->send($secondBody)->code());

        $firstOrder = $this->orderData($firstBody);
        $secondOrder = $this->orderData($secondBody);
        $this->assertSame(CheckoutStatus::Open->value, $firstOrder['checkoutStatus']);
        $this->assertSame('cs_test_browser', $firstOrder['stripeCheckoutSessionId']);
        $this->assertSame(CheckoutStatus::Open->value, $secondOrder['checkoutStatus']);
        $this->assertSame('cs_test_changed_cart', $secondOrder['stripeCheckoutSessionId']);
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    public function testChangedLanguageCreatesAnIndependentCheckoutForTheSameCartRevision(): void
    {
        $stripeCheckout = new StripeCheckout($this->kirby);
        $stripeCheckout->cart()?->add('product', 2);
        $englishBody = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($englishBody['csrf']);
        $this->assertSame(201, $this->send($englishBody)->code());

        $this->kirby->setCurrentLanguage('pt');
        $portugueseBody = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        unset($portugueseBody['csrf']);
        $englishRevision = $englishBody['revision'] ?? null;
        $portugueseRevision = $portugueseBody['revision'] ?? null;
        $this->assertIsString($englishRevision);
        $this->assertSame($englishRevision, $portugueseRevision);
        $this->assertNotSame($englishBody['attemptToken'], $portugueseBody['attemptToken']);
        $this->createdSessionId = 'cs_test_portuguese';

        $this->assertSame(201, $this->send($portugueseBody, languageCode: 'pt')->code());

        $englishOrder = $this->orderData($englishBody);
        $portugueseOrder = $this->orderData($portugueseBody);
        $this->assertSame('en', $englishOrder['languageCode']);
        $this->assertSame('pt', $portugueseOrder['languageCode']);
        $this->assertSame('cs_test_browser', $englishOrder['stripeCheckoutSessionId']);
        $this->assertSame('cs_test_portuguese', $portugueseOrder['stripeCheckoutSessionId']);
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    public function testLoginPreservesTheCartWhenTheGuestCheckoutCompletesBeforeSubmission(): void
    {
        $user = $this->createCustomer('checkout@example.test');
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('product', 2);
        $guestBody = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($guestBody['csrf']);
        $this->assertSame(201, $this->send($guestBody)->code());

        $guestRevision = $guestBody['revision'] ?? null;
        $this->assertIsString($guestRevision);
        $user->loginPasswordless();
        $userCheckout = new StripeCheckout($this->kirby);
        $userCart = $userCheckout->cart();
        $this->assertNotNull($userCart);
        $this->assertSame($guestRevision, $userCart->revision());
        $userBody = $userCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($userBody['csrf']);
        $userRevision = $userBody['revision'] ?? null;
        $this->assertIsString($userRevision);
        $this->assertSame($guestRevision, $userRevision);
        $this->assertNotSame($guestBody['attemptToken'], $userBody['attemptToken']);

        $this->completeCheckout($guestBody);
        $this->createdSessionId = 'cs_test_signed_in';
        $this->assertSame(201, $this->send($userBody)->code());

        $guestOrder = $this->orderData($guestBody);
        $userOrder = $this->orderData($userBody);
        $this->assertArrayNotHasKey('userUuid', $guestOrder);
        $this->assertSame(self::uuidString($user), $userOrder['userUuid']);
        $this->assertSame('cs_test_browser', $guestOrder['stripeCheckoutSessionId']);
        $this->assertSame('cs_test_signed_in', $userOrder['stripeCheckoutSessionId']);
        $this->assertCount(2, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('cartAuthenticationChanges')]
    public function testAuthenticationChangeRejectsTheOldCheckoutButPreservesTheCart(
        UiMode $uiMode,
        ?string $initialEmail,
        ?string $nextEmail,
    ): void {
        $this->restart($uiMode);

        if ($initialEmail !== null) {
            $this->createCustomer($initialEmail)->loginPasswordless();
        }

        $stripeCheckout = new StripeCheckout($this->kirby);
        $stripeCheckout->cart()?->add('product', 2);
        $originalSubmissionData = $stripeCheckout->checkout()->submissionData();
        $this->assertArrayHasKey('revision', $originalSubmissionData);
        $this->assertSame(201, $this->sendForm($originalSubmissionData, 'application/json')->code());

        if ($nextEmail === null) {
            $this->kirby->auth()->logout();
            $expectedUserUuid = null;
            $httpStatus = 403;
            $code = 'request.csrf_invalid';
            $message = 'Your session could not be verified. Return to the store and review your purchase.';
        } else {
            $customer = $this->createCustomer($nextEmail);
            $customer->loginPasswordless();
            $expectedUserUuid = self::uuidString($customer);
            $httpStatus = 409;
            $code = 'checkout.attempt_conflict';
            $message = 'Checkout details have changed. Return to the store and review your purchase.';
        }

        $response = $this->sendForm($originalSubmissionData, 'application/json');
        $this->assertError($response, $httpStatus, $code, false);
        $json = $this->body($response);
        $this->assertIsArray($json['error']);
        $this->assertSame($message, $json['error']['message']);
        $this->assertArrayNotHasKey('submissionData', $json);

        if ($uiMode === UiMode::Hosted) {
            $response = $this->sendForm($originalSubmissionData);
            $this->assertSame($httpStatus, $response->code());
            $this->assertArrayNotHasKey('Location', $response->headers());
            $this->assertStringContainsString($message, $response->body());
        }

        $this->assertCount(1, $this->requests);
        $this->createdSessionId = 'cs_test_current_customer';
        $submissionData = $this->checkoutAt('https://kirby-stripe-checkout.test/en/shop', CheckoutSource::Cart)->submissionData();
        $this->assertSame($originalSubmissionData['revision'], $submissionData['revision'] ?? null);
        $this->assertNotSame($originalSubmissionData['attemptToken'], $submissionData['attemptToken']);
        $this->assertSame(201, $this->sendForm($submissionData, 'application/json')->code());
        $this->assertSame($expectedUserUuid, $this->orderData($submissionData)['userUuid'] ?? null);
    }

    /** @return iterable<string, array{UiMode, ?string, ?string}> */
    public static function cartAuthenticationChanges(): iterable
    {
        foreach (self::checkoutCustomerChanges() as $change => [$initialEmail, $nextEmail]) {
            yield 'hosted ' . $change => [UiMode::Hosted, $initialEmail, $nextEmail];
            yield 'embedded ' . $change => [UiMode::Embedded, $initialEmail, $nextEmail];
        }
    }

    #[DataProvider('checkoutModesAndSources')]
    public function testUncertainMutationRetriesTheExactSavedRequestAndKeyAfterProductRemoval(UiMode $uiMode, CheckoutSource $checkoutSource): void
    {
        $products = ['product' => new Product(
            reference: 'product',
            name: 'Product',
            requiresShipping: false,
            price: new Price(Money::of('20.00', 'EUR')),
        )];
        $this->restart($uiMode, ['products' => ['resolver' => static function (string $reference) use (&$products): Product {
            return $products[$reference] ?? throw new ProductUnavailableException();
        }]]);
        $body = $this->submission($checkoutSource);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => fn(): Money => Money::of('16.00', 'EUR'),
        ]]);
        $this->uncertain = true;
        $pending = $this->send($body);
        $this->assertError($pending, 202, 'checkout.session_uncertain', true);
        $this->assertSame(1600, A::get($this->requests[0]['parameters'], 'line_items.0.price_data.unit_amount'));
        $before = $this->orderData($body);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $before['checkoutStatus']);
        unset($products['product']);
        $retried = $this->send($body);
        $this->assertSame(200, $retried->code());
        $this->assertSame($this->requests[0]['parameters'], $this->requests[1]['parameters']);
        $this->assertSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
        $this->assertNotNull($this->requests[0]['idempotencyKey']);
        $after = $this->orderData($body);
        $this->assertSame(OrderData::map($before['checkoutAttempt'])['retryUntil'], OrderData::map($after['checkoutAttempt'])['retryUntil']);
        $this->assertSame(1, $this->customizations);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testRateLimitedReplayPreservesUncertaintyAndAllowsTheSamePurchaseToRetry(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);

        // Omit the fake's default no-retry directive so the plugin treats the rate limit as temporary.
        $this->providerStatus = 429;
        $this->providerErrorHeaders = [];
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);
        $orderData = $this->orderData($body);
        $checkoutAttempt = OrderData::map($orderData['checkoutAttempt']);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $orderData['checkoutStatus']);
        $this->assertSame('provider_unavailable', OrderData::map($checkoutAttempt['providerFailure'])['type']);

        $this->providerStatus = null;
        $this->assertSame(200, $this->send($body)->code());
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertSame($this->requests[0], $this->requests[2]);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('nonRetryableReplays')]
    public function testNonRetryableReplayCannotReleaseAnUncertainDirectPurchase(
        UiMode $uiMode,
        int $providerStatus,
        string $providerFailureType,
    ): void {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);

        $this->providerStatus = $providerStatus;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', false);
        $orderData = $this->orderData($body);
        $checkoutAttempt = OrderData::map($orderData['checkoutAttempt']);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $orderData['checkoutStatus']);
        $this->assertSame($providerFailureType, OrderData::map($checkoutAttempt['providerFailure'])['type']);

        $this->providerStatus = null;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', false);
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{UiMode, int, string}> */
    public static function nonRetryableReplays(): iterable
    {
        // The fake client includes Stripe-Should-Retry: false on both responses.
        foreach (UiMode::cases() as $uiMode) {
            yield $uiMode->value . ' rejected' => [$uiMode, 403, 'provider_rejected'];
            yield $uiMode->value . ' rate limited' => [$uiMode, 429, 'provider_unavailable'];
        }
    }

    public function testHostedRetryWaitsForTheOriginalOrderToBecomeAvailable(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $response = $this->sendForm($body);
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.session_uncertain', $checkout->error()?->code());

        $store = new OrderPageStore($this->kirby);
        $order = $store->orders()->first() ?? $this->fail('Missing Order.');
        $root = $order->root();
        $unavailable = $this->environment->workspace()->root() . '/unavailable';
        $this->assertTrue(Dir::move($root, $unavailable));

        $blocked = $this->sendForm($checkout->submissionData());
        $location = $blocked->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('persistence.order_unavailable', $checkout->error()?->code());
        $this->assertTrue($checkout->canSubmit());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertCount(0, $store->orders());
        $this->assertSame(['post'], array_column($this->requests, 'method'));
        $this->assertSame(1, $this->resolutions);
        $this->assertSame(1, $this->customizations);

        $this->assertTrue(Dir::move($unavailable, $root));
        $retried = $this->sendForm($checkout->submissionData());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retried->headers()['Location']);
        $this->assertSame($this->requests[0], $this->requests[1]);
    }

    public function testUnreadableCartOrderBlocksOnlyItsOwnRetry(): void
    {
        $this->restart(UiMode::Embedded);
        $body = $this->submission(CheckoutSource::Cart);
        $later = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        unset($later['csrf']);
        $this->assertSame(201, $this->send($body)->code());
        $order = (new OrderPageStore($this->kirby))->orders()->first() ?? $this->fail('Missing Order.');
        $order->version('latest')->update(['subtotal' => 'incorrect'], 'default');

        $this->assertError($this->send($body), 503, 'persistence.order_unavailable', true);
        $this->assertSame(1, $this->resolutions);
        $this->assertSame(1, $this->customizations);
        $this->assertCount(1, $this->requests);

        $this->createdSessionId = 'cs_test_independent';
        $this->assertSame(201, $this->send($later)->code());
        $this->assertSame('cs_test_independent', $this->orderData($later)['stripeCheckoutSessionId']);
    }

    public function testHostedCartRetryRecoversTheOrderOnceItIsAvailableAgain(): void
    {
        $this->restart(options: ['settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]]]);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('physical', 2)->updateShippingCountry('PT');

        // Cart mutations also quote shipping. Count only the initial Checkout and its retries.
        $quoteCalls = 0;
        $this->kirby->extend(['hooks' => [
            ShippingQuotePipeline::FILTER => function (ShippingQuote $quote) use (&$quoteCalls): ShippingQuote {
                $quoteCalls++;
                return $quote;
            },
        ]]);
        $url = 'https://kirby-stripe-checkout.test/en/cart';
        $body = $this->checkoutAt($url, CheckoutSource::Cart)->submissionData();
        $this->uncertain = true;
        $this->assertError($this->sendForm($body, 'application/json'), 202, 'checkout.session_uncertain', true);
        $this->assertSame(['allowed_countries' => ['PT']], $this->requests[0]['parameters']['shipping_address_collection']);

        $store = new OrderPageStore($this->kirby);
        $order = $store->orders()->first() ?? $this->fail('Missing Order.');
        $root = $order->root();
        $unavailable = $this->environment->workspace()->root() . '/unavailable';
        $this->assertTrue(Dir::move($root, $unavailable));

        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $this->assertStringStartsWith($url . '?', $location);
        $checkout = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertSame('persistence.order_unavailable', $checkout->error()?->code());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertCount(0, $store->orders());
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->assertTrue(Dir::move($unavailable, $root));
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($checkout->submissionData())->headers()['Location']);
        $this->assertSame(1, $quoteCalls);
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertCount(1, $store->orders());
    }

    #[DataProvider('uiModes')]
    public function testCreatorHonorsANoRetryResponseRecordedDuringOrderCreated(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission();
        $this->providerStatus = 500;
        $submit = fn(): Response => $this->send($body);
        $overlappingResponse = null;

        // The Order is visible to a second submission while the creator is still delivering its hook.
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.order.created' => function () use ($submit, &$overlappingResponse): void {
                $overlappingResponse = $submit();
            },
        ]]);

        $response = $submit();
        $this->assertInstanceOf(Response::class, $overlappingResponse);
        $this->assertError($overlappingResponse, 202, 'checkout.session_uncertain', false);
        $this->assertError($response, 202, 'checkout.session_uncertain', false);
        $this->assertSame(['post'], array_column($this->requests, 'method'));
    }

    public function testRecoveryRecordsPersistenceBeforeRetryingAnInterruptedCreation(): void
    {
        $body = $this->submission();
        $session = $this->kirby->session();
        $boundAttempts = null;
        // Interrupt the browser update after Kirby has committed the Order but before the first Stripe POST.
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.order.created' => function () use ($session, &$boundAttempts): void {
                $boundAttempts = $session->data()->get(BrowserAttemptStore::KEY);
                $session->data()->remove(BrowserAttemptStore::KEY);
            },
        ]]);
        $response = $this->send($body);
        $this->assertError($response, 409, 'checkout.attempt_token_invalid', false);
        $json = $this->body($response);
        $this->assertArrayNotHasKey('submissionData', $json);
        $this->assertFalse($json['canSubmit']);
        $this->assertCount(0, $this->requests);
        $this->assertSame(CheckoutStatus::Creating->value, $this->orderData($body)['checkoutStatus']);

        $session->data()->set(BrowserAttemptStore::KEY, $boundAttempts);
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);
        $order = (new OrderPageStore($this->kirby))->orders()->first() ?? $this->fail('Missing Order.');
        $this->assertTrue(Dir::remove($order->root()));
        $this->assertError($this->send($body), 503, 'persistence.order_unavailable', true);
        $this->assertSame(1, $this->resolutions);
        $this->assertCount(1, $this->requests);
    }

    #[DataProvider('checkoutSources')]
    public function testHostedFormCannotReplaceAnAttemptLostAfterOrderCreation(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        $session = $this->kirby->session();
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.order.created' => function () use ($session): void {
                $session->data()->remove(BrowserAttemptStore::KEY);
            },
        ]]);

        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('checkout.attempt_token_invalid', $checkoutBootstrap->error()?->code());
        $this->assertLostAttemptCannotBeReplaced($checkoutBootstrap, $body);
        $this->assertCount(0, $this->requests);
    }

    #[DataProvider('checkoutSources')]
    public function testHostedFormCannotReplaceAnAttemptLostAfterATimeout(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        $this->uncertain = true;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);

        // The redirect result survives, but the browser can no longer authorize the original retry.
        $this->kirby->session()->data()->remove(BrowserAttemptStore::KEY);
        $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('checkout.session_uncertain', $checkoutBootstrap->error()?->code());
        $this->assertLostAttemptCannotBeReplaced($checkoutBootstrap, $body);
        $this->assertCount(1, $this->requests);
    }

    public function testHostedSubmissionKeepsTheWinningActionWhenTheOrderDisappearsDuringValidation(): void
    {
        $numberCalls = 0;
        $this->restart(options: ['orders' => ['numberFormatter' => static function () use (&$numberCalls): string {
            if (++$numberCalls === 2) {
                throw new RuntimeException('Order number unavailable.');
            }

            return 'ORD-EXAMPLE';
        }]]);
        $body = $this->submission();
        $store = new OrderPageStore($this->kirby);
        $unavailable = $this->environment->workspace()->root() . '/unavailable';
        $root = null;
        $started = false;
        $submit = fn(): Response => $this->send($body);
        $winningResponse = null;
        $this->uncertain = true;

        // Let the competing request persist the Order and lose its Stripe response before validation finishes.
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function () use (&$started, $submit, &$winningResponse, $store, &$root, $unavailable): void {
                if ($started) {
                    return;
                }

                $started = true;
                $winningResponse = $submit();
                $root = $store->orders()->first()?->root();

                if ($root === null || Dir::move($root, $unavailable) === false) {
                    throw new RuntimeException('Could not move the winning Order.');
                }
            },
        ]]);

        $response = $this->sendForm($body);
        $this->assertInstanceOf(Response::class, $winningResponse);
        $this->assertError($winningResponse, 202, 'checkout.session_uncertain', true);
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('persistence.order_unavailable', $checkout->error()?->code());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertSame(1, $numberCalls);
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->assertIsString($root);
        $this->assertTrue(Dir::move($unavailable, $root));
        $retried = $this->sendForm($checkout->submissionData());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retried->headers()['Location']);
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertCount(1, $store->orders());
    }

    public function testStaleSubmissionCannotRecreateTheOrderSavedByAnotherRequest(): void
    {
        $body = $this->submission();
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $now = new DateTimeImmutable();
        $this->assertIsString($body['attemptToken']);
        $checkoutSubmission = $this->resolveDirectSubmission(
            runtimeFactory: $runtimeFactory,
            attemptToken: new AttemptToken($body['attemptToken']),
            acceptedAt: $now,
        );

        // A full submission can finish the first binding while no Order has been persisted yet.
        $store = new OrderPageStore($this->kirby);
        $this->assertCount(0, $store->orders());
        $this->assertSame(201, $this->send($body)->code());
        $order = $store->orders()->first() ?? $this->fail('Missing Order.');
        $this->assertTrue(Dir::remove($order->root()));

        try {
            $runtimeFactory->checkoutSessionCreator()->submit(
                checkoutSubmission: $checkoutSubmission,
                now: $now,
            );
            $this->fail('A stale submission must not recreate a saved Order.');
        } catch (OrderStorageException $failure) {
            $this->assertSame(PersistenceErrorCode::ORDER_UNAVAILABLE, $failure->errorCode());
        }

        $this->assertCount(0, $store->orders());
        $this->assertSame(1, $this->customizations);
        $this->assertCount(1, $this->requests);
    }

    public function testSavedOrderCannotBeRecoveredWithADifferentBrowserBinding(): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->assertIsString($body['attemptToken']);
        $token = new AttemptToken($body['attemptToken']);
        $session = $this->kirby->session();
        /** @var array{attempts: array<string, array<string, mixed>>} $state */
        $state = $session->data()->get(BrowserAttemptStore::KEY);
        $state['attempts'][$token->hash()]['bindingFingerprint'] = hash('sha256', 'different purchase');
        $session->data()->set(BrowserAttemptStore::KEY, $state);

        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertSame(1, $this->resolutions);
        $this->assertCount(1, $this->requests);
    }

    #[DataProvider('checkoutModesAndSources')]
    public function testModeSwitchCannotReplaceAProtectedPurchase(UiMode $uiMode, CheckoutSource $checkoutSource): void
    {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource, formId: 'buy');

        if ($uiMode === UiMode::Embedded) {
            $this->assertSame(201, $this->send($body)->code());
            $this->followEmbeddedReturn();
            $location = $this->kirby->request()->url()->toString();
            $nextMode = UiMode::Hosted;
        } else {
            $this->uncertain = true;
            $location = $this->sendForm($body)->headers()['Location'];
            $this->assertIsString($location);
            $nextMode = UiMode::Embedded;
        }

        $this->changeStoreConfiguration(['settings' => ['uiMode' => $nextMode->value]]);
        $this->setRequest($location);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $otherForm = $stripeCheckout->checkout($checkoutSource, formId: 'other');
        $this->assertSame($nextMode, $otherForm->uiMode());
        $this->assertTrue($otherForm->canSubmit());

        $attempts = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);

        try {
            $stripeCheckout->checkout($checkoutSource, formId: 'buy');
            $this->fail('A different Checkout mode cannot replace the original purchase.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        $this->assertSame($attempts, $this->kirby->session()->data()->get(BrowserAttemptStore::KEY));
    }

    public function testModeSwitchStillAllowsANewPurchaseAfterAValidationError(): void
    {
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical', 'quantity' => 1]];
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $this->assertNotNull($this->checkoutAt($location)->error());

        $this->changeStoreConfiguration(['settings' => ['uiMode' => 'embedded']]);
        $checkout = $this->checkoutAt($location);
        $this->assertNull($checkout->error());
        $this->assertSame(UiMode::Embedded, $checkout->uiMode());
        $this->assertNotSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertSame([], $this->requests);
    }

    public function testMissingSecretKeyCannotReleaseACompletedHostedDirectPurchase(): void
    {
        $body = $this->submission();
        $this->assertSame(303, $this->sendForm($body)->code());
        $this->completeCheckout($body);
        $this->assertSame(CheckoutStatus::Complete->value, $this->orderData($body)['checkoutStatus']);
        $requestCount = count($this->requests);

        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->changeStoreConfiguration(['stripe' => ['secretKey' => null]]);
        $response = $this->sendForm($body);
        $this->assertSame(503, $response->code());
        $this->assertArrayNotHasKey('Location', $response->headers());

        $this->changeStoreConfiguration(['stripe' => ['secretKey' => 'sk_test_server']]);
        $this->assertError($this->sendForm($body, 'application/json'), 409, 'checkout.attempt_conflict', false);
        $this->assertCount($requestCount, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testCurrencyChangeBlocksRecoveryAndPreservesTheHostedDirectAction(): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());

        $this->changeStoreConfiguration(['settings' => ['currency' => 'USD']]);
        $changed = $body;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->assertError($this->send($changed), 409, 'checkout.attempt_conflict', false);
        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.attempt_conflict', $checkout->error()?->code());
        $this->assertFalse($checkout->canSubmit());
        $retryData = $checkout->submissionData();
        $this->assertSame($body['attemptToken'], $retryData['attemptToken']);
        $this->assertSame($body['items'], $retryData['items'] ?? null);
        $this->assertSame(1, $this->resolutions);
        $this->assertCount(1, $this->requests);

        $this->changeStoreConfiguration(['settings' => ['currency' => 'EUR']]);
        $retried = $this->sendForm($retryData);
        $this->assertSame(303, $retried->code());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retried->headers()['Location']);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testUnavailableDuplicateReadIsNotAnUncertainMutation(): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->readUnavailable = true;
        $this->assertError($this->send($body), 503, 'checkout.session_unavailable', true);
        $this->assertSame(CheckoutStatus::Open->value, $this->orderData($body)['checkoutStatus']);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
    }

    public function testExpiredRetryPreservesUnresolvedCreation(): void
    {
        // Create the original attempt beyond its 23-hour retry window but within browser retention.
        // Today's HTTP request then exercises expiry without editing immutable persisted timestamps.
        $acceptedAt = new DateTimeImmutable('-23 hours -1 minute');
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
            languageCode: 'en',
            userUuid: null,
            csrf: (string) $this->kirby->csrf(),
            cart: null,
        );
        $browserAttempt = (new BrowserAttemptStore($this->kirby->session()))->issue($browserAttemptContext, 'https://kirby-stripe-checkout.test/en', $acceptedAt);
        $body = [
            'source' => 'direct',
            'attemptToken' => $browserAttempt->token()->value(),
            'items' => [['reference' => 'product', 'quantity' => 2]],
        ];
        $this->uncertain = true;
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutSubmission = $this->resolveDirectSubmission(
            runtimeFactory: $runtimeFactory,
            attemptToken: $browserAttempt->token(),
            acceptedAt: $acceptedAt,
        );

        try {
            $runtimeFactory->checkoutSessionCreator()->submit(
                checkoutSubmission: $checkoutSubmission,
                now: $acceptedAt,
            );
            $this->fail('Expected uncertain creation.');
        } catch (CheckoutSessionException $failure) {
            $this->assertSame('checkout.session_uncertain', $failure->errorCode());
        }

        $before = $this->orderData($body);
        $this->price = '19.00';
        $this->assertError($this->send($body), 409, 'checkout.attempt_retry_expired', false);
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location);
        $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);
        $this->assertError($this->sendForm($checkoutBootstrap->submissionData(), 'application/json'), 409, 'checkout.attempt_retry_expired', false);
        $this->assertSame($before, $this->orderData($body));
        $this->assertCount(1, $this->requests);
    }

    public function testReplayUsesTheSessionOpenedAfterTheFirstOrderRead(): void
    {
        $body = $this->submission();
        $this->assertIsString($body['attemptToken']);
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $acceptedAt = new DateTimeImmutable();

        $this->pauseSessionCreation = true;
        $original = new Fiber(fn(): Response => $this->send($body));
        $original->start();
        $checkoutSubmission = $this->resolveDirectSubmission(
            runtimeFactory: $runtimeFactory,
            attemptToken: new AttemptToken($body['attemptToken']),
            acceptedAt: $acceptedAt,
        );

        // The original Session is saved between resolving the replay and submitting it.
        $this->pauseSessionCreation = false;
        $original->resume();
        $presentation = $runtimeFactory->checkoutSessionCreator()->submit(
            checkoutSubmission: $checkoutSubmission,
            now: $acceptedAt,
        );

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $presentation->redirectUrl());
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
    }

    public function testRetryAtTheDeadlineRetrievesASessionAssociatedAfterTheFirstOrderRead(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);
        $this->assertIsString($body['attemptToken']);
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutAttempt = OrderData::map($this->orderData($body)['checkoutAttempt']);
        $retryUntil = OrderData::date($checkoutAttempt['retryUntil']);
        $checkoutSubmission = $this->resolveDirectSubmission(
            runtimeFactory: $runtimeFactory,
            attemptToken: new AttemptToken($body['attemptToken']),
            acceptedAt: $retryUntil,
        );

        // An earlier retry finishes after this submission has already observed uncertain creation.
        $this->assertSame(200, $this->send($body)->code());
        $presentation = $runtimeFactory->checkoutSessionCreator()->submit(
            checkoutSubmission: $checkoutSubmission,
            now: $retryUntil,
        );

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $presentation->redirectUrl());
        $this->assertSame(['post', 'post', 'get'], array_column($this->requests, 'method'));
    }

    #[DataProvider('checkoutResponsesBySource')]
    public function testExpiredSessionAtCapacityPreservesTheErrorAndBlocksTheForm(
        CheckoutSource $checkoutSource,
        UiMode $uiMode,
        string $accept,
    ): void {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $this->assertSame(201, $this->send($body)->code());
        $this->bindRemainingBrowserAttempts();
        $this->sessionStatus = 'expired';

        $response = $this->sendForm($body, $accept);

        if ($accept === 'application/json') {
            $this->assertError($response, 409, 'checkout.attempt_closed', false);
            $json = $this->body($response);
            $this->assertIsArray($json['error']);
            $this->assertSame('This checkout has expired.', $json['error']['message']);
            $this->assertFalse($json['canSubmit'] ?? null);
            $this->assertArrayNotHasKey('submissionData', $json);
        } else {
            $this->assertSame(303, $response->code());
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
            $checkoutError = $checkoutBootstrap->error();
            $this->assertNotNull($checkoutError);
            $this->assertSame('checkout.attempt_closed', $checkoutError->code());
            $this->assertSame('This checkout has expired.', $checkoutError->message());
            $this->assertFalse($checkoutBootstrap->canSubmit());
            $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);
        }

        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('closedSessionStatuses')]
    public function testJsonOnlyOffersAReplacementForAnExpiredSession(string $sessionStatus): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = $sessionStatus;
        $response = $this->send($body);
        $this->assertError($response, 409, 'checkout.attempt_closed', false);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $json = $this->body($response);
        $this->assertIsArray($json['error']);

        if ($sessionStatus === 'complete') {
            $this->assertSame('This checkout has already been completed.', $json['error']['message']);
            $this->assertArrayNotHasKey('submissionData', $json);
            $this->assertFalse($json['canSubmit']);
            return;
        }

        $this->assertSame('This checkout has expired.', $json['error']['message']);
        $this->createdSessionId = 'cs_test_replacement';
        $this->assertSame(201, $this->send($this->applySubmissionData($body, $response))->code());
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[2]['idempotencyKey']);
    }

    /** @return iterable<string, array{string}> */
    public static function closedSessionStatuses(): iterable
    {
        yield 'completed before webhook' => ['complete'];
        yield 'expired before webhook' => ['expired'];
    }

    #[DataProvider('checkoutSources')]
    public function testHostedCompletionBeforeWebhookCannotStartAReplacement(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'complete';
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('checkout.attempt_closed', $checkoutBootstrap->error()?->code());
        $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);

        $this->assertError($this->sendForm($checkoutBootstrap->submissionData(), 'application/json'), 409, 'checkout.attempt_closed', false);
        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testEditedCartCanStartCheckoutAfterAStoppedHostedSubmission(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'complete';
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);

        (new StripeCheckout($this->kirby))->cart()?->add('product');
        $checkoutBootstrap = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertTrue($checkoutBootstrap->canSubmit());
        $this->createdSessionId = 'cs_test_changed_cart';
        $this->assertSame(201, $this->sendForm($checkoutBootstrap->submissionData(), 'application/json')->code());
    }

    public function testHostedExpiryBeforeWebhookAllowsAReplacement(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'expired';
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertSame('checkout.attempt_closed', $checkoutBootstrap->error()?->code());
        $this->assertNotSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);

        $this->createdSessionId = 'cs_test_replacement';
        $this->assertSame(201, $this->sendForm($checkoutBootstrap->submissionData(), 'application/json')->code());
        $this->assertSame(['post', 'get', 'post'], array_column($this->requests, 'method'));
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('cartTabs')]
    public function testWebhookCompletionClearsTheCartBeforeAnotherTabCanSubmit(UiMode $uiMode, string $languageCode): void
    {
        $this->restart($uiMode);
        $firstBody = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($firstBody)->code());

        // A form in another language has its own Checkout context but still submits the same Cart.
        $this->kirby->setCurrentLanguage($languageCode);
        $secondBody = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        unset($secondBody['csrf']);

        $this->completeCheckout($firstBody);
        $providerRequestCount = count($this->requests);

        $response = $this->send($secondBody, languageCode: $languageCode);
        $this->assertError($response, 409, 'checkout.attempt_closed', false);
        $json = $this->body($response);
        $this->assertFalse($json['canSubmit']);
        $this->assertArrayNotHasKey('submissionData', $json);
        $this->assertCount($providerRequestCount, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());

        // A public cart() read would itself apply deferred completion and hide a missed clear on submission.
        $cartStore = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
        $this->assertSame([], $cartStore->read()->entries());
    }

    /** @return iterable<string, array{UiMode, string}> */
    public static function cartTabs(): iterable
    {
        yield 'same language' => [UiMode::Hosted, 'en'];
        yield 'different language' => [UiMode::Embedded, 'pt'];
    }

    public function testImpersonatedCustomerCannotSubmitASecondFormForACompletedCart(): void
    {
        $this->createCustomer('operator@example.test')->loginPasswordless();
        $customer = $this->createCustomer('buyer@example.test');

        $this->kirby->impersonate($customer->id(), function () use ($customer): void {
            $firstBody = $this->submission(CheckoutSource::Cart);
            $secondBody = (new StripeCheckout($this->kirby))->checkout()->submissionData();
            $this->assertSame(201, $this->send($firstBody)->code());
            $this->assertSame(self::uuidString($customer), $this->orderData($firstBody)['userUuid']);
            $this->completeCheckout($firstBody);
            $providerRequestCount = count($this->requests);

            $response = $this->sendForm($secondBody, 'application/json');

            $this->assertError($response, 409, 'checkout.attempt_closed', false);
            $this->assertCount($providerRequestCount, $this->requests);
            $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        });
    }

    #[DataProvider('uiModes')]
    public function testCompletedCartAlreadyClearedInAnotherTabBlocksTheStaleForm(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $firstBody = $this->submission(CheckoutSource::Cart);
        $secondBody = (new StripeCheckout($this->kirby))->checkout()->submissionData();
        $this->assertSame(201, $this->send($firstBody)->code());
        $this->completeCheckout($firstBody);
        $providerRequestCount = count($this->requests);

        // Reading the Cart applies the deferred clear before the second tab submits.
        $stripeCheckout = new StripeCheckout($this->kirby);
        $this->assertSame(0, $stripeCheckout->cart()?->count());

        $response = $this->sendForm($secondBody, 'application/json');
        $this->assertError($response, 409, 'checkout.attempt_conflict', false);
        $json = $this->body($response);
        $this->assertFalse($json['canSubmit']);
        $this->assertArrayNotHasKey('submissionData', $json);
        $this->assertCount($providerRequestCount, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('completedCartFormAttempts')]
    public function testHostedFormShowsTheCompletedCartErrorWithoutBlockingTheNewCart(int $additionalForms): void
    {
        $firstBody = $this->submission(CheckoutSource::Cart);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $secondBody = $stripeCheckout->checkout()->submissionData();
        $this->assertSame(201, $this->send($firstBody)->code());
        $this->completeCheckout($firstBody);
        $providerRequestCount = count($this->requests);

        $response = $this->sendForm($secondBody);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);

        $stripeCheckout->cart()?->add('product');

        for ($index = 0; $index < $additionalForms; $index++) {
            $stripeCheckout->checkout(CheckoutSource::Direct);
        }

        $checkoutBootstrap = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertSame('checkout.attempt_closed', $checkoutBootstrap->error()?->code());
        $this->assertTrue($checkoutBootstrap->canSubmit());
        $this->assertCount($providerRequestCount, $this->requests);

        $this->createdSessionId = 'cs_test_new_cart';
        $this->assertSame(201, $this->sendForm($checkoutBootstrap->submissionData(), 'application/json')->code());
    }

    /** @return iterable<string, array{int}> */
    public static function completedCartFormAttempts(): iterable
    {
        yield 'second attempt retained' => [0];
        // The completed purchase keeps one of the 100 slots, so the second tab's unused attempt is evicted first.
        yield 'second attempt evicted' => [99];
    }

    #[DataProvider('uiModes')]
    public function testCompletedCartBlocksRetryAfterBindingButBeforeOrderPersistence(UiMode $uiMode): void
    {
        $orderNumber = 'ORD-FIRST';
        $this->restart($uiMode, ['orders' => ['numberFormatter' => static function () use (&$orderNumber): string {
            return $orderNumber;
        }]]);
        $firstBody = $this->submission(CheckoutSource::Cart);
        $secondBody = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        $this->assertSame(201, $this->send($firstBody)->code());

        // Order numbering runs after the second token is bound and before its Order is saved.
        $orderNumber = '';
        $this->assertError($this->sendForm($secondBody, 'application/json'), 422, 'checkout.preparation_failed', false);
        $orderNumber = 'ORD-SECOND';

        $this->completeCheckout($firstBody);
        $providerRequestCount = count($this->requests);
        $response = $this->sendForm($secondBody, 'application/json');
        $this->assertError($response, 409, 'checkout.attempt_closed', false);
        $this->assertFalse($this->body($response)['canSubmit']);
        $this->assertCount($providerRequestCount, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testCreationFailureAllowsANewOrderForTheUnchangedCart(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->providerStatus = 400;
        $response = $this->send($body);
        $this->assertError($response, 502, 'checkout.session_rejected', false);
        $orderData = $this->orderData($body);
        $this->assertSame(CheckoutStatus::CreationFailed->value, $orderData['checkoutStatus']);
        $this->assertIsString($body['attemptToken']);
        $pageUuid = OrderData::pageUuid((new AttemptToken($body['attemptToken']))->orderUuid());
        $store = new OrderPageStore($this->kirby);
        $this->assertFalse($store->deleteManually(
            orderPageUuid: $pageUuid,
            checkedAt: OrderData::date($orderData['createdAt'])->modify('+23 hours 59 minutes 59 seconds'),
        ));
        $this->assertNotNull($store->order($pageUuid));

        $this->providerStatus = null;
        $replacement = $this->applySubmissionData($body, $response);
        $bodyRevision = $body['revision'] ?? null;
        $replacementRevision = $replacement['revision'] ?? null;
        $this->assertIsString($bodyRevision);
        $this->assertSame($bodyRevision, $replacementRevision);
        $this->assertSame(201, $this->send($replacement)->code());
        $this->assertCount(2, $store->orders());
        $this->assertCount(2, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    #[DataProvider('checkoutModesAndSources')]
    public function testConcurrentSubmissionsReuseTheSavedOrderWhenThePriceChanges(UiMode $uiMode, CheckoutSource $checkoutSource): void
    {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $submit = function () use ($body): Response {
            $this->price = '19.00';
            return $this->send($body);
        };
        $createdResponse = null;

        // The first request saw a unit price of €16. The duplicate saves the Order at €19 per item.
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function () use ($submit, &$createdResponse): void {
                $createdResponse = $submit();
            },
        ]]);

        $reusedResponse = $this->send($body);
        $this->assertInstanceOf(Response::class, $createdResponse);
        $this->assertSame(201, $createdResponse->code());
        $this->assertSame(200, $reusedResponse->code());
        $this->assertSame($this->body($createdResponse), $this->body($reusedResponse));
        $this->assertSame('38.00', $this->orderData($body)['subtotal']);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testConcurrentDirectSubmissionsCannotReuseADifferentQuantity(): void
    {
        $body = $this->submission();
        $changed = $body;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $submit = fn(): Response => $this->send($changed);
        $createdResponse = null;

        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function () use ($submit, &$createdResponse): void {
                $createdResponse = $submit();
            },
        ]]);

        $response = $this->send($body);
        $this->assertSame(201, $createdResponse?->code());
        $this->assertError($response, 409, 'checkout.attempt_conflict', false);
        $this->assertSame(['post'], array_column($this->requests, 'method'));
    }

    public function testClosedProviderResultStillRequiresTheSavedSessionIdentity(): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->assertIsArray($this->session);
        $this->session['id'] = 'other-session';
        $this->sessionStatus = 'expired';
        $this->assertError($this->send($body), 502, 'checkout.session_incompatible', false);
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $this->assertSame($body['attemptToken'], $this->checkoutAt($location)->submissionData()['attemptToken']);
        $this->assertSame(CheckoutStatus::Open->value, $this->orderData($body)['checkoutStatus']);
    }

    public function testUnsupportedRepresentationIsRejectedBeforeParsingOrResolving(): void
    {
        $response = $this->send('broken JSON', headers: ['Accept' => 'image/png', 'X-CSRF' => null]);
        $this->assertSame(406, $response->code());
        $this->assertSame('', $response->body());
        $this->assertPrivate($response);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testGetHasAnExplicitPrivateMethodRejection(): void
    {
        $response = $this->send('{}', method: 'GET');
        $this->assertSame(405, $response->code());
        $this->assertSame('POST', $response->headers()['Allow']);
        $this->assertPrivate($response);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
    }

    public function testHostedFormRedirectsDirectlyToStripe(): void
    {
        $body = $this->submission();
        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $response->headers()['Location']);
        $this->assertPrivate($response);
        $this->assertCount(1, $this->requests);
        $this->assertSame(1, $this->resolutions);
        $this->assertNull($this->kirby->session()->data()->get(CheckoutFormFailureStore::KEY));
    }

    public function testJsonRequestCanNegotiateHostedHtml(): void
    {
        $response = $this->send($this->submission(), headers: ['Accept' => 'text/html']);

        $this->assertSame(303, $response->code());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $response->headers()['Location']);
        $this->assertCount(1, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testFormEncodedRequestCanNegotiateEmbeddedJson(): void
    {
        $this->restart(UiMode::Embedded);
        $response = $this->sendForm($this->submission(), 'application/json');
        $body = $this->body($response);

        $this->assertSame(201, $response->code());
        $this->assertTrue($body['ok'] ?? false);
        $this->assertSame([
            'uiMode' => UiMode::Embedded->value,
            'clientSecret' => 'cs_test_browser_secret_private',
        ], $body['data'] ?? null);
        $this->assertCount(1, $this->requests);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHostedFormReturnsSafePreAttemptFailureWithTheEditableAction(): void
    {
        $this->restart(options: ['products' => ['resolver' => static function (): never {
            throw new ProductUnavailableException();
        }]]);
        $body = $this->submission();
        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test', $location);
        $this->assertStringContainsString('_stripe_checkout_form_result=', $location);
        $bootstrap = $this->checkoutAt($location);
        $error = $bootstrap->error();
        $this->assertNotNull($error);
        $this->assertSame('product.unavailable', $error->code());
        $this->assertFalse($error->retryable());
        $this->assertSame($error->toArray(), $bootstrap->toArray()['error']);
        $this->assertSame($body['attemptToken'], $bootstrap->submissionData()['attemptToken']);
        $this->assertArrayNotHasKey('items', $bootstrap->submissionData());
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHostedOrderNumberFailureAllowsAFreshAttemptBeforePersistence(): void
    {
        $this->restart(options: [
            'orders' => ['numberFormatter' => static fn(): string => ''],
            'translations' => ['en' => ['checkout.preparation_failed' => 'We couldn’t prepare your tickets.']],
        ]);
        $body = $this->submission();
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);

        $checkoutError = $checkout->error();
        $this->assertNotNull($checkoutError);
        $this->assertSame('checkout.preparation_failed', $checkoutError->code());
        $this->assertSame('We couldn’t prepare your tickets.', $checkoutError->message());
        $this->assertNotSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(0, $this->requests);
    }

    public function testHostedFormUncertaintyReturnsTheExactAcceptedAction(): void
    {
        $body = $this->submission();
        $body['items'] = [self::SHIRT_ITEM];
        $this->uncertain = true;
        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $bootstrap = $this->checkoutAt($location);
        $error = $bootstrap->error();
        $this->assertNotNull($error);
        $this->assertSame('checkout.session_uncertain', $error->code());
        $this->assertTrue($error->retryable());
        $retryData = $bootstrap->submissionData();
        $this->assertSame($body['attemptToken'], $retryData['attemptToken']);
        $this->assertSame($body['items'], $retryData['items'] ?? null);
        $storedFailures = json_encode($this->kirby->session()->data()->get(CheckoutFormFailureStore::KEY), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('https://checkout.stripe.com', $storedFailures);
        $this->assertStringNotContainsString('cs_test_browser_secret_private', $storedFailures);
        $this->assertStringNotContainsString('private provider details', $storedFailures);
        $retried = $this->sendForm($retryData);
        $this->assertSame(303, $retried->code());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retried->headers()['Location']);
        $this->assertSame($this->requests[0]['parameters'], $this->requests[1]['parameters']);
        $this->assertSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('hostedResponseTypes')]
    public function testHostedFormRecoversTheSavedPurchaseAfterStockRunsOut(string $accept): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $response = $this->sendForm($body, $accept);

        if ($accept === 'application/json') {
            $this->assertError($response, 202, 'checkout.session_uncertain', true);
            $retryData = $body;
        } else {
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $bootstrap = $this->checkoutAt($location);
            $this->assertSame('checkout.session_uncertain', $bootstrap->error()?->code());
            $retryData = $bootstrap->submissionData();
        }

        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => fn(): never => throw new ProductUnavailableException(),
        ]]);
        $retried = $this->sendForm($retryData);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retried->headers()['Location']);
        $this->assertSame(1, $this->resolutions);
        $this->assertSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
        $this->assertSame($this->requests[0]['parameters'], $this->requests[1]['parameters']);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{string}> */
    public static function hostedResponseTypes(): iterable
    {
        yield 'native form' => ['text/html'];
        yield 'JavaScript followed by a native form' => ['application/json'];
    }

    public function testHostedFormStopsAConflictingChangeAndKeepsTheOriginalAttemptAfterARejectedReplay(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $originalLocation = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($originalLocation);
        $retryData = $this->checkoutAt($originalLocation)->submissionData();

        $changed = $retryData;
        $changed['items'] = [['reference' => 'different-product']];
        $location = $this->sendForm($changed)->headers()['Location'];
        $this->assertIsString($location);
        $conflict = $this->checkoutAt($location);
        $this->assertSame('checkout.attempt_conflict', $conflict->error()?->code());
        $this->assertFalse($conflict->canSubmit());
        $this->assertSame($retryData, $conflict->submissionData());

        // The conflict blocks the edit. The original selection can still recover the uncertain Session.
        $reloaded = $this->checkoutAt($originalLocation);
        $this->assertSame($retryData, $reloaded->submissionData());
        $this->providerStatus = 400;
        $location = $this->sendForm($reloaded->submissionData())->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.session_uncertain', $checkout->error()?->code());
        $this->assertFalse($checkout->error()->retryable());
        $this->assertSame($retryData, $checkout->submissionData());

        $this->providerStatus = null;
        $this->assertError($this->sendForm($checkout->submissionData(), 'application/json'), 202, 'checkout.session_uncertain', false);
        $this->assertCount(2, $this->requests);
        $this->assertSame($this->requests[0], $this->requests[1]);
    }

    public function testHostedFormKeepsAChangedDirectSelectionEditableWhenSessionLookupFails(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $retryData = $this->checkoutAt($location)->submissionData();
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($retryData)->headers()['Location']);

        // The shopper goes back to the original form after recovering the two-item Checkout.
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->readUnavailable = true;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location);
        $this->assertSame('checkout.session_unavailable', $checkoutBootstrap->error()?->code());
        $this->assertTrue($checkoutBootstrap->canSubmit());
        $submissionData = $checkoutBootstrap->submissionData();
        $this->assertSame($body['attemptToken'], $submissionData['attemptToken']);
        $this->assertArrayNotHasKey('items', $submissionData);

        $this->readUnavailable = false;
        $this->createdSessionId = 'cs_test_changed';
        $response = $this->sendForm($submissionData + ['items' => $body['items']]);
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_changed', $response->headers()['Location']);
        $this->assertNotNull($this->sessionRequest);
        $this->assertSame(3, A::get($this->sessionRequest, 'line_items.0.quantity'));
    }

    public function testHostedFormGetsAFreshAttemptAfterAnInitialRejection(): void
    {
        $body = $this->submission();
        $this->providerStatus = 400;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.session_rejected', $checkout->error()?->code());
        $this->assertNotSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertArrayNotHasKey('items', $checkout->submissionData());
    }

    #[DataProvider('checkoutSources')]
    public function testHostedCreationFailureAllowsTheNextSubmissionWithoutAnExtraRetry(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        // The fake client's 429 includes Stripe-Should-Retry: false, making this initial failure non-retryable.
        $this->providerStatus = 429;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('checkout.session_unavailable', $checkoutBootstrap->error()?->code());
        $this->assertSame(CheckoutStatus::CreationFailed->value, $this->orderData($body)['checkoutStatus']);
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->providerStatus = null;
        $replacement = $checkoutBootstrap->submissionData();

        if ($checkoutSource === CheckoutSource::Direct) {
            $replacement['items'] = $body['items'];
        }

        $this->assertSame(201, $this->sendForm($replacement, 'application/json')->code());
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    // The fibers can finish out of order, leaving the first request's headers in $_SERVER after send() returns.
    #[BackupGlobals(true)]
    #[DataProvider('overlappingCreations')]
    public function testRejectionCannotReplaceAnOverlappingHostedCheckout(CheckoutSource $checkoutSource, bool $rejectOriginal): void
    {
        $body = $this->submission($checkoutSource);
        $submit = fn(): Response => $this->sendForm($body);
        $original = new Fiber($submit);
        $replay = new Fiber($submit);

        // Hold both POSTs at the Stripe boundary so either rejection can arrive before the successful response.
        $this->pauseSessionCreation = true;
        $original->start();
        $replay->start();
        $this->pauseSessionCreation = false;
        $this->assertSame($this->requests[0], $this->requests[1]);

        $rejected = $rejectOriginal ? $original : $replay;
        $successful = $rejectOriginal ? $replay : $original;
        $this->providerStatus = 429;
        $rejected->resume();
        $rejectedResponse = $rejected->getReturn();
        $this->assertInstanceOf(Response::class, $rejectedResponse);
        $location = $rejectedResponse->headers()['Location'];
        $this->assertIsString($location);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $this->orderData($body)['checkoutStatus']);
        $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);

        $this->providerStatus = null;
        $successful->resume();
        $response = $this->sendForm($checkoutBootstrap->submissionData());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $response->headers()['Location']);
        $this->assertSame(['post', 'post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{CheckoutSource, bool}> */
    public static function overlappingCreations(): iterable
    {
        foreach (CheckoutSource::cases() as $checkoutSource) {
            yield $checkoutSource->value . ' original rejected' => [$checkoutSource, true];
            yield $checkoutSource->value . ' replay rejected' => [$checkoutSource, false];
        }
    }

    #[DataProvider('checkoutResponsesBySource')]
    public function testRejectedLookupRecoversTheOriginalSessionWhenAccessReturns(
        CheckoutSource $checkoutSource,
        UiMode $uiMode,
        string $accept,
    ): void {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $created = $this->send($body);
        $this->assertSame(201, $created->code());

        // A rejected lookup shares the creation error code, but the original Session may still be payable.
        $this->providerStatus = 403;
        $response = $this->sendForm($body, $accept);
        $message = 'We couldn’t continue with checkout.';

        if ($accept === 'application/json') {
            $this->assertError($response, 502, 'checkout.session_rejected', false);
            $json = $this->body($response);
            $this->assertIsArray($json['error']);
            $this->assertSame($message, $json['error']['message']);
            $this->assertFalse($json['canSubmit']);
            $this->assertArrayNotHasKey('submissionData', $json);

            $this->providerStatus = null;
            $retrieved = $this->send($body);
            $this->assertSame(200, $retrieved->code());
            $this->assertSame($this->body($created)['data'], $this->body($retrieved)['data']);
        } else {
            $this->assertSame(303, $response->code());
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
            $this->assertSame('checkout.session_rejected', $checkoutBootstrap->error()?->code());
            $this->assertSame($message, $checkoutBootstrap->error()->message());
            $this->assertFalse($checkoutBootstrap->canSubmit());
            $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);

            $this->providerStatus = null;
            $retrieved = $this->sendForm($checkoutBootstrap->submissionData());
            $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retrieved->headers()['Location']);
        }

        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testConflictingFormCannotBorrowAnotherTabsRetryAfterJsonUncertainty(): void
    {
        $other = $this->submission();
        $this->uncertain = true;
        $this->assertSame(303, $this->sendForm($other)->code());

        $body = $this->submission();
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);

        // The other tab has identical choices but a different attempt token.
        $changed = $body;
        $changed['items'] = [['reference' => 'different-product']];
        $conflict = $this->sendForm($changed);
        $this->assertSame(303, $conflict->code());
        $location = $conflict->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.attempt_conflict', $checkout->error()?->code());
        $this->assertFalse($checkout->canSubmit());
        $this->assertArrayNotHasKey('items', $checkout->submissionData());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);

        // Ignoring the presentation hint still cannot start a second purchase.
        $changed['attemptToken'] = $checkout->submissionData()['attemptToken'];
        $this->assertError($this->send($changed), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(2, $this->requests);
    }

    public function testHostedCartFormUncertaintyRetainsOnlyItsOwnAction(): void
    {
        $firstBody = $this->submission(CheckoutSource::Cart);
        $secondBody = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Cart)->submissionData();
        $this->uncertain = true;
        $this->assertError($this->send($firstBody), 202, 'checkout.session_uncertain', true);

        $this->uncertain = true;
        $response = $this->sendForm($secondBody);
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $bootstrap = $this->checkoutAt($location, CheckoutSource::Cart);
        $retryData = $bootstrap->submissionData();
        $this->assertSame('checkout.session_uncertain', $bootstrap->error()?->code());
        $this->assertSame($secondBody, $retryData);

        $retried = $this->sendForm($retryData);
        $this->assertSame(303, $retried->code());
        $this->assertNotSame($this->requests[0]['idempotencyKey'], $this->requests[1]['idempotencyKey']);
        $this->assertSame($this->requests[1], $this->requests[2]);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $this->orderData($firstBody)['checkoutStatus']);
        $this->assertSame(CheckoutStatus::Open->value, $this->orderData($secondBody)['checkoutStatus']);
    }

    #[DataProvider('unavailableSessionReads')]
    public function testHostedFormUnavailablePresentationKeepsTheExistingAction(?int $providerStatus, bool $retryable): void
    {
        $body = $this->submission();
        $this->assertSame(303, $this->sendForm($body)->code());

        $this->providerStatus = $providerStatus;
        $this->readUnavailable = $providerStatus === null;

        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkoutBootstrap = $this->checkoutAt($location);
        $this->assertSame('checkout.session_unavailable', $checkoutBootstrap->error()?->code());
        $this->assertSame($retryable, $checkoutBootstrap->error()->retryable());
        $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
    }

    /** @return iterable<string, array{?int, bool}> */
    public static function unavailableSessionReads(): iterable
    {
        yield 'connection interrupted' => [null, true];
        // The fake client's 500 response includes Stripe-Should-Retry: false.
        yield 'provider declined a retry' => [500, false];
    }

    #[DataProvider('checkoutSources')]
    public function testHostedFailureOnlyRestoresTheInitiatingForm(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource, formId: 'featured');
        $this->uncertain = true;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);

        $this->setRequest($location);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $otherCheckoutSource = $checkoutSource === CheckoutSource::Cart ? CheckoutSource::Direct : CheckoutSource::Cart;
        $otherForms = [
            $stripeCheckout->checkout($otherCheckoutSource, formId: 'featured'),
            $stripeCheckout->checkout($checkoutSource, formId: 'sidebar'),
            $stripeCheckout->checkout($checkoutSource),
        ];

        foreach ($otherForms as $otherForm) {
            $this->assertNull($otherForm->error());
            $this->assertNotSame($body['attemptToken'], $otherForm->submissionData()['attemptToken']);
            $this->assertArrayNotHasKey('items', $otherForm->submissionData());
        }

        $originalForm = $stripeCheckout->checkout($checkoutSource, formId: 'featured');
        $this->assertSame('checkout.session_uncertain', $originalForm->error()?->code());
        $this->assertFalse($originalForm->isResuming());
        $retryData = $originalForm->submissionData();
        unset($retryData['csrf']);
        $this->assertSame($body, $retryData);
    }

    public function testHostedFormFailuresRemainIndependentAcrossTabs(): void
    {
        $this->restart(options: [
            'settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]],
            'products' => ['resolver' => function (string $reference): Product {
                if ($reference === 'unavailable') {
                    throw new ProductUnavailableException();
                }

                return new Product(
                    reference: $reference,
                    name: 'Product',
                    requiresShipping: true,
                    price: new Price(Money::of('16.00', 'EUR')),
                );
            }],
        ]);
        $shippingBody = $this->submission();
        $shippingBody['items'] = [['reference' => 'physical']];
        $productBody = $this->submission();
        $productBody['items'] = [['reference' => 'unavailable']];
        $shippingResponse = $this->sendForm($shippingBody);
        $productResponse = $this->sendForm($productBody);
        $shippingLocation = $shippingResponse->headers()['Location'];
        $productLocation = $productResponse->headers()['Location'];
        $this->assertIsString($shippingLocation);
        $this->assertIsString($productLocation);
        $this->assertNotSame($shippingLocation, $productLocation);
        $this->assertSame('shipping.country_required', $this->checkoutAt($shippingLocation)->error()?->code());
        $this->assertSame('product.unavailable', $this->checkoutAt($productLocation)->error()?->code());
    }

    public function testFormFailureReferenceIsBoundToItsInitiatingPage(): void
    {
        $this->restart(options: ['products' => ['resolver' => static function (): never {
            throw new ProductUnavailableException();
        }]]);
        $response = $this->sendForm($this->submission());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $query = parse_url($location, PHP_URL_QUERY);
        $this->assertIsString($query);
        $otherPage = 'https://kirby-stripe-checkout.test/another-page?' . $query;
        $this->assertNull($this->checkoutAt($otherPage)->error());
        $this->assertSame('product.unavailable', $this->checkoutAt($location)->error()?->code());
    }

    public function testUnauthorizedFormShowsTheLocalizedErrorAndStoreLinkWithoutSavingAResult(): void
    {
        $this->kirby->setCurrentLanguage('pt');
        $body = $this->submission();
        $body['csrf'] = 'wrong';
        $response = $this->sendForm($body, languageCode: 'pt');
        $this->assertSame(403, $response->code());
        $this->assertSame('text/html', $response->type());
        $this->assertPrivate($response);
        $this->assertArrayNotHasKey('Location', $response->headers());
        $dom = new Dom($response->body());
        $this->assertStringContainsString('Não foi possível verificar a sessão.', $dom->document()->textContent);
        $this->assertCount(1, $dom->query('//a[@href="https://kirby-stripe-checkout.test/pt" and normalize-space()="Voltar à loja"]'));
        $this->assertNull($this->kirby->session()->data()->get(CheckoutFormFailureStore::KEY));
        $this->assertCount(0, $this->requests);
    }

    public function testInvalidDirectQuantityEscapesTheRegionalMessageAndPrefersTheLanguageSpecificLinkLabel(): void
    {
        $this->restart(options: ['translations' => [
            'pt' => ['checkout.returnToStore' => 'Voltar à bilheteira'],
            'pt_PT' => [
                'checkout.returnToStore' => 'Voltar ao catálogo',
                'selection.quantity_invalid' => 'Escolha <strong>um</strong> ou mais bilhetes.',
            ],
        ]]);
        $this->kirby->setCurrentLanguage('pt');
        $body = $this->submission();
        $body['items'] = [['reference' => 'product', 'quantity' => 0]];
        $response = $this->sendForm($body, languageCode: 'pt');

        $this->assertSame(400, $response->code());
        $this->assertArrayNotHasKey('Location', $response->headers());
        $dom = new Dom($response->body());
        $this->assertStringContainsString('Escolha <strong>um</strong> ou mais bilhetes.', $dom->document()->textContent);
        $this->assertCount(1, $dom->query('//a[normalize-space()="Voltar à bilheteira"]'));
        $this->assertCount(0, $this->requests);
    }

    public function testStaleCartFormUsesTheSiteErrorSnippetWithoutRedirecting(): void
    {
        $this->restart(beforeApp: static function (TestWorkspace $workspace): void {
            F::write(
                $workspace->roots()['site'] . '/snippets/stripe-checkout/error.php',
                '<?= esc($error->code()) ?> <?= esc(site()->url()) ?>',
            );
        });
        $body = $this->submission(CheckoutSource::Cart);
        (new StripeCheckout($this->kirby))->cart()?->add('product');
        $response = $this->sendForm($body);

        $this->assertSame(409, $response->code());
        $this->assertArrayNotHasKey('Location', $response->headers());
        $this->assertSame('checkout.attempt_conflict https://kirby-stripe-checkout.test/en', $response->body());
        $this->assertCount(0, $this->requests);
    }

    public function testUnsupportedFormMediaUsesTheNegotiatedHtmlResponse(): void
    {
        $response = $this->send('unsupported', headers: [
            'Accept' => 'text/html',
            'Content-Type' => 'text/plain',
            'X-CSRF' => null,
        ]);
        $this->assertSame(415, $response->code());
        $this->assertStringContainsString('Send JSON or form-encoded data.', $response->body());
        $this->assertPrivate($response);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testEmbeddedHtmlResponseRemainsUnsupported(): void
    {
        $this->restart(UiMode::Embedded);
        $response = $this->sendForm($this->submission());
        $this->assertSame(406, $response->code());
        $this->assertArrayNotHasKey('Location', $response->headers());
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testSecurityFailuresDoNotCreateOrdersOrCallResolvers(): void
    {
        $body = $this->submission();
        $this->assertError($this->send($body, headers: ['X-CSRF' => 'wrong']), 403, 'request.csrf_invalid', false);
        $response = $this->send($body, headers: ['Origin' => 'https://foreign.test']);
        $this->assertError($response, 403, 'request.origin_invalid', false);
        $error = $this->body($response)['error'];
        $this->assertIsArray($error);
        $this->assertSame('Return to the store to start checkout.', $error['message']);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testInvalidBodyAndProtectedCheckoutFieldsDoNotResolveProducts(): void
    {
        $body = $this->submission();
        $this->assertError($this->send('broken JSON'), 400, 'request.invalid_body', false);
        $this->assertError($this->send([...$body, 'amount' => 1]), 400, 'request.invalid_body', false);
        $this->assertError($this->send($body, headers: ['Content-Type' => 'text/plain']), 415, 'request.unsupported_media_type', false);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
    }

    public function testUnavailableProductReturnsAReviewConflictWithoutAcceptingThePurchase(): void
    {
        $this->restart(options: ['products' => ['resolver' => static function (): never {
            throw new ProductUnavailableException();
        }]]);
        $this->assertError($this->send($this->submission()), 409, 'product.unavailable', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testCartCheckoutRejectsAReplacementProductBeforeCreatingAnOrder(): void
    {
        $reference = 'product';
        $this->restart(options: ['products' => ['resolver' => static function () use (&$reference): Product {
            return new Product($reference, 'Shirt', false, new Price(Money::of('16', 'EUR')));
        }]]);
        $body = $this->submission(CheckoutSource::Cart);
        $reference = 'replacement';

        $this->assertError($this->send($body), 409, 'product.unavailable', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testMalformedDirectCountryIsRejectedBeforeAndAfterBinding(): void
    {
        $body = $this->submission();
        // URL-encoded fields can contain bytes that a JSON request cannot represent.
        $body['shippingCountry'] = "P\xFF";
        $this->assertError($this->sendForm($body, 'application/json'), 409, 'shipping.country_invalid', false);
        $this->assertSame(0, $this->resolutions);

        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $this->assertSame('shipping.country_invalid', $this->checkoutAt($location)->error()?->code());
        $this->assertCount(0, $this->requests);

        $body['shippingCountry'] = 'PT';
        $this->assertSame(201, $this->sendForm($body, 'application/json')->code());

        $body['shippingCountry'] = "P\xFF";
        $this->assertError($this->sendForm($body, 'application/json'), 409, 'shipping.country_invalid', false);
        $response = $this->sendForm($body);
        $this->assertSame(303, $response->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $this->assertSame('shipping.country_invalid', $this->checkoutAt($location)->error()?->code());
        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));

        // A correctable field error must not release a fresh action after the original Session completes.
        $this->sessionStatus = 'complete';
        $this->assertError($this->sendForm($body, 'application/json'), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHostedFormCanCorrectShippingWithTheOriginalEditableToken(): void
    {
        $this->restart(options: ['settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]]]);
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical']];
        $corrections = [
            'shipping.country_required' => 'ES',
            'shipping.unavailable' => 'PT',
        ];

        foreach ($corrections as $errorCode => $country) {
            $response = $this->sendForm($body);
            $this->assertSame(303, $response->code());
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $checkout = $this->checkoutAt($location);
            $this->assertSame($errorCode, $checkout->error()?->code());
            $this->assertTrue($checkout->canSubmit());
            $submissionData = $checkout->submissionData();
            $this->assertSame($body['attemptToken'], $submissionData['attemptToken']);
            $this->assertArrayNotHasKey('items', $submissionData);
            $body = $submissionData + [
                'items' => $body['items'],
                'shippingCountry' => $country,
            ];
        }

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($body)->headers()['Location']);
        $this->assertSame(['post'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('uiModes')]
    public function testDirectCheckoutCanCorrectShippingBeforeTheAttemptIsBound(UiMode $uiMode): void
    {
        $this->restart($uiMode, options: ['settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]]]);
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical']];
        $quotedCountries = [];
        $this->kirby->extend(['hooks' => [
            ShippingQuotePipeline::FILTER => function (ShippingQuote $quote, ShippingContext $shipping) use (&$quotedCountries): ShippingQuote {
                $quotedCountries[] = $shipping->shippingCountry();
                return $quote;
            },
        ]]);

        $response = $this->send($body);
        $this->assertError($response, 409, 'shipping.country_required', false);
        $json = $this->body($response);
        $this->assertArrayNotHasKey('canSubmit', $json);
        $this->assertArrayNotHasKey('submissionData', $json);
        $body['shippingCountry'] = 'ES';
        $response = $this->send($body);
        $this->assertError($response, 409, 'shipping.unavailable', false);
        $this->assertArrayNotHasKey('submissionData', $this->body($response));
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame([], array_column($this->requests, 'method'));

        $body['shippingCountry'] = 'PT';
        $this->assertSame(201, $this->send($body)->code());
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $parameters = $this->requests[0]['parameters'];
        $this->assertSame(['allowed_countries' => ['PT']], $parameters['shipping_address_collection']);
        $this->assertSame(490, A::get($parameters, 'shipping_options.0.shipping_rate_data.fixed_amount.amount'));
        $this->assertSame(['shr_browser_standard'], $this->orderData($body)['stripeShippingRateIds']);

        $this->assertSame(200, $this->send($body)->code());
        $this->assertSame([null, 'ES', 'PT'], $quotedCountries);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
    }

    #[DataProvider('concurrentShippingOutcomes')]
    public function testLateShippingFailurePreservesTheWinningDirectPurchase(bool $uncertain): void
    {
        $numberCalls = 0;
        $this->restart(options: [
            'settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]],
            'orders' => ['numberFormatter' => static function () use (&$numberCalls): string {
                $numberCalls++;
                return 'ORD-EXAMPLE';
            }],
        ]);
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical', 'quantity' => 2]];
        $body['shippingCountry'] = 'PT';
        $this->uncertain = $uncertain;
        $submit = fn(): Response => $this->send($body);
        $winner = null;
        // Kirby skips this hook for the nested submission while the first quote is still running.
        $this->kirby->extend(['hooks' => [
            ShippingQuotePipeline::FILTER => function () use ($submit, &$winner): ShippingQuote {
                $winner = $submit();
                return ShippingQuote::unavailable();
            },
        ]]);

        $response = $this->sendForm($body);
        $this->assertSame($uncertain ? 202 : 201, $winner?->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location);
        $this->assertSame('shipping.unavailable', $checkout->error()?->code());
        $retry = $checkout->submissionData();
        $this->assertSame($body['attemptToken'], $retry['attemptToken']);
        $this->assertSame($body['items'], $retry['items'] ?? null);
        $this->assertSame('PT', $retry['shippingCountry'] ?? null);
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($retry)->headers()['Location']);
        $this->assertSame(['post', $uncertain ? 'post' : 'get'], array_column($this->requests, 'method'));

        if ($uncertain) {
            $this->assertSame($this->requests[0], $this->requests[1]);
        }

        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame(1, $numberCalls);
        $this->assertSame(1, $this->customizations);
    }

    /** @return iterable<string, array{bool}> */
    public static function concurrentShippingOutcomes(): iterable
    {
        yield 'open Session' => [false];
        yield 'uncertain creation' => [true];
    }

    public function testCartCountryChangedDuringShippingRequiresAFreshSubmission(): void
    {
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('physical')->updateShippingCountry('PT');
        $body = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        $session = $this->kirby->session();
        $originalCart = (new KirbySessionCartStore($session, static fn(): string => 'cart'))->read();
        $this->kirby->extend(['hooks' => [
            ShippingQuotePipeline::FILTER => function (ShippingContext $shipping) use ($cart): ShippingQuote {
                if ($shipping->shippingCountry() === 'PT') {
                    $cart->updateShippingCountry('ES');
                }

                return ShippingQuote::available([new ShippingOption('standard', 'Standard', Money::of('5', 'EUR'))]);
            },
        ]]);

        $response = $this->sendForm($body, 'application/json');
        $this->assertError($response, 409, 'checkout.attempt_conflict', false);
        $this->assertFalse($this->body($response)['canSubmit']);
        $this->assertSame([], (new BrowserAttemptStore($session))->acceptedOrderPageUuidsForCart($originalCart, new DateTimeImmutable()));
        $this->assertSame([], array_column($this->requests, 'method'));
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());

        $fresh = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        $this->assertNotSame($body['revision'] ?? null, $fresh['revision'] ?? null);
        $this->assertSame(201, $this->sendForm($fresh, 'application/json')->code());
        $this->assertSame(['allowed_countries' => ['ES']], $this->requests[0]['parameters']['shipping_address_collection']);
    }

    public function testShippingCallbacksRunOutsideOrderWriteLocks(): void
    {
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical']];
        $body['shippingCountry'] = 'PT';
        $this->assertIsString($body['attemptToken']);
        $orderUuid = (new AttemptToken($body['attemptToken']))->orderUuid();
        $kirby = $this->kirby;
        $this->kirby->extend(['hooks' => [
            ShippingQuotePipeline::FILTER => function () use ($kirby, $orderUuid): ShippingQuote {
                // Reentrant acquisition fails if either Order lock covers the shipping callback.
                OrderWriteLock::run($kirby, 'checkout-attempt:' . $orderUuid, static fn(): bool => true);
                OrderWriteLock::run($kirby, OrderSchema::ORDERS_PAGE_ID . '/' . $orderUuid, static fn(): bool => true);
                return ShippingQuote::available([new ShippingOption('standard', 'Standard', Money::of('5', 'EUR'))]);
            },
        ]]);

        $this->assertSame(201, $this->send($body)->code());
    }

    public function testCorrectingTheCartCountryRequiresTheNewRevision(): void
    {
        $this->restart(options: ['settings' => ['shippingZones' => [self::PORTUGAL_SHIPPING_ZONE]]]);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('physical');
        $body = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($body['csrf']);
        $this->assertError($this->send($body), 409, 'shipping.country_required', false);

        $cart->updateShippingCountry('PT');
        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertSame([], array_column($this->requests, 'method'));
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());

        $updated = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        unset($updated['csrf']);
        $this->assertSame(201, $this->send($updated)->code());
        $this->assertSame(['allowed_countries' => ['PT']], $this->requests[0]['parameters']['shipping_address_collection']);
    }

    public function testShippingResolverFailureIsReportedAsACheckoutPreparationFailure(): void
    {
        $this->restart(options: ['shipping' => [
            'resolver' => static fn(): never => throw new RuntimeException('private shipping details'),
        ]]);
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical']];
        $body['shippingCountry'] = 'PT';

        $this->assertError($this->send($body), 422, 'checkout.preparation_failed', false);
        $this->assertCount(0, $this->requests);
    }

    public function testCustomUnavailableShippingReasonRemainsASafeReviewConflict(): void
    {
        $this->restart(options: ['shipping' => ['resolver' => static fn(): ShippingQuote => ShippingQuote::unavailable('shipping.private_custom_reason')]]);
        $body = $this->submission();
        $body['items'] = [['reference' => 'physical']];
        $body['shippingCountry'] = 'PT';
        $this->assertError($this->send($body), 409, 'shipping.unavailable', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testForeignBrowserCannotUseTheIssuedTokenWithItsOwnValidCsrf(): void
    {
        $body = $this->submission();
        $this->restart();
        $this->assertError($this->send($body), 409, 'checkout.attempt_token_invalid', false);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
    }

    public function testChangedCartCannotRetargetAnAcceptedAction(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        (new StripeCheckout($this->kirby))->cart()?->add('product');
        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(1, $this->requests);
    }

    public function testLocalizedRouteAndTranslatedErrorsRetainTheIssuedLanguage(): void
    {
        $this->kirby->setCurrentLanguage('pt');
        $body = $this->submission();
        $failure = $this->send($body, headers: ['X-CSRF' => 'wrong'], languageCode: 'pt');
        $this->assertError($failure, 403, 'request.csrf_invalid', false);
        $error = $this->body($failure)['error'];
        $this->assertIsArray($error);
        $this->assertSame('Não foi possível verificar a sessão. Volte à loja e reveja a compra.', $error['message']);
        $response = $this->send($body, languageCode: 'pt');
        $this->assertSame(201, $response->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->assertStringContainsString('/pt/stripe-checkout/success?', $parameters['success_url']);
        $this->assertStringContainsString('{CHECKOUT_SESSION_ID}', $parameters['success_url']);
        $this->assertSame('pt', $this->orderData($body)['languageCode']);
    }

    public function testHostedCancellationReturnsOneAvailableResultWithoutChangingTheOrderOrCart(): void
    {
        $destinationUrl = 'https://kirby-stripe-checkout.test/en/Cancelled/?tag=B&tags%5B0%5D=a&tags%5B1%5D=b&encoded=~';
        $this->restart(options: ['settings' => [
            'cancelDestination' => 'https://Kirby-Stripe-Checkout.test/en/Cancelled/?tag=a&tag=B&tags[]=a&tags[]=b&encoded=%7E',
        ]]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $before = $this->orderData($body);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cartRevision = $cart->revision();
        $this->assertSame(1, $cart->count());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['cancel_url']);

        $cancelled = $this->sendNavigation($parameters['cancel_url']);
        $this->assertSame(303, $cancelled->code());
        $this->assertNavigationPrivate($cancelled);
        $location = $cancelled->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith($destinationUrl . '&', $location);
        $this->assertStringContainsString('_stripe_checkout_result=', $location);
        $this->assertCount(1, $this->requests);
        $this->assertSame($before, $this->orderData($body));
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($cartRevision, $cart->revision());
        $this->assertSame(1, $cart->count());

        $requestUrl = $this->destinationRequestUrl($location, 'https://kirby-stripe-checkout.test');
        $otherDestinations = [
            str_replace('kirby-stripe-checkout.test', 'other.test', $requestUrl),
            str_replace('.test/', '.test:8443/', $requestUrl),
            str_replace('/Cancelled', '/cancelled', $requestUrl),
            str_replace('tag=B', 'tag=b', $requestUrl),
        ];

        foreach ($otherDestinations as $otherDestination) {
            $this->setRequest($otherDestination);
            $this->assertNull((new StripeCheckout($this->kirby))->checkoutResult());
        }

        $this->setRequest($requestUrl);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $result = $stripeCheckout->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame($requestUrl, $this->kirby->request()->url()->toString());
        $this->assertSame($result, $stripeCheckout->checkoutResult());
        $this->assertSame(CheckoutResultReason::HostedCancel, $result->reason());
        $this->assertTrue($result->isAvailable());
        $this->assertNull($result->resumableCheckoutSource());
        $this->assertSame(CheckoutStatus::Open, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Unpaid, $result->paymentStatus());
        $this->assertNotNull($result->order());
        $this->assertNull((new StripeCheckout($this->kirby))->checkoutResult());
    }

    #[DataProvider('uiModes')]
    public function testAdaptivePricingKeepsOrderAndPaymentAmountsInTheStoreCurrency(UiMode $uiMode): void
    {
        $this->restart($uiMode);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->assertArrayNotHasKey('adaptive_pricing', $this->requests[0]['parameters']);

        $this->session['adaptive_pricing'] = ['enabled' => true];
        $this->session['presentment_details'] = [
            'presentment_amount' => 3763,
            'presentment_currency' => 'cad',
        ];
        $this->completeCheckout($body);

        $data = $this->orderData($body);
        $this->assertSame(PaymentStatus::Paid->value, $data['paymentStatus']);
        $this->assertSame('EUR', $data['currency']);
        $this->assertSame('32.00', $data['total']);
        $this->assertIsArray($data['payment']);
        $this->assertSame('EUR', $data['payment']['currency']);
        $this->assertSame('32.00', $data['payment']['amountReceived']);
    }

    #[DataProvider('providerReturnModes')]
    public function testAuthoritativeCompletedReturnRedirectsToSuccessAndClearsTheOriginatingCart(
        UiMode $uiMode,
        string $requestUrlKey,
        CheckoutResultReason $reason,
    ): void {
        $this->restart($uiMode, ['settings' => ['successDestination' => '/completed?from=checkout']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters[$requestUrlKey]);
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters[$requestUrlKey]));
        $this->assertSame(303, $returned->code());
        $this->assertNavigationPrivate($returned);
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/completed?from=checkout&', $location);
        $this->assertStringContainsString('_stripe_checkout_result=', $location);
        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));
        $data = $this->orderData($body);
        $this->assertSame(CheckoutStatus::Complete->value, $data['checkoutStatus']);
        $this->assertSame(PaymentStatus::Paid->value, $data['paymentStatus']);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertNotSame($originalRevision, $cart->revision());
        $this->assertSame(0, $cart->count());

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame($reason, $result->reason());
        $this->assertTrue($result->isAvailable());
        $this->assertSame(CheckoutStatus::Complete, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Paid, $result->paymentStatus());
        $this->assertNull($result->resumableCheckoutSource());
    }

    /** @return iterable<string, array{UiMode, string, CheckoutResultReason}> */
    public static function providerReturnModes(): iterable
    {
        yield 'hosted success' => [UiMode::Hosted, 'success_url', CheckoutResultReason::HostedSuccess];
        yield 'embedded completion' => [UiMode::Embedded, 'return_url', CheckoutResultReason::EmbeddedReturn];
    }

    #[DataProvider('providerReturnModes')]
    public function testReturnUsesConfirmedPaymentEvenWhenStripeIsUnavailable(
        UiMode $uiMode,
        string $requestUrlKey,
        CheckoutResultReason $reason,
    ): void {
        $this->restart($uiMode, ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $returnUrl = $this->requests[0]['parameters'][$requestUrlKey];
        $this->assertIsString($returnUrl);
        $this->completeCheckout($body);
        $providerRequestCount = count($this->requests);
        $this->readUnavailable = true;

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', $this->createdSessionId, $returnUrl));
        $this->assertCount($providerRequestCount, $this->requests);
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/completed?', $location);

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame($reason, $result->reason());
        $this->assertSame(CheckoutStatus::Complete, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Paid, $result->paymentStatus());
        $this->assertNull($result->resumableCheckoutSource());
    }

    public function testWebhookOnlyCompletionClearsTheExactCartOnItsNextReadWithoutAProviderRequest(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
        $providerRequestCount = count($this->requests);

        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertNotSame($originalRevision, $cart->revision());
        $this->assertSame(0, $cart->count());
        $this->assertCount($providerRequestCount, $this->requests);
    }

    public function testAddingAfterLoginDoesNotMergeItemsFromTheCustomersCompletedCheckout(): void
    {
        $customer = $this->createCustomer('buyer@example.test');
        $customer->loginPasswordless();
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->completeCheckout($body);
        $customer->logout();

        $this->setRequest('https://kirby-stripe-checkout.test/en/shop');
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame(2, $cart->totalQuantity());

        $customer->loginPasswordless();
        $cart->add('product');
        $this->assertSame(1, $cart->totalQuantity());
    }

    public function testAddingAfterImpersonationClearsTheCustomersCompletedCart(): void
    {
        $this->createCustomer('buyer@example.test')->loginPasswordless();
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->completeCheckout($body);

        $this->setRequest('https://kirby-stripe-checkout.test/en/shop');
        $this->kirby->impersonate('kirby');
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame(2, $cart->totalQuantity());
        $this->kirby->impersonate(null);

        $cart->add('product');
        $this->assertSame(1, $cart->totalQuantity());
    }

    public function testCheckoutAfterImpersonationPreservesTheDisplayedCartRevision(): void
    {
        $this->createCustomer('buyer@example.test')->loginPasswordless();
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());

        $this->setRequest('https://kirby-stripe-checkout.test/en/shop');
        $stripeCheckout = new StripeCheckout($this->kirby);
        $this->kirby->impersonate('kirby');
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $this->assertSame(2, $cart->totalQuantity());
        $displayedRevision = $cart->revision();
        $this->kirby->impersonate(null);
        $otherCart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($otherCart);

        $this->completeCheckout($body);
        $otherCart->add('product', 2);
        $this->assertSame(4, $otherCart->totalQuantity());

        $submissionData = $stripeCheckout->checkout()->submissionData();
        $this->assertSame($displayedRevision, $submissionData['revision'] ?? null);

        try {
            $cart->clear();
            $this->fail('Expected a revision conflict.');
        } catch (CartException $error) {
            $this->assertSame('cart.revision_conflict', $error->errorCode());
        }

        $this->assertSame($otherCart->revision(), $cart->revision());
        $this->assertSame(4, (new StripeCheckout($this->kirby))->cart()?->totalQuantity());
        $this->assertError($this->sendForm($submissionData, 'application/json'), 409, 'checkout.attempt_conflict', false);
    }

    public function testImpersonatedCustomerStartsANewPurchaseWithoutTheCompletedItems(): void
    {
        $this->createCustomer('operator@example.test')->loginPasswordless();
        $customer = $this->createCustomer('buyer@example.test');

        $this->kirby->impersonate($customer->id(), function (): void {
            $body = $this->submission(CheckoutSource::Cart);
            $this->assertSame(201, $this->send($body)->code());
            $this->completeCheckout($body);

            $this->setRequest('https://kirby-stripe-checkout.test/en/shop');
            $stripeCheckout = new StripeCheckout($this->kirby);
            $stripeCheckout->cart()?->add('product');
            $submissionData = $stripeCheckout->checkout()->submissionData();

            $this->createdSessionId = 'cs_test_next_purchase';
            $this->assertSame(201, $this->sendForm($submissionData, 'application/json')->code());
            $this->assertSame('16.00', $this->orderData($submissionData)['subtotal']);
        });
    }

    public function testWebhookOnlyCompletionPreservesACartChangedAfterCheckoutStarted(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $changedRevision = $cart->revision();
        $changedBody = (new StripeCheckout($this->kirby))->checkout()->submissionData();
        unset($changedBody['csrf']);

        $this->completeCheckout($body);
        $this->createdSessionId = 'cs_test_edited';
        $this->assertSame(201, $this->send($changedBody)->code());

        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($changedRevision, $cart->revision());
        $this->assertSame(3, $cart->totalQuantity());
        $this->assertSame('cs_test_edited', $this->orderData($changedBody)['stripeCheckoutSessionId']);
    }

    public function testCartCheckoutBootstrapAppliesDeferredWebhookCompletionBeforeIssuingANewAction(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
        $providerRequestCount = count($this->requests);

        $submissionData = (new StripeCheckout($this->kirby))->checkout()->submissionData();
        $this->assertArrayHasKey('revision', $body);
        $this->assertArrayHasKey('revision', $submissionData);
        $this->assertNotSame($body['revision'], $submissionData['revision']);
        $this->assertCount($providerRequestCount, $this->requests);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame(0, $cart->count());
    }

    public function testCartMutationAfterWebhookOnlyCompletionStartsFromTheClearedCart(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
        $providerRequestCount = count($this->requests);

        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $this->assertSame(1, $cart->totalQuantity());
        $this->assertCount($providerRequestCount, $this->requests);
    }

    public function testWebhookOnlyDirectCompletionDoesNotClearTheCurrentCart(): void
    {
        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $cartRevision = $cart->revision();
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
        $providerRequestCount = count($this->requests);

        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($cartRevision, $cart->revision());
        $this->assertSame(1, $cart->totalQuantity());
        $this->assertCount($providerRequestCount, $this->requests);
    }

    public function testEmbeddedOpenReturnUsesItsReturnDestinationWithoutClearingTheCart(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue?from=checkout']]);
        $this->kirby->setCurrentLanguage('pt');
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body, languageCode: 'pt')->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['return_url']);

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['return_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/pt/continue?from=checkout&', $location);
        $this->assertSame(CheckoutStatus::Open->value, $this->orderData($body)['checkoutStatus']);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($originalRevision, $cart->revision());
        $this->assertSame(1, $cart->count());

        $this->setRequest($this->destinationRequestUrl($location, 'https://Kirby-Stripe-Checkout.test'));
        $stripeCheckout = new StripeCheckout($this->kirby);
        $directSubmissionData = $stripeCheckout->checkout(CheckoutSource::Direct)->submissionData();
        $this->assertNotSame($body['attemptToken'], $directSubmissionData['attemptToken']);
        $this->assertArrayNotHasKey('revision', $directSubmissionData);

        $result = $stripeCheckout->checkoutResult();
        $this->assertNotNull($result);
        $this->assertTrue($result->isAvailable());
        $checkoutSource = $result->resumableCheckoutSource();
        $this->assertInstanceOf(CheckoutSource::class, $checkoutSource);
        $this->assertSame(CheckoutSource::Cart, $checkoutSource);
        $this->assertSame(CheckoutStatus::Open, $result->checkoutStatus());
        $resumeData = $stripeCheckout->checkout($checkoutSource)->submissionData();
        $this->assertArrayHasKey('revision', $body);
        $this->assertArrayHasKey('revision', $resumeData);
        $this->assertSame($body['attemptToken'], $resumeData['attemptToken']);
        $this->assertSame($body['revision'], $resumeData['revision']);
        unset($resumeData['csrf']);
        $resumed = $this->send($resumeData, languageCode: 'pt');
        $this->assertSame(200, $resumed->code());
        $this->assertSame(['post', 'get', 'get', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    public function testEmbeddedOpenReturnStillRedirectsWhenTheBrowserSessionFailsAfterStripeRetrieval(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue?from=checkout']]);
        $this->assertSame(201, $this->send($this->submission())->code());
        $returnUrl = $this->requests[0]['parameters']['return_url'];
        $this->assertIsString($returnUrl);

        $returned = $this->withUnavailableSession(
            fn() => $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', $this->createdSessionId, $returnUrl)),
            afterStripeRead: true,
        );

        $this->assertSame(303, $returned->code());
        $this->assertSame('https://kirby-stripe-checkout.test/en/continue?from=checkout', $returned->headers()['Location'] ?? null);
        $this->assertSame(['post', 'get', 'get'], array_column($this->requests, 'method'));
    }

    public function testEmbeddedReturnExposesNoOrderFactsIfTheOrderBecomesInvalidAfterRedirect(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();

        $orderPage = (new OrderPageStore($this->kirby))->orders()->first() ?? $this->fail('Missing Order.');
        $orderPage->version('latest')->update(['subtotal' => 'incorrect'], 'default');

        $checkoutResult = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($checkoutResult);
        $this->assertNull($checkoutResult->order());
        $this->assertNull($checkoutResult->resumableCheckoutSource());
        $this->assertNull($checkoutResult->checkoutStatus());
        $this->assertNull($checkoutResult->paymentStatus());
    }

    public function testTemporaryImpersonationPreservesTheCustomersEmbeddedReturn(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();

        $stripeCheckout = new StripeCheckout($this->kirby);
        // Impersonation must leave both the unread session reference and the customer's memoized result intact.
        $this->assertNull($this->kirby->impersonate('kirby', $stripeCheckout->checkoutResult(...)));
        $checkoutResult = $stripeCheckout->checkoutResult();
        $this->assertNotNull($checkoutResult?->order());

        $this->assertNull($this->kirby->impersonate('kirby', $stripeCheckout->checkoutResult(...)));
        $this->assertSame($checkoutResult, $stripeCheckout->checkoutResult());
        $this->assertSame($body['attemptToken'], $stripeCheckout->checkout()->submissionData()['attemptToken']);
    }

    #[DataProvider('checkoutCustomerChanges')]
    public function testEmbeddedReturnIsPrivateAfterTheCustomerChangesInTheSameRequest(?string $initialEmail, ?string $nextEmail): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);

        if ($initialEmail !== null) {
            $this->createCustomer($initialEmail)->loginPasswordless();
        }

        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();

        $stripeCheckout = new StripeCheckout($this->kirby);
        $checkoutResult = $stripeCheckout->checkoutResult();
        $this->assertNotNull($checkoutResult?->order());
        $this->assertSame($body['attemptToken'], $stripeCheckout->checkout()->submissionData()['attemptToken']);

        if ($nextEmail === null) {
            $this->kirby->auth()->logout();
        } else {
            $this->createCustomer($nextEmail)->loginPasswordless();
        }

        $this->assertNull($stripeCheckout->checkoutResult());
        $checkoutBootstrap = $stripeCheckout->checkout();
        $this->assertFalse($checkoutBootstrap->isResuming());
        $submissionData = $checkoutBootstrap->submissionData();
        $this->assertArrayHasKey('revision', $submissionData);
        $this->assertSame($body['revision'], $submissionData['revision']);
        $this->assertNotSame($body['attemptToken'], $submissionData['attemptToken']);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function checkoutCustomerChanges(): iterable
    {
        yield 'login' => [null, 'first@example.test'];
        yield 'logout' => ['first@example.test', null];
        yield 'switch accounts' => ['first@example.test', 'second@example.test'];
        yield 'guest CSRF rotation' => [null, null];
    }

    public function testEmbeddedOpenReturnRejectsResumeAfterTheCartChanges(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(CheckoutSource::Cart, formId: 'sidebar');
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['return_url']);
        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['return_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);

        $this->setRequest($location);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $result = $stripeCheckout->checkoutResult();
        $this->assertSame(CheckoutSource::Cart, $result?->resumableCheckoutSource());
        $this->assertFalse($stripeCheckout->checkout(CheckoutSource::Cart, formId: 'summary')->isResuming());

        try {
            $stripeCheckout->checkout(CheckoutSource::Cart, formId: 'sidebar');
            $this->fail('A changed Cart must not resume an accepted Checkout attempt.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::ATTEMPT_CONFLICT, $error->errorCode());
        }

        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(1, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    #[DataProvider('replaceableSessionStatuses')]
    public function testEmbeddedReturnResumesTheChangedSelectionWithItsOwnToken(string $originalSessionStatus): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(formId: 'featured');
        $this->assertSame(201, $this->send($body)->code());

        $this->sessionStatus = $originalSessionStatus;
        $body['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->createdSessionId = 'cs_test_changed';
        $this->assertSame(201, $this->send($body)->code());
        $returnUrl = $this->requests[2]['parameters']['return_url'];
        $this->assertIsString($returnUrl);
        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', $this->createdSessionId, $returnUrl));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);

        $this->setRequest($location);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $otherForm = $stripeCheckout->checkout(CheckoutSource::Direct, formId: 'sidebar');
        $this->assertFalse($otherForm->isResuming());
        $this->assertArrayNotHasKey('items', $otherForm->submissionData());
        $this->assertFalse($stripeCheckout->checkout(CheckoutSource::Direct)->isResuming());

        $result = $stripeCheckout->checkoutResult();
        $this->assertSame(CheckoutSource::Direct, $result?->resumableCheckoutSource());
        $this->assertSame('featured', $result->resumableFormId());
        $originalForm = $stripeCheckout->checkout(CheckoutSource::Direct, formId: $result->resumableFormId());
        $this->assertTrue($originalForm->isResuming());
        $this->assertTrue($originalForm->toArray()['isResuming']);
        $resumeData = $originalForm->submissionData();
        $this->assertNotSame($body['attemptToken'], $resumeData['attemptToken']);
        $this->assertSame($body['items'], $resumeData['items'] ?? null);

        // A new page request no longer has the one-use return, even with the same form ID.
        $reloaded = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct, formId: 'featured');
        $this->assertFalse($reloaded->isResuming());
        $this->assertArrayNotHasKey('items', $reloaded->submissionData());

        unset($resumeData['csrf']);
        $this->assertSame(200, $this->send($resumeData)->code());
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(2, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    /** @return iterable<string, array{string}> */
    public static function replaceableSessionStatuses(): iterable
    {
        yield 'original Session still open' => ['open'];
        yield 'original Session expired' => ['expired'];
    }

    public function testEmbeddedOpenReturnReissuesTheAcceptedDirectInput(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $body = $this->submission();
        $body['items'] = [self::SHIRT_ITEM];
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();

        /** @phpstan-ignore-next-line method.notFound */
        $stripeCheckout = $this->kirby->site()->stripeCheckout();
        $this->assertInstanceOf(StripeCheckout::class, $stripeCheckout);
        $cartSubmissionData = $stripeCheckout->checkout(CheckoutSource::Cart)->submissionData();
        $this->assertNotSame($body['attemptToken'], $cartSubmissionData['attemptToken']);
        $this->assertSame($cart->revision(), $cartSubmissionData['revision'] ?? null);
        $this->assertArrayNotHasKey('items', $cartSubmissionData);

        $checkoutResult = $stripeCheckout->checkoutResult();
        $checkoutSource = $checkoutResult?->resumableCheckoutSource();
        $this->assertInstanceOf(CheckoutSource::class, $checkoutSource);
        $this->assertSame(CheckoutSource::Direct, $checkoutSource);
        /** @phpstan-ignore-next-line method.notFound */
        $reusedStripeCheckout = $this->kirby->site()->stripeCheckout();
        $this->assertSame($stripeCheckout, $reusedStripeCheckout);
        $resumeData = $reusedStripeCheckout->checkout($checkoutSource)->submissionData();
        $this->assertSame($body['attemptToken'], $resumeData['attemptToken']);
        $this->assertSame($body['items'], $resumeData['items'] ?? null);
        unset($resumeData['csrf']);
        $this->price = '19.00';
        $this->assertSame(200, $this->send($resumeData)->code());
        $this->assertSame(1, $this->resolutions);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertCount(1, array_filter($this->requests, static fn(array $request): bool => $request['method'] === 'post'));
    }

    public function testCompletedHostedReturnKeepsPendingPaymentDistinctFromCheckoutCompletion(): void
    {
        $this->restart(options: ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->sessionStatus = 'complete';
        $this->paymentIntentStatus = 'processing';
        $this->paymentNextAction = [
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => [
                'reference' => '123456789',
            ],
        ];

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['success_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/completed?', $location);
        $data = $this->orderData($body);
        $this->assertSame(CheckoutStatus::Complete->value, $data['checkoutStatus']);
        $this->assertSame(PaymentStatus::Pending->value, $data['paymentStatus']);

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(CheckoutStatus::Complete, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Pending, $result->paymentStatus());
        $payment = $result->payment();
        $this->assertNotNull($payment);
        $this->assertSame('pi_browser', $payment->stripePaymentIntentId());
        $nextAction = $payment->nextAction();
        $this->assertNotNull($nextAction);
        $this->assertSame('multibanco_display_details', $nextAction->type());
        $this->assertSame('123456789', $nextAction->details()['reference']);
    }

    public function testReturnResultDropsItsObservedActionAfterThePaymentBecomesTerminal(): void
    {
        $this->restart(options: ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->sessionStatus = 'complete';
        $this->paymentIntentStatus = 'processing';
        $this->paymentNextAction = [
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => [
                'reference' => '123456789',
            ],
        ];

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['success_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        $this->paymentNextAction = null;
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(PaymentStatus::Paid, $result->paymentStatus());
        $payment = $result->payment();
        $this->assertNotNull($payment);
        $this->assertSame('pi_browser', $payment->stripePaymentIntentId());
        $this->assertNull($payment->nextAction());
    }

    public function testExpiredEmbeddedReturnUsesItsReturnDestinationAndPreservesTheCart(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['return_url']);
        $this->sessionStatus = 'expired';

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['return_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/continue?', $location);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($originalRevision, $cart->revision());
        $this->assertSame(1, $cart->count());

        $this->setRequest($location);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $result = $stripeCheckout->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(CheckoutStatus::Expired, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Unpaid, $result->paymentStatus());
        $this->assertNull($result->resumableCheckoutSource());
        $fresh = $stripeCheckout->checkout()->submissionData();
        $this->assertNotSame($body['attemptToken'], $fresh['attemptToken']);

        $this->createdSessionId = 'cs_test_after_expiry';
        $this->assertSame(201, $this->sendForm($fresh, 'application/json')->code());
        $this->assertSame('cs_test_after_expiry', $this->orderData($fresh)['stripeCheckoutSessionId']);
    }

    public function testExpiredEmbeddedReturnDoesNotExposeAnObservedPaymentAction(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['return_url']);
        $this->sessionStatus = 'expired';
        $this->paymentIntentStatus = 'requires_action';
        $this->paymentNextAction = [
            'type' => 'multibanco_display_details',
            'multibanco_display_details' => [
                'reference' => '123456789',
            ],
        ];

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['return_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(CheckoutStatus::Expired, $result->checkoutStatus());
        $this->assertSame(PaymentStatus::Unpaid, $result->paymentStatus());
        $payment = $result->payment();
        $this->assertNotNull($payment);
        $this->assertSame('pi_browser', $payment->stripePaymentIntentId());
        $this->assertNull($payment->nextAction());
    }

    public function testCompletedReturnPreservesACartChangedAfterCheckoutStarted(): void
    {
        $this->restart(options: ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('product');
        $changedRevision = $cart->revision();
        $this->assertSame(3, $cart->totalQuantity());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';

        $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['success_url']));
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($changedRevision, $cart->revision());
        $this->assertSame(3, $cart->totalQuantity());
    }

    public function testExternalSuccessDestinationReceivesNoBrowserResultButStillClearsTheMatchingCart(): void
    {
        $successDestination = 'https://storefront.example/completed?tags%5B0%5D=a&tags%5B1%5D=b&from=store%2Fcheckout';
        $this->restart(options: ['settings' => ['successDestination' => $successDestination]]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['success_url']));
        $this->assertSame($successDestination, $returned->headers()['Location'] ?? null);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame(0, $cart->count());
        $this->assertNull($this->kirby->session()->data()->get(CheckoutResultStore::KEY));
    }

    public function testUnavailableEmbeddedReturnExposesNoOrderFactsAndPreservesTheCart(): void
    {
        $this->restart(UiMode::Embedded, ['settings' => ['returnDestination' => '/continue']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['return_url']);
        $this->readUnavailable = true;

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['return_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/continue?', $location);
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($originalRevision, $cart->revision());
        $this->assertSame(1, $cart->count());

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(CheckoutResultReason::EmbeddedReturn, $result->reason());
        $this->assertFalse($result->isAvailable());
        $this->assertNull($result->resumableCheckoutSource());
        $this->assertNull($result->order());
        $this->assertNull($result->checkoutStatus());
        $this->assertNull($result->paymentStatus());
    }

    public function testArrayReferencesOnCancellationAndReturnFallBackWithoutReadingStripe(): void
    {
        $this->assertSame(201, $this->send($this->submission())->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['cancel_url']);
        $this->assertIsString($parameters['success_url']);

        $urls = [
            str_replace('_stripe_checkout_order=', '_stripe_checkout_order[]=', $parameters['cancel_url']),
            str_replace('session_id={CHECKOUT_SESSION_ID}', 'session_id[]=cs_test_browser', $parameters['success_url']),
        ];

        foreach ($urls as $url) {
            $response = $this->sendNavigation($url);
            $this->assertSame(303, $response->code());
            $this->assertSame('https://kirby-stripe-checkout.test/en', $response->headers()['Location'] ?? null);
        }

        $this->assertCount(1, $this->requests);
    }

    #[DataProvider('mismatchedReturnOrderStates')]
    public function testMismatchedReturnSessionPerformsNoProviderReadAndExposesNoOrderFacts(bool $alreadyPaid): void
    {
        $this->restart(options: ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);

        if ($alreadyPaid) {
            $this->completeCheckout($body);
        }

        $providerRequestCount = count($this->requests);
        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_other', $parameters['success_url']));
        $location = $returned->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/completed?', $location);
        $this->assertCount($providerRequestCount, $this->requests);

        $this->setRequest($location);
        $result = (new StripeCheckout($this->kirby))->checkoutResult();
        $this->assertNotNull($result);
        $this->assertSame(CheckoutResultReason::HostedSuccess, $result->reason());
        $this->assertFalse($result->isAvailable());
        $this->assertNull($result->order());
        $this->assertNull($result->payment());
    }

    /** @return iterable<string, array{bool}> */
    public static function mismatchedReturnOrderStates(): iterable
    {
        yield 'open Order' => [false];
        yield 'already paid Order' => [true];
    }

    public function testCompletedReturnWithoutBrowserBindingReconcilesWithoutClearingOrExposingAResult(): void
    {
        $this->restart(options: ['settings' => ['successDestination' => '/completed']]);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $originalRevision = $cart->revision();
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $this->kirby->session()->data()->remove(BrowserAttemptStore::KEY);
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';

        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $parameters['success_url']));
        $this->assertSame('https://kirby-stripe-checkout.test/en/completed', $returned->headers()['Location'] ?? null);
        $this->assertSame(CheckoutStatus::Complete->value, $this->orderData($body)['checkoutStatus']);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame($originalRevision, $cart->revision());
        $this->assertSame(1, $cart->count());
        $this->assertNull($this->kirby->session()->data()->get(CheckoutResultStore::KEY));
    }

    public function testProviderReturnRejectsTheWrongModeAndNonGetRequests(): void
    {
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['success_url']);
        $returnUrl = str_replace('/success?', '/return?', $parameters['success_url']);
        $returnUrl = str_replace('{CHECKOUT_SESSION_ID}', 'cs_test_browser', $returnUrl);

        $wrongMode = $this->sendNavigation($returnUrl);
        $this->assertSame(303, $wrongMode->code());
        $this->assertSame('https://kirby-stripe-checkout.test/en', $wrongMode->headers()['Location'] ?? null);
        $this->assertCount(1, $this->requests);

        $method = $this->sendNavigation($returnUrl, 'POST');
        $this->assertSame(405, $method->code());
        $this->assertSame('GET', $method->headers()['Allow'] ?? null);
    }

    public function testHostedCancellationWithoutBrowserBindingNavigatesWithoutAnOrderResult(): void
    {
        $this->restart(options: ['settings' => ['cancelDestination' => '/cancelled']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['cancel_url']);
        $this->kirby->session()->data()->remove(BrowserAttemptStore::KEY);

        $cancelled = $this->sendNavigation($parameters['cancel_url']);
        $this->assertSame(303, $cancelled->code());
        $this->assertSame('https://kirby-stripe-checkout.test/en/cancelled', $cancelled->headers()['Location'] ?? null);
        $this->assertCount(1, $this->requests);
        $this->setRequest('https://kirby-stripe-checkout.test/en/cancelled');
        $this->assertNull((new StripeCheckout($this->kirby))->checkoutResult());
    }

    public function testHostedCancellationNavigatesWhenOptionalSessionAccessFails(): void
    {
        $this->restart(options: ['settings' => ['cancelDestination' => '/cancelled']]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['cancel_url']);

        $cancelled = $this->withUnavailableSession(
            fn() => $this->sendNavigation($parameters['cancel_url']),
        );
        $this->assertSame(303, $cancelled->code());
        $this->assertSame('https://kirby-stripe-checkout.test/en/cancelled', $cancelled->headers()['Location'] ?? null);
    }

    public function testExternalCancellationDestinationReceivesNoSessionResultReference(): void
    {
        $cancelDestination = 'https://storefront.example/cancelled?tags%5B0%5D=a&tags%5B1%5D=b&from=store%2Fcheckout';
        $this->restart(options: ['settings' => ['cancelDestination' => $cancelDestination]]);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $parameters = $this->requests[0]['parameters'];
        $this->assertIsString($parameters['cancel_url']);

        $cancelled = $this->sendNavigation($parameters['cancel_url']);
        $this->assertSame(303, $cancelled->code());
        $this->assertSame($cancelDestination, $cancelled->headers()['Location'] ?? null);
        $this->assertNull($this->kirby->session()->data()->get(CheckoutResultStore::KEY));
        $this->assertCount(1, $this->requests);
    }

    public function testCancellationRejectsOtherMethodsAndEmbeddedOrders(): void
    {
        $this->restart(UiMode::Embedded);
        $body = $this->submission();
        $this->assertSame(201, $this->send($body)->code());
        $this->assertIsString($body['attemptToken']);
        $pageUuid = OrderData::pageUuid((new AttemptToken($body['attemptToken']))->orderUuid());
        $url = 'https://kirby-stripe-checkout.test/en/stripe-checkout/cancel?_stripe_checkout_order=' . rawurlencode($pageUuid);

        $embedded = $this->sendNavigation($url);
        $this->assertSame(303, $embedded->code());
        $this->assertSame('https://kirby-stripe-checkout.test/en', $embedded->headers()['Location'] ?? null);
        $this->assertCount(1, $this->requests);

        $method = $this->sendNavigation($url, 'POST');
        $this->assertSame(405, $method->code());
        $this->assertSame('GET', $method->headers()['Allow'] ?? null);
    }

    public function testCartClearedDuringValidationCannotBeBound(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => fn() => $cart->clear(),
        ]]);

        $this->assertError($this->send($body), 409, 'checkout.attempt_conflict', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('checkoutSources')]
    public function testHostedValidationFailureAfterBindingPreservesTheOriginalAttempt(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        $submitAgain = function () use ($body): Response {
            $this->kirby->extend(['hooks' => [
                'programmatordev.stripe-checkout.purchase.validate' => fn(): never => throw new ProductUnavailableException(),
            ]]);
            return $this->sendForm($body);
        };
        $failedResponse = null;
        $this->kirby->extend(['hooks' => [
            // The first request has bound the token, but the second cannot read the Order yet.
            'programmatordev.stripe-checkout.order.fields' => function (array $fields) use ($submitAgain, &$failedResponse): array {
                $failedResponse = $submitAgain();
                return $fields;
            },
        ]]);

        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);
        $this->assertInstanceOf(Response::class, $failedResponse);
        $location = $failedResponse->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('product.unavailable', $checkout->error()?->code());
        $retryData = $checkout->submissionData();
        $this->assertSame($body['attemptToken'], $retryData['attemptToken']);

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($retryData)->headers()['Location']);
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{CheckoutSource}> */
    public static function checkoutSources(): iterable
    {
        foreach (CheckoutSource::cases() as $checkoutSource) {
            yield $checkoutSource->value => [$checkoutSource];
        }
    }

    #[DataProvider('checkoutSources')]
    public function testLateValidationFailureAllowsReplacementAfterConcurrentRejection(CheckoutSource $checkoutSource): void
    {
        $body = $this->submission($checkoutSource);
        $this->providerStatus = 400;
        $this->failValidationAfter(function () use ($body): void {
            $this->send($body);
        });

        $response = $this->sendForm($body);
        $this->assertSame(CheckoutStatus::CreationFailed->value, $this->orderData($body)['checkoutStatus']);
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->providerStatus = null;
        $this->assertFreshSubmissionAfterValidationFailure($response, $body, $checkoutSource);
    }

    #[DataProvider('checkoutSources')]
    public function testLateValidationFailureRecognizesExpiryOnAnAlreadyBoundAttempt(CheckoutSource $checkoutSource): void
    {
        // Fail numbering once so the token is already bound when the two submissions start.
        $numberCalls = 0;
        $this->restart(options: ['orders' => ['numberFormatter' => static function (string $pageUuid) use (&$numberCalls): string {
            return ++$numberCalls === 1 ? '' : $pageUuid;
        }]]);
        $body = $this->submission($checkoutSource);
        $this->assertError($this->send($body), 422, 'checkout.preparation_failed', false);
        $this->assertIsString($body['attemptToken']);
        $pageUuid = OrderData::pageUuid((new AttemptToken($body['attemptToken']))->orderUuid());

        $providerRequestCount = 0;
        $this->failValidationAfter(function () use ($body, $pageUuid, &$providerRequestCount): void {
            $this->send($body);
            $this->sessionStatus = 'expired';
            (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
            $providerRequestCount = count($this->requests);
        });

        $response = $this->sendForm($body);
        $this->assertSame(CheckoutStatus::Expired->value, $this->orderData($body)['checkoutStatus']);
        $this->assertCount($providerRequestCount, $this->requests);

        $this->createdSessionId = 'cs_test_replacement';
        $this->assertFreshSubmissionAfterValidationFailure($response, $body, $checkoutSource);
    }

    #[DataProvider('checkoutResponsesBySource')]
    public function testVerifiedCompletionTakesPrecedenceOverLateValidationFailure(
        CheckoutSource $checkoutSource,
        UiMode $uiMode,
        string $accept,
    ): void {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $providerRequestCount = 0;
        $this->failValidationAfter(function () use ($body, $checkoutSource, &$providerRequestCount): void {
            $this->send($body);
            $this->completeCheckout($body);
            $providerRequestCount = count($this->requests);

            // Cover a temporary failure as well as the helper's default product rejection.
            if ($checkoutSource === CheckoutSource::Direct) {
                throw new RuntimeException('Temporary validation failure.');
            }
        });

        $response = $this->sendForm($body, $accept);
        $this->assertSame(CheckoutStatus::Complete->value, $this->orderData($body)['checkoutStatus']);
        $message = 'This checkout has already been completed.';

        if ($accept === 'application/json') {
            $this->assertError($response, 409, 'checkout.attempt_closed', false);
            $json = $this->body($response);
            $this->assertIsArray($json['error']);
            $this->assertSame($message, $json['error']['message']);
            $this->assertFalse($json['canSubmit']);
            $this->assertArrayNotHasKey('submissionData', $json);
        } else {
            $this->assertSame(303, $response->code());
            $location = $response->headers()['Location'];
            $this->assertIsString($location);
            $checkoutBootstrap = $this->checkoutAt($location, $checkoutSource);
            $checkoutError = $checkoutBootstrap->error();
            $this->assertNotNull($checkoutError);
            $this->assertSame('checkout.attempt_closed', $checkoutError->code());
            $this->assertSame($message, $checkoutError->message());
            $this->assertFalse($checkoutError->retryable());

            if ($checkoutSource === CheckoutSource::Cart) {
                // Reading cart() here could clear the Cart and hide a missed clear on redirect.
                $cartStore = new KirbySessionCartStore($this->kirby->session(), static fn(): string => 'cart');
                $this->assertSame([], $cartStore->read()->entries());
            } else {
                $this->assertFalse($checkoutBootstrap->canSubmit());
                $this->assertSame($body['attemptToken'], $checkoutBootstrap->submissionData()['attemptToken']);
            }
        }

        $this->assertCount($providerRequestCount, $this->requests);
    }

    /** @return iterable<string, array{CheckoutSource, UiMode, string}> */
    public static function checkoutResponsesBySource(): iterable
    {
        foreach (CheckoutSource::cases() as $checkoutSource) {
            yield $checkoutSource->value . ' Hosted HTML' => [$checkoutSource, UiMode::Hosted, 'text/html'];
            yield $checkoutSource->value . ' Hosted JSON' => [$checkoutSource, UiMode::Hosted, 'application/json'];
            yield $checkoutSource->value . ' Embedded JSON' => [$checkoutSource, UiMode::Embedded, 'application/json'];
        }
    }

    public function testCompletionForADifferentDirectQuantityPreservesTheValidationError(): void
    {
        $body = $this->submission(CheckoutSource::Direct);
        $changed = $body;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->failValidationAfter(function () use ($changed): void {
            $this->send($changed);
            $this->completeCheckout($changed);
        });

        $response = $this->send($body);
        $this->assertSame(CheckoutStatus::Complete->value, $this->orderData($changed)['checkoutStatus']);
        $this->assertError($response, 409, 'product.unavailable', false);
        $this->assertFalse($this->body($response)['canSubmit']);
    }

    #[DataProvider('uncertainCreationRetries')]
    public function testLateValidationFailureRespectsTheSavedRetryDecision(bool $retryable): void
    {
        $body = $this->submission();
        $this->failValidationAfter(function () use ($body, $retryable): void {
            $this->uncertain = true;
            $this->send($body);

            // Both replays leave creation uncertain. Only one rules out another attempt with the same key.
            $this->providerStatus = 429;
            $this->providerErrorHeaders = $retryable ? [] : ['stripe-should-retry' => 'false'];
            $this->send($body);
            throw new RuntimeException('Temporary validation failure.');
        });

        $response = $this->send($body);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $this->orderData($body)['checkoutStatus']);
        $this->assertSame(['post', 'post'], array_column($this->requests, 'method'));
        $this->assertError($response, 503, 'product.resolution_unavailable', $retryable);
        $json = $this->body($response);
        $this->assertIsArray($json['error']);
        $this->assertSame('Product information is temporarily unavailable.', $json['error']['message']);
        $this->assertSame($retryable, $json['canSubmit'] ?? true);
    }

    /** @return iterable<string, array{bool}> */
    public static function uncertainCreationRetries(): iterable
    {
        yield 'temporary rate limit' => [true];
        yield 'provider declined a retry' => [false];
    }

    public function testCartRetryAfterLateValidationFailureReusesTheAcceptedOrder(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->uncertain = true;
        $winner = null;
        $this->failValidationAfter(function () use ($body, &$winner): void {
            $winner = $this->send($body);
        });

        $response = $this->sendForm($body);
        $this->assertSame(202, $winner?->code());
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertSame('product.unavailable', $checkout->error()?->code());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $this->assertSame(['post'], array_column($this->requests, 'method'));

        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $this->sendForm($checkout->submissionData())->headers()['Location']);
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testCheckoutRechecksCartEligibilityBeforePricing(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => fn(): never => throw new ProductUnavailableException(),
            'programmatordev.stripe-checkout.purchase.price' => fn(): never => throw new RuntimeException('Unexpected price lookup.'),
        ]]);

        $this->assertError($this->send($body), 409, 'product.unavailable', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testCheckoutSanitizesPurchasePriceHookFailures(): void
    {
        $body = $this->submission(CheckoutSource::Cart);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => fn(): never => throw new RuntimeException('private price lookup failure'),
        ]]);

        $this->assertError($this->send($body), 503, 'product.resolution_unavailable', true);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('invalidPurchasePrices')]
    public function testCheckoutDistinguishesInvalidPricesFromChangedSources(
        mixed $price,
        int $httpStatus,
        string $errorCode,
    ): void {
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => fn(): mixed => $price,
        ]]);

        $this->assertError($this->send($this->submission()), $httpStatus, $errorCode, false);
        $this->assertCount(0, $this->requests);
    }

    /** @return iterable<string, array{mixed, int, string}> */
    public static function invalidPurchasePrices(): iterable
    {
        yield 'invalid value' => ['8.00', 422, 'checkout.preparation_failed'];
        yield 'changed source' => [new StripePriceReference('other'), 409, 'product.price_source_mismatch'];
    }

    public function testEmbeddedCheckoutSavesTheLocalizedHomepageWhenTheReturnPageIsUnpublished(): void
    {
        $this->restart(UiMode::Embedded);
        $this->kirby->impersonate('kirby');
        $page = $this->kirby->site()->createChild([
            'slug' => 'continue',
            'template' => 'default',
            'content' => ['title' => 'Continue'],
        ])->changeStatus('unlisted');
        $returnDestination = self::uuidString($page);
        $page->changeStatus('draft');
        $this->kirby->impersonate(null);
        $this->changeStoreConfiguration(['settings' => ['returnDestination' => $returnDestination]]);
        $this->kirby->setCurrentLanguage('pt');
        $body = $this->submission();

        $this->assertSame(201, $this->send($body, languageCode: 'pt')->code());
        $checkoutAttempt = OrderData::map($this->orderData($body)['checkoutAttempt']);
        $this->assertSame('https://kirby-stripe-checkout.test/pt', $checkoutAttempt['returnUrl']);
        $this->assertSame('https://kirby-stripe-checkout.test/pt/completed', $checkoutAttempt['successUrl']);

        $this->followEmbeddedReturn();
        $this->assertSame('/pt', parse_url($this->kirby->request()->url()->toString(), PHP_URL_PATH));
        $this->assertSame(CheckoutStatus::Open, (new StripeCheckout($this->kirby))->checkoutResult()?->checkoutStatus());
    }

    public function testLiveCheckoutRejectsAnHttpSiteBeforeProductResolutionEvenWithHttpsDestinations(): void
    {
        $this->restart(options: [
            'settings' => [
                'successDestination' => 'https://merchant.example/complete',
                'cancelDestination' => 'https://merchant.example/cart',
            ],
            'stripe' => [
                'secretKey' => 'sk_live_server',
                'publishableKey' => 'pk_live_browser',
            ],
        ]);
        $this->kirby = $this->kirby->clone(['urls' => ['index' => 'http://store.ddev.site']]);
        $body = $this->submission();
        $this->assertIsString($body['attemptToken']);

        try {
            $this->resolveDirectSubmission(
                runtimeFactory: new RuntimeFactory($this->kirby),
                attemptToken: new AttemptToken($body['attemptToken']),
                acceptedAt: new DateTimeImmutable(),
            );
            $this->fail('Expected live Checkout to reject the HTTP site URL.');
        } catch (ConfigurationException $error) {
            $this->assertSame('site.url', $error->path());
        }

        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('missingPurchasePrerequisites')]
    public function testNewPurchaseRechecksConfigurationBeforeBinding(UiMode $uiMode, CheckoutSource $checkoutSource, array $options): void
    {
        $this->restart($uiMode);
        $body = $this->submission($checkoutSource);
        $attempts = $this->kirby->session()->data()->get(BrowserAttemptStore::KEY);
        $this->changeStoreConfiguration($options);

        $this->assertError($this->send($body), 503, 'configuration.not_ready', false);

        if ($uiMode === UiMode::Hosted) {
            $response = $this->sendForm($body);
            $this->assertSame(503, $response->code());
            $this->assertArrayNotHasKey('Location', $response->headers());
        }

        $this->assertSame($attempts, $this->kirby->session()->data()->get(BrowserAttemptStore::KEY));
        $this->assertSame(0, $this->resolutions);
        $this->assertSame(0, $this->customizations);
        $this->assertSame([], $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{UiMode, CheckoutSource, array<string, mixed>}> */
    public static function missingPurchasePrerequisites(): iterable
    {
        yield 'Hosted signing secret' => [UiMode::Hosted, CheckoutSource::Cart, ['stripe' => ['webhookSecret' => null]]];
        yield 'Hosted currency' => [UiMode::Hosted, CheckoutSource::Direct, ['settings' => ['currency' => null]]];
        yield 'server key' => [UiMode::Hosted, CheckoutSource::Direct, ['stripe' => ['secretKey' => null]]];
        yield 'Embedded signing secret' => [UiMode::Embedded, CheckoutSource::Direct, ['stripe' => ['webhookSecret' => null]]];
        yield 'missing browser key' => [UiMode::Embedded, CheckoutSource::Cart, ['stripe' => ['publishableKey' => null]]];
        yield 'private browser key' => [UiMode::Embedded, CheckoutSource::Direct, ['stripe' => ['publishableKey' => 'sk_test_private']]];
    }

    public function testDirectCheckoutDoesNotRequireTheCartSwitch(): void
    {
        $cart = $this->submission(CheckoutSource::Cart);
        $this->changeStoreConfiguration(['cart' => ['enabled' => 'off']]);
        $direct = $this->submission(CheckoutSource::Direct);
        $this->assertError($this->send($cart), 503, 'configuration.not_ready', false);
        $this->assertSame(201, $this->send($direct)->code());
        $this->assertSame(200, $this->send($direct)->code());
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHostedRetryUsesTheFrozenRequestWithoutNewPurchaseConfiguration(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $location = $this->sendForm($body)->headers()['Location'];
        $this->assertIsString($location);
        $this->changeStoreConfiguration([
            'stripe' => ['webhookSecret' => null],
            'settings' => ['billingAddressCollection' => 'invalid'],
            'products' => ['resolver' => false],
            'shipping' => ['resolver' => false],
            'orders' => ['numberFormatter' => false],
        ]);

        $checkout = $this->checkoutAt($location);
        $this->assertSame('checkout.session_uncertain', $checkout->error()?->code());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $retry = $this->sendForm($checkout->submissionData());
        $this->assertSame('https://checkout.stripe.com/c/pay/cs_test_browser', $retry->headers()['Location']);
        $this->assertSame($this->requests[0], $this->requests[1]);
        $this->assertSame(1, $this->resolutions);
        $this->assertSame(1, $this->customizations);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('checkoutSources')]
    public function testStorefrontResumesTheOriginalEmbeddedFormWithoutUnrelatedSettings(CheckoutSource $checkoutSource): void
    {
        $this->restartEmbeddedStorefront();
        $body = $this->submission($checkoutSource, formId: 'original');
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();
        $location = $this->kirby->request()->url()->toString();
        $this->changeStoreConfiguration($checkoutSource === CheckoutSource::Cart
            ? ['settings' => ['shippingZones' => false]]
            : ['cart' => ['enabled' => 'invalid']]);
        $this->setRequest($location);

        $dom = $this->renderCheckoutResult();
        $tokens = $dom->query('//form[@data-embedded-checkout="auto"]//input[@name="attemptToken"]/@value');
        $this->assertSame($body['attemptToken'], $tokens->item(0)?->nodeValue);
        $cartUrl = $this->kirby->page('cart')?->url();
        $this->assertCount($checkoutSource === CheckoutSource::Cart ? 1 : 0, $dom->query('//a[@href="' . $cartUrl . '"]'));
    }

    public function testStorefrontLinksBackToTheChangedCartInsteadOfResumingEmbeddedCheckout(): void
    {
        $this->restartEmbeddedStorefront();
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        (new StripeCheckout($this->kirby))->cart()?->add('product');
        $this->followEmbeddedReturn();

        $dom = $this->renderCheckoutResult();
        $cartUrl = $this->kirby->page('cart')?->url();
        $this->assertCount(1, $dom->query('//a[@href="' . $cartUrl . '"]'));
        $this->assertCount(0, $dom->query('//form[@data-embedded-checkout="auto"]'));
    }

    public function testEmbeddedCartResumeOnlyNeedsTheSavedPurchaseAndPresentationSettings(): void
    {
        $this->restart(UiMode::Embedded);
        $body = $this->submission(CheckoutSource::Cart);
        $this->assertSame(201, $this->send($body)->code());
        $this->followEmbeddedReturn();
        $location = $this->kirby->request()->url()->toString();
        $this->changeStoreConfiguration([
            'stripe' => ['webhookSecret' => false],
            'settings' => ['shippingZones' => false],
            'products' => ['resolver' => false],
        ]);

        $checkout = $this->checkoutAt($location, CheckoutSource::Cart);
        $this->assertTrue($checkout->isResuming());
        $this->assertSame('pk_test_browser', $checkout->publishableKey());
        $this->assertSame($body['attemptToken'], $checkout->submissionData()['attemptToken']);
        $requestCount = count($this->requests);
        $this->assertSame(200, $this->send($body)->code());
        $this->assertSame(['get'], array_column(array_slice($this->requests, $requestCount), 'method'));
        $this->assertSame(1, $this->resolutions);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('changedDirectPrerequisites')]
    public function testMissingPrerequisiteBlocksAChangedDirectSelectionButAllowsTheOriginalCheckout(UiMode $uiMode, array $options): void
    {
        $this->restart($uiMode);
        $original = $this->submission(CheckoutSource::Direct);
        $this->assertSame(201, $this->send($original)->code());

        $this->changeStoreConfiguration($options);
        $changed = $original;
        $changed['items'] = [['reference' => 'product', 'quantity' => 3]];
        $this->assertError($this->send($changed), 503, 'configuration.not_ready', false);
        $this->assertSame(['post'], array_column($this->requests, 'method'));
        $this->assertSame(1, $this->resolutions);

        $this->assertSame(200, $this->send($original)->code());
        $this->assertSame(['post', 'get'], array_column($this->requests, 'method'));
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{UiMode, array<string, mixed>}> */
    public static function changedDirectPrerequisites(): iterable
    {
        yield 'cancellation destination' => [UiMode::Hosted, ['settings' => ['cancelDestination' => null]]];
        yield 'signing secret' => [UiMode::Hosted, ['stripe' => ['webhookSecret' => null]]];
        yield 'browser key' => [UiMode::Embedded, ['stripe' => ['publishableKey' => null]]];
    }

    public function testRetryAndCancellationKeepTheSavedDestinationsAfterSettingsChange(): void
    {
        $body = $this->submission();
        $this->uncertain = true;
        $this->assertError($this->send($body), 202, 'checkout.session_uncertain', true);

        $this->changeStoreConfiguration(['settings' => [
            'successDestination' => null,
            'cancelDestination' => '/changed',
        ]]);
        $this->assertSame(200, $this->send($body)->code());
        $cancelUrl = $this->requests[1]['parameters']['cancel_url'];
        $this->assertIsString($cancelUrl);
        $cancelled = $this->sendNavigation($cancelUrl);
        $location = $cancelled->headers()['Location'] ?? null;
        $this->assertIsString($location);
        $this->assertStringStartsWith('https://kirby-stripe-checkout.test/en/cancelled?', $location);
    }

    #[DataProvider('missingDestinations')]
    public function testMissingDestinationStopsCheckoutBeforeCreatingAnOrderOrSession(UiMode $uiMode, string $field): void
    {
        $this->restart($uiMode, ['settings' => [$field => null]]);
        $this->assertError($this->send($this->submission()), 503, 'configuration.not_ready', false);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{UiMode, string}> */
    public static function missingDestinations(): iterable
    {
        yield 'Hosted success' => [UiMode::Hosted, 'successDestination'];
        yield 'Hosted cancellation' => [UiMode::Hosted, 'cancelDestination'];
        yield 'Embedded success' => [UiMode::Embedded, 'successDestination'];
        yield 'Embedded return' => [UiMode::Embedded, 'returnDestination'];
    }

    public function testDirectCheckoutDoesNotRequireTheCartRenderer(): void
    {
        $this->restart(options: ['cart' => ['enabled' => false, 'renderer' => 'invalid']]);
        $this->assertNull((new StripeCheckout($this->kirby))->cart());

        $submission = $this->submission(CheckoutSource::Direct);
        $this->assertSame(201, $this->send($submission)->code());
        $this->assertSame(200, $this->send($submission)->code());
        $this->assertSame(1, $this->resolutions);
    }

    public function testInvalidSettingsAndCallbackFailuresAreSafe(): void
    {
        $body = $this->submission();
        $filterCalls = 0;
        $this->kirby->extend(['hooks' => [SessionRequestCustomizer::FILTER => function (array $parameters) use (&$filterCalls): array {
            if (++$filterCalls === 1) {
                throw new RuntimeException('private provider details');
            }

            return $parameters;
        }]]);
        $response = $this->send($body);
        $this->assertError($response, 422, 'checkout.preparation_failed', false);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());

        $this->assertSame(201, $this->send($this->applySubmissionData($body, $response))->code());

        $this->restart(options: ['settings' => ['uiMode' => 'invalid']]);
        $this->assertError($this->send($body), 503, 'configuration.not_ready', false);
    }

    public function testDisablingUuidsAfterBootstrapBlocksSubmissionBeforeProductResolution(): void
    {
        $body = $this->submission();
        $this->kirby = $this->kirby->clone(['options' => ['content.uuid' => false]]);

        $this->assertError($this->send($body), 503, 'configuration.not_ready', false);
        $this->assertSame(0, $this->resolutions);
        $this->assertCount(0, $this->requests);
    }

    public function testUnavailableOrderStoreReturnsARetryableDependencyFailure(): void
    {
        $this->restart(beforeApp: static function (TestWorkspace $workspace): void {
            $workspace->writeDraftPage('stripe-checkout-orders', 'default', ['title' => 'Foreign container']);
        });
        $body = $this->submission();

        $this->assertError($this->send($body), 503, 'persistence.order_unavailable', true);
        $this->assertCount(0, $this->requests);
    }

    public function testCustomProductExceptionDoesNotExposeItsArbitraryCode(): void
    {
        $this->restart(options: ['products' => ['resolver' => static function (): never {
            throw new InvalidProductException('private callback code');
        }]]);
        $this->assertError($this->send($this->submission()), 422, 'checkout.preparation_failed', false);
    }

    #[DataProvider('orderNumberFormatterFailures')]
    public function testOrderNumberFormatterFailuresAreSafeConfigurationErrors(bool $throws): void
    {
        $this->restart(options: ['orders' => ['numberFormatter' => static function (string $pageUuid) use ($throws): string {
            if ($throws) {
                throw new RuntimeException('private formatter details');
            }

            return '';
        }]]);
        $response = $this->send($this->submission());
        $this->assertError($response, 422, 'checkout.preparation_failed', false);
        $error = $this->body($response)['error'];
        $this->assertIsArray($error);
        $this->assertSame('We couldn’t prepare your order.', $error['message']);
        $this->assertCount(0, $this->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    /** @return iterable<string, array{bool}> */
    public static function orderNumberFormatterFailures(): iterable
    {
        yield 'empty label' => [false];
        yield 'callback throws' => [true];
    }

    private function failValidationAfter(Closure $submit): void
    {
        // Let the competing request finish inside the first request's validation hook.
        // Only the first request should fail validation, so the shopper can submit again.
        $started = false;
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function () use ($submit, &$started): void {
                if ($started) {
                    return;
                }

                $started = true;
                $submit();
                throw new ProductUnavailableException();
            },
        ]]);
    }

    /** @param array<string, mixed> $body */
    private function assertLostAttemptCannotBeReplaced(CheckoutBootstrap $checkoutBootstrap, array $body): void
    {
        $this->assertFalse($checkoutBootstrap->canSubmit());
        $submissionData = $checkoutBootstrap->submissionData();
        $this->assertSame($body['attemptToken'], $submissionData['attemptToken']);

        if ($checkoutBootstrap->checkoutSource() === CheckoutSource::Direct) {
            // Supply valid items so the request reaches token authorization.
            $submissionData['items'] = $body['items'];
        }

        // A form can still be submitted without checking canSubmit().
        $this->assertError($this->sendForm($submissionData, 'application/json'), 409, 'checkout.attempt_token_invalid', false);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    /** @param array<string, mixed> $body */
    private function assertFreshSubmissionAfterValidationFailure(Response $response, array $body, CheckoutSource $checkoutSource): void
    {
        $location = $response->headers()['Location'];
        $this->assertIsString($location);
        $checkout = $this->checkoutAt($location, $checkoutSource);
        $this->assertSame('product.unavailable', $checkout->error()?->code());
        $replacement = $checkout->submissionData();
        $this->assertNotSame($body['attemptToken'], $replacement['attemptToken']);

        if ($checkoutSource === CheckoutSource::Direct) {
            $replacement['items'] = $body['items'];
        }

        $this->assertSame(201, $this->sendForm($replacement, 'application/json')->code());
    }

    /** @param array<string, mixed> $body */
    private function completeCheckout(array $body): void
    {
        $attemptToken = $body['attemptToken'];
        $this->assertIsString($attemptToken);
        $pageUuid = OrderData::pageUuid((new AttemptToken($attemptToken))->orderUuid());
        $this->sessionStatus = 'complete';
        $this->sessionPaymentStatus = 'paid';
        $this->paymentIntentStatus = 'succeeded';
        (new RuntimeFactory($this->kirby))->checkoutSessionReconciler()->reconcile($pageUuid, 'cs_test_browser');
    }

    /** @param array<string, mixed> $options */
    private function changeStoreConfiguration(array $options): void
    {
        // Keep the submitting browser and its accepted action across configuration changes.
        $sessions = $this->kirby->sessions();
        $this->kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout' => $options,
        ]]);
        $this->kirby->setCurrentLanguage('en');
        (new ReflectionProperty(App::class, 'sessions'))->setValue($this->kirby, $sessions);
    }

    /** @param array<string, mixed> $options */
    private function restart(UiMode $uiMode = UiMode::Hosted, array $options = [], ?Closure $beforeApp = null): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout' => array_replace_recursive([
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                    'uiMode' => $uiMode->value,
                    'successDestination' => '/completed',
                    'cancelDestination' => '/cancelled',
                    'returnDestination' => '/continue',
                ],
                'stripe' => ['secretKey' => 'sk_test_server', 'webhookSecret' => 'whsec_test_hook', 'publishableKey' => 'pk_test_browser'],
                'products' => ['resolver' => function (string $reference): Product {
                    $this->resolutions++;
                    $price = new Price(Money::of($this->price, 'EUR'));
                    return new Product(
                        reference: $reference,
                        name: 'Product',
                        requiresShipping: $reference === 'physical',
                        price: $price,
                        productOptions: $reference === 'shirt'
                            ? ProductFixture::singleVariant(
                                options: [new SelectedOption('size', 'Size', 'large', 'Large')],
                                price: $price,
                                requiresShipping: false,
                                id: 'large-shirt',
                            )
                            : new ProductOptions([], []),
                    );
                }],
            ], $options)],
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
            impersonate: null,
            beforeApp: $beforeApp,
        );
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('en');
        $customizations = &$this->customizations;
        $this->kirby->extend(['hooks' => [SessionRequestCustomizer::FILTER => function (array $parameters) use (&$customizations): array {
            $customizations++;
            return $parameters;
        }]]);

        // Exercise the actual RuntimeFactory and Stripe adapter with an explicit offline HTTP client.
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturnCallback(function (string $method, string $url, array $headers, array $parameters): array {
            $idempotencyKey = null;

            foreach ($headers as $header) {
                $this->assertIsString($header);

                if (str_starts_with($header, 'Idempotency-Key: ')) {
                    $idempotencyKey = substr($header, strlen('Idempotency-Key: '));
                }
            }

            $this->requests[] = [
                'method' => $method,
                'url' => $url,
                'parameters' => $parameters,
                'idempotencyKey' => $idempotencyKey,
            ];

            if ($method === 'post' && $this->pauseSessionCreation) {
                Fiber::suspend();
            }

            if ($method === 'post' && $this->uncertain) {
                $this->uncertain = false;
                throw new ApiConnectionException('private provider details');
            }

            if ($method === 'get' && $this->readUnavailable) {
                throw new ApiConnectionException('private provider details');
            }

            if ($this->providerStatus !== null) {
                return [json_encode(['error' => ['type' => 'invalid_request_error', 'message' => 'private provider details']], JSON_THROW_ON_ERROR), $this->providerStatus, $this->providerErrorHeaders];
            }

            if ($method === 'post') {
                $expiresAt = $parameters['expires_at'] ?? null;
                $this->assertIsInt($expiresAt);

                // Subsequent reads belong to the new Session, even if the previous one expired or completed.
                $this->sessionStatus = 'open';
                $this->sessionPaymentStatus = 'unpaid';
                $this->paymentIntentStatus = 'requires_payment_method';
                $this->paymentNextAction = null;

                /** @var array<string, mixed> $parameters */
                $this->sessionRequest = $parameters;
                $this->session = [
                    'id' => $this->createdSessionId,
                    'object' => 'checkout.session',
                    'created' => $expiresAt - 86400,
                    'expires_at' => $expiresAt,
                    'livemode' => false,
                    'mode' => 'payment',
                    'ui_mode' => $parameters['ui_mode'],
                    'currency' => 'eur',
                    'client_reference_id' => $parameters['client_reference_id'],
                    'integration_identifier' => $parameters['integration_identifier'],
                    'metadata' => $parameters['metadata'],
                    'url' => $parameters['ui_mode'] === 'hosted_page' ? 'https://checkout.stripe.com/c/pay/' . $this->createdSessionId : null,
                    'client_secret' => $parameters['ui_mode'] === 'embedded_page' ? $this->createdSessionId . '_secret_private' : null,
                    'shipping_options' => isset($parameters['shipping_options']) ? [['shipping_rate' => 'shr_browser_standard']] : [],
                ];
            }

            if (str_ends_with($url, '/line_items')) {
                return [json_encode($this->reconciliationLineItems(), JSON_THROW_ON_ERROR), 200, []];
            }

            $session = $this->session ?? $this->fail('Retrieve requires an existing provider Session.');
            $session['status'] = $this->sessionStatus;
            $session['payment_status'] = $this->sessionPaymentStatus;

            return [json_encode($this->reconciliationSession($session), JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($client);
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    private function reconciliationSession(array $session): array
    {
        $parameters = $this->sessionRequest ?? $this->fail('Missing saved Session request.');
        $lineItems = $parameters['line_items'] ?? null;
        $this->assertIsArray($lineItems);
        $lineItem = $lineItems[0] ?? null;
        $this->assertIsArray($lineItem);
        $priceData = $lineItem['price_data'] ?? null;
        $this->assertIsArray($priceData);
        $unitAmount = $priceData['unit_amount'] ?? null;
        $quantity = $lineItem['quantity'] ?? null;
        $this->assertIsInt($unitAmount);
        $this->assertIsInt($quantity);
        $total = $unitAmount * $quantity;
        $paymentIntentData = $parameters['payment_intent_data'] ?? null;
        $this->assertIsArray($paymentIntentData);
        $paymentMetadata = $paymentIntentData['metadata'] ?? null;
        $this->assertIsArray($paymentMetadata);
        $session['amount_subtotal'] = $total;
        $session['amount_total'] = $total;
        $session['automatic_tax'] = ['enabled' => false];
        $session['custom_fields'] = [];
        $session['total_details'] = [
            'amount_discount' => 0,
            'amount_shipping' => 0,
            'amount_tax' => 0,
            'breakdown' => ['discounts' => []],
        ];
        $session['payment_intent'] = $this->sessionStatus === 'complete' || $this->paymentNextAction !== null ? [
            'id' => 'pi_browser',
            'object' => 'payment_intent',
            'created' => $session['created'],
            'livemode' => false,
            'metadata' => $paymentMetadata,
            'currency' => 'eur',
            'amount' => $total,
            'amount_received' => $this->sessionPaymentStatus === 'paid' ? $total : 0,
            'presentment_details' => $session['presentment_details'] ?? null,
            'capture_method' => 'automatic',
            'status' => $this->paymentIntentStatus,
            'payment_method' => [
                'id' => 'pm_browser',
                'object' => 'payment_method',
                'type' => 'card',
            ],
            'latest_charge' => null,
            'next_action' => $this->paymentNextAction,
        ] : null;

        return $session;
    }

    /** @return array<string, mixed> */
    private function reconciliationLineItems(): array
    {
        $parameters = $this->sessionRequest ?? $this->fail('Missing saved Session request.');
        $lineItems = $parameters['line_items'] ?? null;
        $this->assertIsArray($lineItems);
        $lineItem = $lineItems[0] ?? null;
        $this->assertIsArray($lineItem);
        $metadata = $lineItem['metadata'] ?? null;
        $priceData = $lineItem['price_data'] ?? null;
        $quantity = $lineItem['quantity'] ?? null;
        $this->assertIsArray($metadata);
        $this->assertIsArray($priceData);
        $this->assertIsInt($quantity);
        $unitAmount = $priceData['unit_amount'] ?? null;
        $this->assertIsInt($unitAmount);
        $total = $unitAmount * $quantity;

        return [
            'object' => 'list',
            'data' => [[
                'id' => 'li_browser',
                'object' => 'item',
                'metadata' => $metadata,
                'quantity' => $quantity,
                'currency' => 'eur',
                'description' => 'Product',
                'amount_subtotal' => $total,
                'amount_discount' => 0,
                'amount_tax' => 0,
                'amount_total' => $total,
                'price' => [
                    'id' => 'price_browser',
                    'object' => 'price',
                    'currency' => 'eur',
                    'unit_amount' => $unitAmount,
                    'product' => 'prod_browser',
                    'billing_scheme' => 'per_unit',
                    'type' => 'one_time',
                ],
                'discounts' => [],
                'taxes' => [],
            ]],
            'has_more' => false,
            'url' => '/v1/checkout/sessions/cs_test_browser/line_items',
        ];
    }

    private function bindRemainingBrowserAttempts(): void
    {
        // One attempt is already bound. Fill the remaining slots without creating another 99 Orders or Stripe Sessions.
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $stripeCheckout = new StripeCheckout($this->kirby);

        for ($index = 1; $index < 100; $index++) {
            $submissionData = $stripeCheckout->checkout(CheckoutSource::Direct)->submissionData();
            $this->resolveDirectSubmission(
                runtimeFactory: $runtimeFactory,
                attemptToken: new AttemptToken($submissionData['attemptToken']),
                acceptedAt: new DateTimeImmutable(),
            );
        }
    }

    private function resolveDirectSubmission(
        RuntimeFactory $runtimeFactory,
        AttemptToken $attemptToken,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        // Match the Direct items in submission() so a retry exercises the same purchase.
        $checkoutSubmissionInput = new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Direct,
            attemptToken: $attemptToken,
            cartRevision: null,
            directSelection: new DirectSelection([new ProductRequest('product', 2)]),
        );
        $checkoutSubmissionResolver = $runtimeFactory->checkoutSubmissionResolver($checkoutSubmissionInput);
        $checkoutSubmissionAuthorization = $checkoutSubmissionResolver->authorize($acceptedAt);

        return $checkoutSubmissionResolver->resolve($checkoutSubmissionAuthorization, $acceptedAt);
    }

    /** @return array<string, mixed> */
    private function submission(CheckoutSource $checkoutSource = CheckoutSource::Direct, ?string $formId = null): array
    {
        $stripeCheckout = new StripeCheckout($this->kirby);

        if ($checkoutSource === CheckoutSource::Cart) {
            $stripeCheckout->cart()?->add('product', 2);
        }

        $data = $stripeCheckout->checkout($checkoutSource, formId: $formId)->submissionData();
        unset($data['csrf']);

        if ($checkoutSource === CheckoutSource::Direct) {
            $data['items'] = [['reference' => 'product', 'quantity' => 2]];
        }

        $this->resolutions = 0;
        return $data;
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string|null> $headers
     */
    private function send(array|string $body, array $headers = [], string $method = 'POST', string $languageCode = 'en'): Response
    {
        $server = $_SERVER;
        $info = new ReflectionProperty(Environment::class, 'info');
        $previous = $info->getValue($this->kirby->environment());

        try {
            $keys = ['HTTP_ACCEPT', 'HTTP_CONTENT_TYPE', 'HTTP_X_CSRF', 'HTTP_ORIGIN', 'HTTP_REFERER', 'CONTENT_TYPE'];

            foreach ($keys as $key) {
                unset($_SERVER[$key]);
            }

            $headers = array_replace([
                'Accept' => 'application/json',
                'Content-Type' => 'application/json',
                'X-CSRF' => (string) $this->kirby->csrf(),
                'Origin' => 'https://kirby-stripe-checkout.test',
            ], $headers);

            foreach ($headers as $key => $value) {
                if ($value !== null) {
                    $_SERVER['HTTP_' . strtoupper(str_replace('-', '_', $key))] = $value;
                }
            }

            $info->setValue($this->kirby->environment(), $_SERVER);
            (new ReflectionProperty(App::class, 'request'))->setValue($this->kirby, new Request([
                'method' => $method,
                'body' => is_array($body) ? json_encode((object) $body, JSON_THROW_ON_ERROR) : $body,
                'url' => 'https://kirby-stripe-checkout.test/' . $languageCode . '/stripe-checkout/checkout',
            ]));
            $response = $this->kirby->call($languageCode . '/stripe-checkout/checkout', $method);
            $this->assertInstanceOf(Response::class, $response);
            return $response;
        } finally {
            $_SERVER = $server;
            $info->setValue($this->kirby->environment(), $previous);
        }
    }

    /** @param array<string, mixed> $body */
    private function sendForm(array $body, string $accept = 'text/html', string $languageCode = 'en'): Response
    {
        $body['csrf'] ??= (string) $this->kirby->csrf();

        return $this->send(http_build_query($body), headers: [
            'Accept' => $accept,
            'Content-Type' => 'application/x-www-form-urlencoded',
            'X-CSRF' => null,
        ], languageCode: $languageCode);
    }

    private function checkoutAt(
        string $url,
        CheckoutSource $checkoutSource = CheckoutSource::Direct,
    ): CheckoutBootstrap {
        (new ReflectionProperty(App::class, 'request'))->setValue($this->kirby, new Request([
            'method' => 'GET',
            'url' => $url,
        ]));

        return (new StripeCheckout($this->kirby))->checkout($checkoutSource);
    }

    private function sendNavigation(string $url, string $method = 'GET'): Response
    {
        $this->setRequest($url, $method);
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertIsString($path);
        $response = $this->kirby->call(ltrim($path, '/'), $method);
        $this->assertInstanceOf(Response::class, $response);

        return $response;
    }

    private function restartEmbeddedStorefront(): void
    {
        $this->restart(UiMode::Embedded, beforeApp: static function (TestWorkspace $workspace): void {
            F::write($workspace->root() . '/content/products/products.en.txt', 'Title: Products');
            F::write($workspace->root() . '/content/cart/cart.en.txt', 'Title: Cart');
            Dir::copy(dirname(__DIR__, 2) . '/site/snippets', $workspace->root() . '/site/snippets');
        });
    }

    private function renderCheckoutResult(): Dom
    {
        return new Dom(Snippet::load(dirname(__DIR__, 2) . '/site/templates/status.php', [
            'kirby' => $this->kirby,
            'site' => $this->kirby->site(),
            'page' => new Page(['slug' => 'continue']),
        ]));
    }

    private function followEmbeddedReturn(): void
    {
        $returnUrl = $this->requests[0]['parameters']['return_url'];
        $this->assertIsString($returnUrl);
        $returned = $this->sendNavigation(str_replace('{CHECKOUT_SESSION_ID}', $this->createdSessionId, $returnUrl));
        $location = $returned->headers()['Location'];
        $this->assertIsString($location);
        $this->setRequest($location);
    }

    private function createCustomer(string $email): User
    {
        /** @var User $user */
        $user = $this->kirby->impersonate('kirby', fn() => $this->kirby->users()->create([
            'email' => $email,
            'role' => 'admin',
            'password' => 'test-password-123',
        ]));

        return $user;
    }

    private function destinationRequestUrl(string $location, string $siteUrl): string
    {
        // Passing Location straight to setRequest() would bypass Kirby's handling of the site host and trailing slash.
        $environment = new Environment([
            'allowed' => $siteUrl,
            'cli' => false,
        ], [
            'REQUEST_URI' => parse_url($location, PHP_URL_PATH) . '?' . parse_url($location, PHP_URL_QUERY),
        ]);

        return $environment->requestUrl();
    }

    private function setRequest(string $url, string $method = 'GET'): void
    {
        (new ReflectionProperty(App::class, 'request'))->setValue($this->kirby, new Request([
            'method' => $method,
            'url' => $url,
        ]));
    }

    /**
     * @template T
     * @param Closure(): T $operation
     * @return T
     */
    private function withUnavailableSession(Closure $operation, bool $afterStripeRead = false): mixed
    {
        // Checkout already initialized the handler. Replacing the session store component now would leave it cached.
        $sessionsProperty = new ReflectionProperty(App::class, 'sessions');
        $sessions = $this->kirby->sessions();
        $unavailableSessions = $this->createStub(Sessions::class);
        $unavailableSessions->method('get')->willReturnCallback(function (array $options = []) use ($sessions, $afterStripeRead): Session {
            if ($afterStripeRead && !in_array('get', array_column($this->requests, 'method'), true)) {
                return $sessions->get($options);
            }

            throw new RuntimeException('Session unavailable.');
        });
        $sessionsProperty->setValue($this->kirby, $unavailableSessions);

        try {
            return $operation();
        } finally {
            $sessionsProperty->setValue($this->kirby, $sessions);
        }
    }

    /** @return array<string, mixed> */
    private function body(Response $response): array
    {
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertIsArray($body);
        /** @var array<string, mixed> $body */
        return $body;
    }

    private function assertPrivate(Response $response): void
    {
        $this->assertSame('no-store, private', $response->headers()['Cache-Control']);
        $this->assertSame('Accept', $response->headers()['Vary']);
        $this->assertSame('no-referrer', $response->headers()['Referrer-Policy']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->headers());
    }

    private function assertNavigationPrivate(Response $response): void
    {
        $this->assertSame('no-store, private', $response->headers()['Cache-Control']);
        $this->assertSame('no-referrer', $response->headers()['Referrer-Policy']);
        $this->assertArrayNotHasKey('Access-Control-Allow-Origin', $response->headers());
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function applySubmissionData(array $body, Response $response): array
    {
        $submissionData = $this->body($response)['submissionData'] ?? null;
        $this->assertIsArray($submissionData);
        $this->assertIsString($submissionData['attemptToken']);
        $this->assertNotSame($body['attemptToken'], $submissionData['attemptToken']);
        return array_replace($body, $submissionData);
    }

    private function assertError(Response $response, int $httpStatus, string $code, bool $retryable): void
    {
        $this->assertSame($httpStatus, $response->code(), $response->body());
        $body = $this->body($response);
        $this->assertSame([], array_diff(array_keys($body), ['ok', 'error', 'submissionData', 'canSubmit']));
        $this->assertFalse($body['ok']);
        $this->assertIsArray($body['error']);
        $this->assertSame($code, $body['error']['code']);
        $this->assertSame($retryable, $body['error']['retryable']);
        $this->assertIsString($body['error']['message']);
        $this->assertNotSame('', $body['error']['message']);
        $this->assertStringNotContainsString('private', $response->body());
        $this->assertPrivate($response);
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function orderData(array $body): array
    {
        $store = new OrderPageStore($this->kirby);
        $this->assertIsString($body['attemptToken']);
        $pageUuid = OrderData::pageUuid((new AttemptToken($body['attemptToken']))->orderUuid());
        return $store->orderData($pageUuid) ?? $this->fail('Missing order.');
    }
}
