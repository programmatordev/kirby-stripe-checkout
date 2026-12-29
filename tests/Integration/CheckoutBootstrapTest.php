<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\Cms\User;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContext;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use RuntimeException;

final class CheckoutBootstrapTest extends KirbyTestCase
{
    public function testHostedCartBootstrapCapturesNativeInputWithoutResolvingProductsOrShipping(): void
    {
        $this->restart([
            'products' => ['resolver' => static function (): never {
                throw new RuntimeException('Bootstrap must not resolve products.');
            }],
            'shipping' => ['resolver' => static function (): never {
                throw new RuntimeException('Bootstrap must not request shipping.');
            }],
        ]);
        $session = $this->kirby->session();
        $cartSnapshot = new CartSnapshot('cart', 'revision', [new CartEntry('item', new ProductRequest('shirt', 2))], 1, 1);
        $kirbySessionCartStore = new KirbySessionCartStore($session, static fn(): string => 'cart');
        $kirbySessionCartStore->mutate(static fn(CartSnapshot $current): CartSnapshot => $cartSnapshot);
        $stripeCheckout = new StripeCheckout($this->kirby);
        $checkoutBootstrap = $stripeCheckout->checkout();
        $submissionData = $checkoutBootstrap->submissionData();
        $this->assertSame(UiMode::Hosted, $checkoutBootstrap->uiMode());
        $this->assertSame(CheckoutSource::Cart, $checkoutBootstrap->checkoutSource());
        $this->assertSame('https://kirby-stripe-checkout.test/stripe-checkout/checkout', $checkoutBootstrap->actionUrl());
        $this->assertSame(['csrf', 'source', 'attemptToken', 'revision'], array_keys($submissionData));
        $this->assertSame('cart', $submissionData['source']);
        $this->assertSame('revision', $submissionData['revision'] ?? null);
        $this->assertTrue($this->kirby->csrf($submissionData['csrf']));
        $this->assertNull($checkoutBootstrap->publishableKey());
        $this->assertSame([
            'uiMode' => 'hosted',
            'source' => 'cart',
            'actionUrl' => 'https://kirby-stripe-checkout.test/stripe-checkout/checkout',
            'submissionData' => $submissionData,
        ], $checkoutBootstrap->toArray());
        $this->assertSame($checkoutBootstrap->toArray(), json_decode(json_encode($checkoutBootstrap, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        $browserAttemptContext = BrowserAttemptContext::capture(CheckoutSource::Cart, UiMode::Hosted, null, null, $submissionData['csrf'], $cartSnapshot);
        $browserAttempt = (new BrowserAttemptStore($session))->loadByToken(new AttemptToken($submissionData['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
        $this->assertNotNull($browserAttempt->context()->guestReference());
        $this->assertSame('https://kirby-stripe-checkout.test/shop?category=shirts', $browserAttempt->initiatingUrl());
        $this->assertSame(900, $session->duration());
        $this->assertSame(300, $session->timeout());
        $this->assertCount(0, $stripeCheckout->orders());
        $this->assertStringNotContainsString($submissionData['attemptToken'], json_encode($session->data()->get(BrowserAttemptStore::KEY), JSON_THROW_ON_ERROR));
        $second = $stripeCheckout->checkout();
        $this->assertNotSame($submissionData['attemptToken'], $second->submissionData()['attemptToken']);
        $this->assertSame('revision', $second->submissionData()['revision'] ?? null);
    }

    public function testEmbeddedDirectBootstrapIsLocalizedAndExposesOnlyThePublishableKey(): void
    {
        $this->restart([
            'cart' => ['enabled' => false],
            'settings' => ['uiMode' => 'embedded'],
            'stripe' => ['publishableKey' => 'pk_test_browser'],
        ], languages: [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
            ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
        ]);
        $this->kirby->setCurrentLanguage('pt');
        $checkoutBootstrap = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct);
        $submissionData = $checkoutBootstrap->submissionData();
        $this->assertSame(UiMode::Embedded, $checkoutBootstrap->uiMode());
        $this->assertSame(CheckoutSource::Direct, $checkoutBootstrap->checkoutSource());
        $this->assertSame('https://kirby-stripe-checkout.test/pt/stripe-checkout/checkout', $checkoutBootstrap->actionUrl());
        $this->assertSame(['csrf', 'source', 'attemptToken'], array_keys($submissionData));
        $this->assertSame('pk_test_browser', $checkoutBootstrap->publishableKey());
        $this->assertSame('pk_test_browser', $checkoutBootstrap->toArray()['publishableKey']);
        $this->assertNull($this->kirby->session()->data()->get(KirbySessionCartStore::KEY));
        $serialized = json_encode($checkoutBootstrap, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('sk_test_server', $serialized);
        $this->assertStringNotContainsString('whsec_test_hook', $serialized);

        // Changing language may issue a new action; it must not retarget the earlier action.
        $this->kirby->setCurrentLanguage('en');
        $englishBootstrap = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct);
        $englishSubmissionData = $englishBootstrap->submissionData();
        $this->assertNotSame($submissionData['attemptToken'], $englishSubmissionData['attemptToken']);
        $browserAttemptContext = BrowserAttemptContext::capture(CheckoutSource::Direct, UiMode::Embedded, 'en', null, $englishSubmissionData['csrf'], null);
        $browserAttempt = (new BrowserAttemptStore($this->kirby->session()))->loadByToken(new AttemptToken($englishSubmissionData['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
        $this->assertSame('en', $browserAttempt->context()->languageCode());
    }

    public function testCartDisabledRejectsBeforeIssuingBrowserState(): void
    {
        $this->restart(['cart' => ['enabled' => false]]);

        try {
            (new StripeCheckout($this->kirby))->checkout();
            $this->fail('Expected disabled cart.');
        } catch (CheckoutInputException $error) {
            $this->assertSame(CheckoutErrorCode::CART_DISABLED, $error->errorCode());
            $this->assertNull($this->kirby->session()->token());
        }

        $this->assertSame(CheckoutSource::Direct, (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct)->checkoutSource());
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidConfiguration')]
    public function testInvalidConfigurationDoesNotIssueBrowserState(array $options, string $errorCode): void
    {
        $this->restart($options);

        try {
            (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct);
            $this->fail('Expected configuration failure.');
        } catch (ConfigurationException $error) {
            $this->assertSame($errorCode, $error->errorCode());
            $this->assertNull($this->kirby->session()->token());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidConfiguration(): iterable
    {
        yield 'currency' => [['settings' => ['currency' => null]], ConfigurationErrorCode::REQUIRED_MISSING];
        yield 'secret key' => [['stripe' => ['secretKey' => null]], ConfigurationErrorCode::CREDENTIAL_MISSING];
        yield 'webhook secret' => [['stripe' => ['webhookSecret' => null]], ConfigurationErrorCode::CREDENTIAL_MISSING];
        yield 'embedded publishable key' => [['settings' => ['uiMode' => 'embedded']], ConfigurationErrorCode::CREDENTIAL_MISSING];

        $invalidKeys = [
            'server key' => 'sk_test_server',
            'restricted key' => 'rk_test_restricted',
            'signing secret' => 'whsec_test_hook',
            'unrecognized key' => 'unknown_key',
            'keys pasted on separate lines' => "pk_test_browser\nsk_test_server",
            'keys separated by a space' => 'pk_test_browser rk_test_restricted',
            'empty publishable key suffix' => 'pk_test_',
            'server key pasted without whitespace' => 'pk_test_browsersk_test_server',
            'signing secret pasted without whitespace' => 'pk_test_browser:whsec_hook',
        ];

        foreach ($invalidKeys as $role => $publishableKey) {
            yield 'embedded with ' . $role => [[
                'settings' => ['uiMode' => 'embedded'],
                'stripe' => ['publishableKey' => $publishableKey],
            ], ConfigurationErrorCode::VALUE_INVALID];
        }

        yield 'embedded with mismatched modes' => [[
            'settings' => ['uiMode' => 'embedded'],
            'stripe' => ['publishableKey' => 'pk_live_browser'],
        ], ConfigurationErrorCode::CREDENTIAL_MODE_MISMATCH];
    }

    public function testHostedCheckoutDoesNotExposeAnUnusedPrivateKey(): void
    {
        $this->restart(['stripe' => ['publishableKey' => 'rk_test_restricted']]);
        $checkoutBootstrap = (new StripeCheckout($this->kirby))->checkout();

        $this->assertNull($checkoutBootstrap->publishableKey());
        $this->assertArrayNotHasKey('publishableKey', $checkoutBootstrap->toArray());
    }

    #[DataProvider('requestUrls')]
    public function testInitiatingUrlUsesOnlySafeNativeGetContext(string $method, string $url, string $expected): void
    {
        $this->restart(request: ['method' => $method, 'url' => $url]);
        $submissionData = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct)->submissionData();
        $browserAttemptContext = BrowserAttemptContext::capture(CheckoutSource::Direct, UiMode::Hosted, null, null, $submissionData['csrf'], null);
        $browserAttempt = (new BrowserAttemptStore($this->kirby->session()))->loadByToken(new AttemptToken($submissionData['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
        $this->assertSame($expected, $browserAttempt->initiatingUrl());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function requestUrls(): iterable
    {
        yield 'result and fragment stripped' => ['GET', 'https://kirby-stripe-checkout.test/shop?keep=yes&_stripe_checkout_result=private#section', 'https://kirby-stripe-checkout.test/shop?keep=yes'];
        yield 'form failure reference stripped' => ['GET', 'https://kirby-stripe-checkout.test/shop?keep=yes&_stripe_checkout_form_result=private', 'https://kirby-stripe-checkout.test/shop?keep=yes'];
        yield 'foreign origin' => ['GET', 'https://other.example/shop', 'https://kirby-stripe-checkout.test'];
        yield 'post path is not a back link' => ['POST', 'https://kirby-stripe-checkout.test/stripe-checkout/checkout', 'https://kirby-stripe-checkout.test'];
    }

    public function testLogoutInvalidatesEarlierGuestActionsEvenAfterReturningToGuest(): void
    {
        $this->restart();
        $submissionData = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct)->submissionData();
        $this->kirby->auth()->logout();
        $browserAttemptContext = BrowserAttemptContext::capture(CheckoutSource::Direct, UiMode::Hosted, null, null, (string) $this->kirby->csrf(), null);
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_CONFLICT);
        (new BrowserAttemptStore($this->kirby->session()))->loadByToken(new AttemptToken($submissionData['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
    }

    #[DataProvider('checkoutWithoutUuids')]
    public function testCheckoutRequiresKirbyUuidsBeforeIssuingAnAttempt(CheckoutSource $checkoutSource, bool $signedIn): void
    {
        $this->restart(uuidsEnabled: false);

        if ($signedIn) {
            $this->login();
        }

        try {
            (new StripeCheckout($this->kirby))->checkout($checkoutSource);
            $this->fail('Expected Checkout to reject disabled UUIDs.');
        } catch (ConfigurationException $error) {
            $this->assertSame(ConfigurationErrorCode::VALUE_INVALID, $error->errorCode());
            $this->assertSame('content.uuid', $error->path());
            $this->assertNull($this->kirby->session()->get(BrowserAttemptStore::KEY));
        }
    }

    /** @return iterable<string, array{CheckoutSource, bool}> */
    public static function checkoutWithoutUuids(): iterable
    {
        yield 'guest cart' => [CheckoutSource::Cart, false];
        yield 'signed-in direct checkout' => [CheckoutSource::Direct, true];
    }

    public function testNativeLoginBindsNewActionsToTheUserAndRejectsThePreviousGuestAction(): void
    {
        $this->restart();
        $guestSubmission = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct)->submissionData();
        $userUuid = self::uuidString($this->login());
        $submissionData = (new StripeCheckout($this->kirby))->checkout(CheckoutSource::Direct)->submissionData();
        $browserAttemptContext = BrowserAttemptContext::capture(CheckoutSource::Direct, UiMode::Hosted, null, $userUuid, $submissionData['csrf'], null);
        $browserAttemptStore = new BrowserAttemptStore($this->kirby->session());
        $browserAttempt = $browserAttemptStore->loadByToken(new AttemptToken($submissionData['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
        $this->assertSame($userUuid, $browserAttempt->context()->userUuid());
        $this->assertNull($browserAttempt->context()->guestReference());
        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::ATTEMPT_CONFLICT);
        $browserAttemptStore->loadByToken(new AttemptToken($guestSubmission['attemptToken']), $browserAttemptContext, new DateTimeImmutable());
    }

    private function login(): User
    {
        /** @var User $user */
        $user = $this->kirby->impersonate('kirby', fn() => $this->kirby->users()->create([
            'email' => 'checkout@example.test',
            'role' => 'admin',
            'password' => 'test-password-123',
        ]));
        $user->login('test-password-123');

        return $user;
    }

    /**
     * @param array<string, mixed> $options
     * @param list<array<string, mixed>>|null $languages
     * @param array<string, mixed>|null $request
     */
    private function restart(
        array $options = [],
        ?array $languages = null,
        ?array $request = null,
        bool $uuidsEnabled = true,
    ): void {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: [
                'content.uuid' => $uuidsEnabled,
                'session' => ['durationNormal' => 900, 'timeout' => 300],
                'programmatordev.stripe-checkout' => array_replace_recursive([
                    'settings' => ['currency' => 'EUR', 'defaultRequiresShipping' => false],
                    'stripe' => ['secretKey' => 'sk_test_server', 'webhookSecret' => 'whsec_test_hook'],
                ], $options),
            ],
            languages: $languages,
            impersonate: null,
            request: $request ?? ['method' => 'GET', 'url' => 'https://kirby-stripe-checkout.test/shop?category=shirts'],
        );
        $this->kirby = $this->environment->app();
    }
}
