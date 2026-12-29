<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestContextFactory;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\PageSettings;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutSubmissionFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;

final class SessionRequestContextTest extends KirbyTestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    public function testNormalizesLocaleExpiryAndLocalizedDestinations(): void
    {
        $this->restart(languages: [
            [
                'code' => 'en',
                'default' => true,
                'locale' => 'en_GB.UTF-8',
                'name' => 'English',
            ],
            [
                'code' => 'pt',
                'locale' => 'pt_PT',
                'name' => 'Português',
            ],
        ]);
        $destination = $this->kirby->site()->createChild([
            'slug' => 'confirmation',
            'template' => 'default',
            'content' => ['title' => 'Confirmation'],
        ])->changeStatus('listed');
        $store = new StripeCheckoutPageStore($this->kirby);
        $this->kirby->setCurrentLanguage('pt');
        $store->initialize()->update([
            'currency' => 'EUR',
            'successDestination' => self::uuidString($destination),
            'cancelDestination' => 'HTTPS://merchant.example/Cancel?keep=AbC#section',
            'returnDestination' => '//unused.example/return',
        ]);
        $configuration = $this->configuration([], $store->settings());
        $orderCreationContext = $this->order(languageCode: 'pt');
        $sessionRequestContextFactory = new SessionRequestContextFactory($this->kirby);
        $sessionRequestContext = $sessionRequestContextFactory->create(
            orderCreationContext: $orderCreationContext,
            checkoutSettings: $configuration->settings()->checkoutSettings(),
            createdAt: new DateTimeImmutable('2026-09-11T09:00:00+01:00'),
            destinations: $sessionRequestContextFactory->destinations($configuration, 'pt'),
            initiatingUrl: 'https://kirby-stripe-checkout.test/pt/product?keep=1&_stripe_checkout_result=old#details',
        );

        $this->assertSame(UiMode::Hosted, $sessionRequestContext->uiMode());
        $this->assertSame('pt', $sessionRequestContext->languageCode());
        $this->assertSame('pt', $sessionRequestContext->locale());
        $this->assertSame('2026-09-12T08:00:00+00:00', $sessionRequestContext->expiresAt()->format('c'));
        $this->assertSame('https://kirby-stripe-checkout.test/pt/product?keep=1', $sessionRequestContext->initiatingUrl());
        $this->assertSame($destination->url('pt'), $sessionRequestContext->successDestination());
        $this->assertSame('https://merchant.example/Cancel?keep=AbC', $sessionRequestContext->cancelDestination());
        $this->assertNull($sessionRequestContext->returnDestination());
        $this->assertSame($orderCreationContext, $sessionRequestContext->order());
    }

    public function testUsesExactStripeLocaleAndFallsBackFromRemovedLanguage(): void
    {
        $this->restart(languages: [
            [
                'code' => 'en',
                'default' => true,
                'locale' => 'en_GB',
                'name' => 'English',
            ],
        ]);
        $configuration = $this->configuration(['settings' => [
            'currency' => 'EUR',
            'uiMode' => 'embedded',
            'successDestination' => '/complete',
            'cancelDestination' => '//unused.example/cancel',
            'returnDestination' => '/account',
        ]]);
        $sessionRequestContextFactory = new SessionRequestContextFactory($this->kirby);
        $sessionRequestContext = $sessionRequestContextFactory->create(
            orderCreationContext: $this->order(languageCode: 'removed', uiMode: UiMode::Embedded),
            checkoutSettings: $configuration->settings()->checkoutSettings(),
            createdAt: new DateTimeImmutable('2026-09-11T08:00:00Z'),
            destinations: $sessionRequestContextFactory->destinations($configuration, 'removed'),
        );

        $this->assertSame('removed', $sessionRequestContext->languageCode());
        $this->assertSame('en-GB', $sessionRequestContext->locale());
        $this->assertSame('https://kirby-stripe-checkout.test/en', $sessionRequestContext->initiatingUrl());
        $this->assertSame('https://kirby-stripe-checkout.test/en/complete', $sessionRequestContext->successDestination());
        $this->assertNull($sessionRequestContext->cancelDestination());
        $this->assertSame('https://kirby-stripe-checkout.test/en/account', $sessionRequestContext->returnDestination());
    }

    public function testDeletedPageStillFallsBackToTheHomepageWithUuidIndexDisabledInDebugMode(): void
    {
        $page = $this->kirby->site()->createChild([
            'slug' => 'confirmation',
            'template' => 'default',
            'content' => ['title' => 'Confirmation'],
        ])->changeStatus('unlisted');
        $configuration = $this->configuration(['settings' => [
            'successDestination' => self::uuidString($page),
            'cancelDestination' => '/cart',
        ]]);
        $page->delete();
        $this->kirby = $this->kirby->clone(['options' => [
            'content.uuid.index' => false,
            'debug' => true,
        ]]);

        $destinations = (new SessionRequestContextFactory($this->kirby))->destinations($configuration, null);
        $this->assertSame('https://kirby-stripe-checkout.test', $destinations->successDestination);
        $this->assertSame('https://kirby-stripe-checkout.test/cart', $destinations->cancelDestination);
    }

    public function testUnsupportedLocaleUsesStripeAutomaticDetection(): void
    {
        $this->restart(languages: [[
            'code' => 'ga',
            'default' => true,
            'locale' => 'ga_IE',
            'name' => 'Gaeilge',
        ]]);
        $sessionRequestContext = (new SessionRequestContextFactory($this->kirby))->create(
            $this->order(languageCode: 'ga'),
            $this->configuration(['settings' => ['currency' => 'EUR']])->settings()->checkoutSettings(),
            new DateTimeImmutable('2026-09-11T08:00:00Z'),
            CheckoutSubmissionFactory::destinations(),
        );

        $this->assertSame('auto', $sessionRequestContext->locale());
    }

    #[DataProvider('unsafeDestinations')]
    public function testRejectsUnsafeConfiguredDestinations(string $destination): void
    {
        $configuration = $this->configuration(['settings' => [
            'successDestination' => $destination,
            'cancelDestination' => '/cart',
        ]]);

        try {
            (new SessionRequestContextFactory($this->kirby))->destinations($configuration, null);
            $this->fail('Expected an unsafe Checkout destination to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame('configuration.value_invalid', $error->errorCode());
            $this->assertSame('settings.successDestination', $error->path());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeDestinations(): iterable
    {
        yield 'protocol relative' => ['//example.com/return'];
        yield 'credentials' => ['https://user:password@example.com/return'];
        yield 'unsupported scheme' => ['mailto:buyer@example.com'];
        yield 'unsupported Kirby reference' => ['file://not-a-page'];
        yield 'plain Page ID' => ['confirmation'];
        yield 'nested Page ID' => ['shop/confirmation'];
        yield 'plain text' => ['not a URL'];
        yield 'query without a path' => ['?source=checkout'];
        yield 'fragment without a path' => ['#confirmation'];
        yield 'missing scheme colon' => ['https//merchant.example/thanks'];
        yield 'reserved result query' => ['https://example.com/return?_stripe_checkout_result=chosen'];
    }

    public function testHttpDestinationsAreAllowedWithTestCredentials(): void
    {
        $configuration = $this->configuration([
            'settings' => [
                'successDestination' => 'http://store.ddev.site/complete',
                'cancelDestination' => '/cart',
            ],
            'stripe' => ['secretKey' => 'sk_test_example'],
        ]);

        $destinations = (new SessionRequestContextFactory($this->kirby))->destinations($configuration, null);
        $this->assertSame('http://store.ddev.site/complete', $destinations->successDestination);
    }

    public function testLiveModeRequiresHttpsEvenForLocalDevelopment(): void
    {
        $configuration = $this->configuration([
            'settings' => [
                'successDestination' => 'http://store.ddev.site/complete',
                'cancelDestination' => '/cart',
            ],
            'stripe' => ['secretKey' => 'sk_live_example'],
        ]);

        $this->expectException(ConfigurationException::class);
        (new SessionRequestContextFactory($this->kirby))->destinations($configuration, null);
    }

    public function testUnknownCredentialModeUsesTheLiveTransportPolicy(): void
    {
        $configuration = $this->configuration([
            'settings' => [
                'currency' => 'EUR',
                'successDestination' => 'http://merchant.example/complete',
                'cancelDestination' => '/cart',
            ],
            'stripe' => ['secretKey' => 'opaque_future_key'],
        ]);

        $this->expectException(ConfigurationException::class);
        (new SessionRequestContextFactory($this->kirby))->destinations($configuration, null);
    }

    public function testExternalOrMalformedInitiatingUrlFallsBackToTheSite(): void
    {
        $sessionRequestContextFactory = new SessionRequestContextFactory($this->kirby);

        foreach (['https://external.example/product', 'not a URL'] as $initiatingUrl) {
            $this->assertSame('https://kirby-stripe-checkout.test', $sessionRequestContextFactory->initiatingUrl(null, $initiatingUrl));
        }
    }

    #[DataProvider('staleSettings')]
    public function testRejectsSettingsThatNoLongerMatchTheOrder(
        string $uiMode,
        string $currency,
    ): void {
        $sessionRequestContextFactory = new SessionRequestContextFactory($this->kirby);
        $configuration = $this->configuration(['settings' => [
            'currency' => $currency,
            'uiMode' => $uiMode,
        ]]);

        $this->expectException(CheckoutInputException::class);
        $sessionRequestContextFactory->create(
            $this->order(),
            $configuration->settings()->checkoutSettings(),
            new DateTimeImmutable('2026-09-11T08:00:00Z'),
            CheckoutSubmissionFactory::destinations(),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function staleSettings(): iterable
    {
        yield 'UI mode changed' => ['embedded', 'EUR'];
        yield 'currency changed' => ['hosted', 'USD'];
    }

    public function testRequiresAConfiguredCurrency(): void
    {
        $sessionRequestContextFactory = new SessionRequestContextFactory($this->kirby);
        $configuration = $this->configuration([]);

        try {
            $sessionRequestContextFactory->create(
                $this->order(),
                $configuration->settings()->checkoutSettings(),
                new DateTimeImmutable('2026-09-11T08:00:00Z'),
                CheckoutSubmissionFactory::destinations(),
            );
            $this->fail('Expected Checkout context creation to require a store currency.');
        } catch (ConfigurationException $error) {
            $this->assertSame('configuration.required_missing', $error->errorCode());
            $this->assertSame('settings.currency', $error->path());
        }
    }

    /** @param array<string, mixed> $options */
    private function configuration(array $options, ?PageSettings $pageSettings = null): Configuration
    {
        $configurationResolver = new ConfigurationResolver();
        $options = [self::PREFIX => $options];

        return new Configuration(
            settings: $configurationResolver->settings($options, $pageSettings),
            stripeConfiguration: $configurationResolver->stripe($options),
        );
    }

    private function order(
        ?string $languageCode = null,
        UiMode $uiMode = UiMode::Hosted,
    ): OrderCreationContext {
        $price = Money::of('16', 'EUR');
        $product = new Product(
            'product',
            'Product',
            false,
            new Price($price),
        );

        return new OrderCreationContext(
            uuid: 'Abc123def456GHI7',
            orderNumber: 'ORD-ABC123DEF456GHI7',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: $languageCode,
            uiMode: $uiMode,
            currency: 'EUR',
            lineItems: [InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product))],
        );
    }

    /** @param list<array<string, mixed>>|null $languages */
    private function restart(?array $languages = null): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(languages: $languages);
        $this->kirby = $this->environment->app();
    }
}
