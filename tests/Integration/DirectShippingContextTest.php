<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Money\MoneyErrorCode;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class DirectShippingContextTest extends KirbyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->restart();
    }

    public function testDirectInputBuildsTheSharedCheckoutAndShippingContexts(): void
    {
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutContext = $runtimeFactory->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('digital', 2),
            new ProductRequest('physical', 2),
            new ProductRequest('physical'),
        ]));
        $shippingContext = $runtimeFactory->checkoutResolver()->directShippingContext('PT');
        $shippingQuote = $runtimeFactory->checkoutResolver()->resolveShippingQuote($checkoutContext, $shippingContext);

        $this->assertSame(CheckoutSource::Direct, $checkoutContext->checkoutSource());
        $this->assertCount(2, $checkoutContext->items());
        $this->assertCount(1, $checkoutContext->shippableItems());
        $this->assertSame('physical', $checkoutContext->shippableItems()[0]->productReference());
        $this->assertSame(3, $checkoutContext->shippableItems()[0]->quantity());
        $this->assertSame('44.00', (string) $checkoutContext->subtotal()->getAmount());
        $this->assertSame('PT', $shippingContext->shippingCountry());
        $this->assertSame(TaxBehavior::StripeDefault, $shippingContext->taxBehavior());
        $this->assertNull($shippingContext->taxCode());
        $this->assertNotNull($shippingQuote);
        $this->assertSame(ShippingQuoteStatus::Available, $shippingQuote->status());
        $this->assertSame('standard', $shippingQuote->options()[0]->key());
    }

    public function testMissingCountryUsesTheNormalQuoteOutcome(): void
    {
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutContext = $runtimeFactory->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('physical'),
        ]));
        $shippingContext = $runtimeFactory->checkoutResolver()->directShippingContext();
        $shippingQuote = $runtimeFactory->checkoutResolver()->resolveShippingQuote($checkoutContext, $shippingContext);

        $this->assertNull($shippingContext->shippingCountry());
        $this->assertNotNull($shippingQuote);
        $this->assertSame(ShippingQuoteStatus::CountryRequired, $shippingQuote->status());
        $this->assertSame(ShippingErrorCode::COUNTRY_REQUIRED, $shippingQuote->reasonCode());
    }

    public function testDirectCheckoutRetainsFactsResolvedForMergedCanonicalLines(): void
    {
        $requests = [];
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static fn(): Product => new Product(
                reference: 'canonical-product',
                name: 'Product',
                requiresShipping: false,
                price: new Price(Money::of('10', 'EUR')),
            )],
        ]]);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => function (Money $price, ProductRequest $request) use (&$requests): Money {
                $requests[] = $request;

                return $request->quantity() >= 3 ? Money::of('8', 'EUR') : $price;
            },
        ]]);
        $checkoutContext = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('canonical-product'),
            new ProductRequest('canonical-product', 2),
        ]));

        $this->assertEquals([
            new ProductRequest('canonical-product', 3),
        ], $requests);
        $this->assertCount(1, $checkoutContext->items());
        $checkoutLineItem = $checkoutContext->items()[0];
        $this->assertSame('canonical-product', $checkoutLineItem->productReference());
        $this->assertSame(3, $checkoutLineItem->quantity());
        $this->assertSame('8.00', (string) $checkoutLineItem->price()->getAmount());
        $this->assertSame('24.00', (string) $checkoutContext->subtotal()->getAmount());
    }

    public function testDirectCheckoutRejectsAStoreLimitExceededByMerging(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static fn(string $reference): Product => new Product(
                reference: $reference,
                name: 'Limited product',
                requiresShipping: false,
                price: new Price(Money::of('10', 'EUR')),
            )],
        ]]);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => function (ProductRequest $request): void {
                if ($request->quantity() > 2) {
                    throw new ProductUnavailableException();
                }
            },
        ]]);

        $this->expectException(ProductUnavailableException::class);
        (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('limited-product'),
            new ProductRequest('limited-product', 2),
        ]));
    }

    public function testDigitalOnlyDirectInputSkipsShippingResolution(): void
    {
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutContext = $runtimeFactory->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('digital'),
        ]));

        $this->assertNull($runtimeFactory->checkoutResolver()->resolveShippingQuote(
            $checkoutContext,
            $runtimeFactory->checkoutResolver()->directShippingContext('PT'),
        ));
    }

    public function testCartAndDirectInputResolveTheSameShippingQuote(): void
    {
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('physical', 2)->updateShippingCountry('PT');
        $directCheckoutContext = $runtimeFactory->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('physical', 2),
        ]));
        $directQuote = $runtimeFactory->checkoutResolver()->resolveShippingQuote(
            $directCheckoutContext,
            $runtimeFactory->checkoutResolver()->directShippingContext('PT'),
        );

        $this->assertEquals($cart->shippingQuote(), $directQuote);
        $this->assertSame('PT', $cart->shippingCountry());

        // Direct input is request-scoped and never mutates the browser Cart.
        $runtimeFactory->checkoutResolver()->directShippingContext('US');
        $this->assertSame('PT', (new StripeCheckout($this->kirby))->cart()?->shippingCountry());
    }

    public function testDirectContextUsesRuntimeIdentityAndActiveShippingTaxDefaults(): void
    {
        $this->restart(
            options: ['programmatordev.stripe-checkout' => ['settings' => [
                'automaticTax' => true,
                'shippingTaxBehavior' => 'inclusive',
                'shippingTaxCode' => 'shipping',
                'uiMode' => 'embedded',
            ]]],
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
        );
        $this->kirby->setCurrentLanguage('pt');
        $user = $this->kirby->users()->create([
            'email' => 'direct@example.test',
            'role' => 'admin',
            'password' => 'test-password-123',
        ]);
        $this->kirby->impersonate($user->id());
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutContext = $runtimeFactory->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest('physical')]));
        $shippingContext = $runtimeFactory->checkoutResolver()->directShippingContext('PT');

        $this->assertSame('pt', $checkoutContext->languageCode());
        $this->assertSame('pt_PT', $checkoutContext->locale());
        $this->assertSame(self::uuidString($user), $checkoutContext->userUuid());
        $this->assertSame(UiMode::Embedded, $checkoutContext->uiMode());
        $this->assertSame(TaxBehavior::Inclusive, $shippingContext->taxBehavior());
        $this->assertSame('txcd_92010001', $shippingContext->taxCode());
    }

    public function testDirectContextResolvesStripePrices(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'settings' => ['priceSource' => 'stripe'],
            'stripe' => ['secretKey' => 'sk_test_direct_fixture'],
            'products' => ['resolver' => static fn(string $reference): Product => new Product(
                reference: $reference,
                name: 'Stripe product',
                requiresShipping: true,
                price: new StripePriceReference('price_direct'),
            )],
        ]]);
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturn([
            json_encode([
                'id' => 'price_direct',
                'object' => 'price',
                'active' => true,
                'billing_scheme' => 'per_unit',
                'currency' => 'eur',
                'type' => 'one_time',
                'unit_amount' => 2500,
                'unit_amount_decimal' => '2500',
                'custom_unit_amount' => null,
                'nickname' => null,
                'recurring' => null,
                'tax_behavior' => 'unspecified',
                'tiers_mode' => null,
                'transform_quantity' => null,
                'product' => [
                    'id' => 'prod_direct',
                    'object' => 'product',
                    'active' => true,
                    'name' => 'Stripe product',
                    'description' => null,
                    'images' => [],
                    'tax_code' => null,
                ],
            ], JSON_THROW_ON_ERROR),
            200,
            [],
        ]);
        ApiRequestor::setHttpClient($client);

        $checkoutContext = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('stripe-product', 2),
        ]));

        $this->assertSame('25.00', (string) $checkoutContext->items()[0]->price()->getAmount());
        $this->assertSame('50.00', (string) $checkoutContext->subtotal()->getAmount());
    }

    public function testCartAndDirectContextsRejectAnAggregateAmountOutsideProviderUnits(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static fn(string $reference): Product => new Product(
                reference: $reference,
                name: 'Large product',
                requiresShipping: false,
                price: new Price(Money::of('50000000000000000.00', 'EUR')),
            )],
        ]]);

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
                new ProductRequest('first'),
                new ProductRequest('second'),
            ]));
            self::fail('The aggregate amount should exceed supported provider units.');
        } catch (MoneyException $error) {
            $this->assertSame(MoneyErrorCode::AMOUNT_OVERFLOW, $error->errorCode());
        }

        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add('first')->add('second');
        $this->assertNull($cart->subtotal());
        $this->assertSame(CartErrorCode::AMOUNT_INVALID, $cart->errors()[0]->code());
    }

    /**
     * @param array<string, mixed> $options
     * @param list<array<string, mixed>>|null $languages
     */
    private function restart(array $options = [], ?array $languages = null): void
    {
        $this->environment->close();
        /** @var array<string, mixed> $mergedOptions */
        $mergedOptions = array_replace_recursive([
            'programmatordev.stripe-checkout' => [
                'settings' => [
                    'currency' => 'EUR',
                    'shippingZones' => [[
                        'name' => 'Portugal',
                        'scope' => 'selected_countries',
                        'countries' => ['PT'],
                        'options' => [[
                            'key' => 'standard',
                            'label' => 'Standard delivery',
                            'amount' => '4.90',
                        ]],
                    ], [
                        'name' => 'Rest of the world',
                        'scope' => 'fallback',
                        'countries' => [],
                        'options' => [[
                            'key' => 'worldwide',
                            'label' => 'Worldwide delivery',
                            'amount' => '12.00',
                        ]],
                    ]],
                ],
                'products' => [
                    'resolver' => static fn(string $reference): Product => new Product(
                        reference: $reference,
                        name: ucfirst($reference),
                        requiresShipping: $reference === 'physical',
                        price: new Price(Money::of(
                            $reference === 'physical' ? '10.00' : '7.00',
                            'EUR',
                        )),
                    ),
                ],
            ],
        ], $options);
        $this->environment = KirbyTestEnvironment::start(
            options: $mergedOptions,
            languages: $languages,
        );
        $this->kirby = $this->environment->app();
    }
}
