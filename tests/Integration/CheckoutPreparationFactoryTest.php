<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use Kirby\Cms\Files;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class CheckoutPreparationFactoryTest extends KirbyTestCase
{
    public function testMixedPurchaseUsesOneResolutionForShippingAndOrderFacts(): void
    {
        $productCalls = [];
        $quotedCheckoutContext = null;
        $quoteCalls = 0;
        $this->restart([
            'products' => ['resolver' => static function (string $reference, ProductResolutionContext $context) use (&$productCalls): Product {
                $productCalls[] = $reference;

                return new Product(
                    reference: $reference,
                    name: $context->languageCode() === 'pt' ? 'Camisola' : 'Shirt',
                    requiresShipping: $reference === 'shirt',
                    price: new Price(Money::of('16', 'EUR')),
                    productOptions: $reference === 'shirt' ? ProductFixture::singleVariant(
                        options: [new SelectedOption('size', 'Tamanho', 'large', 'Grande')],
                        price: new Price(Money::of('16', 'EUR')),
                        requiresShipping: true,
                        id: 'large-variant',
                        sku: 'SHIRT-L',
                        taxCode: new TaxCode('txcd_99999999'),
                    ) : new ProductOptions([], []),
                    description: 'Local description',
                    images: Files::factory([[
                        'filename' => 'local.jpg',
                        'url' => 'https://example.test/local.jpg',
                    ]], $context->site()),
                    sku: 'SHIRT-L',
                    metadata: ['shipping_class' => 'parcel'],
                    taxCode: new TaxCode('txcd_99999999'),
                );
            }],
            'shipping' => ['resolver' => static function (CheckoutContext $checkoutContext, ShippingContext $shipping) use (&$quotedCheckoutContext, &$quoteCalls): ShippingQuote {
                $quotedCheckoutContext = $checkoutContext;
                $quoteCalls++;

                return ShippingQuote::available([new ShippingOption('standard', 'Standard', Money::of('5', 'EUR'))]);
            }],
            'orders' => ['numberFormatter' => static fn(string $orderPageUuid): string => 'WEB-' . (new \Kirby\Uuid\Uri($orderPageUuid))->host()],
        ]);
        $user = $this->kirby->users()->create(['email' => 'buyer@example.test', 'role' => 'admin', 'password' => 'test-password-123']);
        $this->kirby->impersonate($user->id());
        $this->kirby->setCurrentLanguage('pt');
        $runtime = new RuntimeFactory($this->kirby);
        $checkoutResolver = $runtime->checkoutResolver();
        $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('shirt', 1, selectedOptions: ['size' => 'large']),
            new ProductRequest('shirt', 2, selectedOptions: ['size' => 'large']),
            new ProductRequest('digital'),
        ]));
        $orderUuid = Uuid::generate();
        $checkoutPreparationFactory = $runtime->checkoutPreparationFactory();
        $initiatingShippingSnapshot = $checkoutPreparationFactory->initiatingShippingSnapshot(
            $checkoutContext,
            $checkoutResolver->shippingContext('PT'),
        );
        $orderCreationContext = $checkoutPreparationFactory->orderCreationContext(
            orderUuid: $orderUuid,
            checkoutContext: $checkoutContext,
        );

        $this->assertSame(['shirt', 'digital'], $productCalls);
        $this->assertSame(1, $quoteCalls);
        $this->assertSame($checkoutContext, $quotedCheckoutContext);
        $this->assertCount(1, $checkoutContext->shippableItems());
        $this->assertSame($orderUuid, $orderCreationContext->uuid());
        $this->assertSame('WEB-' . $orderUuid, $orderCreationContext->orderNumber());
        $this->assertSame('pt', $orderCreationContext->languageCode());
        $this->assertSame(self::uuidString($user), $orderCreationContext->userUuid());
        $this->assertSame('64.00', (string) $orderCreationContext->subtotal()->getAmount());
        $this->assertTrue($orderCreationContext->requiresShipping());
        $this->assertTrue($initiatingShippingSnapshot?->matches($orderCreationContext));
        $this->assertSame(['PT'], $initiatingShippingSnapshot->allowedCountries());
        $line = $orderCreationContext->lineItems()[0];
        $this->assertSame('Camisola', $line->name());
        $this->assertSame('Local description', $line->description());
        $this->assertSame(['https://example.test/local.jpg'], $line->imageUrls());
        $this->assertSame('SHIRT-L', $line->sku());
        $this->assertSame('large-variant', $line->variantId());
        $this->assertEquals([new SelectedOption('size', 'Tamanho', 'large', 'Grande')], $line->options());
        $this->assertSame('txcd_99999999', $line->taxCode()?->id());
        $this->assertSame(['shipping_class' => 'parcel'], $line->metadata());
        $this->assertSame('48.00', (string) $line->subtotal()->getAmount());
    }

    public function testExactPurchasePricesWithDifferentScalesCanBeCombinedAndFrozen(): void
    {
        $this->restart([]);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => function (Money $price, ProductRequest $request): Money {
                return $request->reference() === 'digital'
                    ? Money::of('8.000', 'EUR', new CustomContext(scale: 3))
                    : $price;
            },
        ]]);
        $runtime = new RuntimeFactory($this->kirby);
        $checkoutResolver = $runtime->checkoutResolver();
        $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest('digital', 3),
            new ProductRequest('shirt'),
        ]));
        $checkoutPreparationFactory = $runtime->checkoutPreparationFactory();
        $initiatingShippingSnapshot = $checkoutPreparationFactory->initiatingShippingSnapshot(
            $checkoutContext,
            $checkoutResolver->shippingContext('PT'),
        );
        $orderCreationContext = $checkoutPreparationFactory->orderCreationContext(
            orderUuid: Uuid::generate(),
            checkoutContext: $checkoutContext,
        );

        $this->assertSame('8.00', (string) $orderCreationContext->lineItems()[0]->price()->getAmount());
        $this->assertSame('40.00', (string) $orderCreationContext->subtotal()->getAmount());
        $this->assertTrue($initiatingShippingSnapshot?->matches($orderCreationContext));
    }

    public function testStripeLineIsRetrievedOnceThenReusedWithoutReplacingLocalDescriptions(): void
    {
        $this->restart([
            'settings' => ['priceSource' => 'stripe'],
            'stripe' => ['secretKey' => 'sk_test_preparation'],
            'products' => ['resolver' => static fn(string $reference, ProductResolutionContext $context): Product => new Product(
                reference: $reference,
                name: 'Local name',
                requiresShipping: true,
                price: new StripePriceReference('price_standard'),
                description: 'Local description',
                images: Files::factory([[
                    'filename' => 'local.jpg',
                    'url' => 'https://example.test/local.jpg',
                ]], $context->site()),
            )],
        ]);
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => function (
                StripePriceReference $price,
                ProductRequest $request,
            ): StripePriceReference {
                return $request->quantity() >= 2 ? new StripePriceReference('price_preparation') : $price;
            },
        ]]);
        $client = $this->createMock(ClientInterface::class);
        // One call per resolution operation, not another for quote/snapshot creation.
        $client->expects($this->exactly(2))->method('request')->willReturn([
            json_encode([
                'id' => 'price_preparation',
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
                'tax_behavior' => 'exclusive',
                'tiers_mode' => null,
                'transform_quantity' => null,
                'product' => [
                    'id' => 'prod_preparation',
                    'object' => 'product',
                    'active' => true,
                    'name' => 'Provider name',
                    'description' => 'Provider description',
                    'images' => ['https://example.test/provider.jpg'],
                    'tax_code' => 'txcd_99999999',
                ],
            ], JSON_THROW_ON_ERROR),
            200,
            [],
        ]);
        ApiRequestor::setHttpClient($client);
        $operations = [1, 2];

        foreach ($operations as $operation) {
            $runtime = new RuntimeFactory($this->kirby);
            $checkoutResolver = $runtime->checkoutResolver();
            $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([
                new ProductRequest('shirt'),
                new ProductRequest('shirt'),
            ]));
            $checkoutPreparationFactory = $runtime->checkoutPreparationFactory();
            $initiatingShippingSnapshot = $checkoutPreparationFactory->initiatingShippingSnapshot(
                $checkoutContext,
                $checkoutResolver->shippingContext('PT'),
            );
            $orderCreationContext = $checkoutPreparationFactory->orderCreationContext(
                orderUuid: Uuid::generate(),
                checkoutContext: $checkoutContext,
            );
            $line = $orderCreationContext->lineItems()[0];
            $this->assertSame('price_preparation', $line->stripePriceId());
            $this->assertSame('prod_preparation', $line->stripeProductId());
            $this->assertSame(PriceSource::Stripe, $line->priceSource());
            $this->assertSame('25.00', (string) $line->price()->getAmount());
            $this->assertSame('50.00', (string) $line->subtotal()->getAmount());
            $this->assertSame('Local name', $line->name());
            $this->assertSame('Local description', $line->description());
            $this->assertSame(['https://example.test/local.jpg'], $line->imageUrls());
            $this->assertNull($line->taxCode());
            $this->assertTrue($initiatingShippingSnapshot?->matches($orderCreationContext));
        }
    }

    public function testDigitalCartPreparationRetainsRevisionAndSkipsShipping(): void
    {
        $this->restart([
            'settings' => ['uiMode' => 'embedded'],
            'shipping' => ['resolver' => static fn(): never => throw new \LogicException('Digital checkout must not resolve shipping.')],
        ]);
        $runtime = new RuntimeFactory($this->kirby);
        $checkoutResolver = $runtime->checkoutResolver();
        $purchaseItem = $checkoutResolver->resolveCartPurchaseItem(new ProductRequest('digital'));
        $checkoutContext = $checkoutResolver->checkoutContextFromLineItems([$checkoutResolver->checkoutLineItem($purchaseItem)], CheckoutSource::Cart);
        $checkoutPreparationFactory = $runtime->checkoutPreparationFactory();
        $initiatingShippingSnapshot = $checkoutPreparationFactory->initiatingShippingSnapshot(
            $checkoutContext,
            $checkoutResolver->shippingContext(null),
        );
        $orderCreationContext = $checkoutPreparationFactory->orderCreationContext(
            orderUuid: Uuid::generate(),
            checkoutContext: $checkoutContext,
            cartRevision: 'revision',
        );

        $this->assertFalse($orderCreationContext->requiresShipping());
        $this->assertSame(CheckoutSource::Cart, $orderCreationContext->checkoutSource());
        $this->assertSame('revision', $orderCreationContext->cartRevision());
        $this->assertSame(UiMode::Embedded, $orderCreationContext->uiMode());
        $this->assertNull($initiatingShippingSnapshot);
    }

    #[DataProvider('unavailableQuotes')]
    public function testUnavailableShippingCannotBecomeInitiatingEvidence(ShippingQuote $quote, string $code): void
    {
        $this->restart(['shipping' => ['resolver' => static fn(): ShippingQuote => $quote]]);
        $runtime = new RuntimeFactory($this->kirby);
        $checkoutResolver = $runtime->checkoutResolver();
        $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest('shirt')]));

        try {
            $runtime->checkoutPreparationFactory()->initiatingShippingSnapshot($checkoutContext, $checkoutResolver->shippingContext(null));
            $this->fail('Unavailable shipping cannot prepare an order.');
        } catch (CheckoutInputException $error) {
            $this->assertSame($code, $error->errorCode());
        }
    }

    /** @return iterable<string, array{ShippingQuote, string}> */
    public static function unavailableQuotes(): iterable
    {
        yield 'country missing' => [ShippingQuote::countryRequired(), ShippingErrorCode::COUNTRY_REQUIRED];
        yield 'unavailable' => [ShippingQuote::unavailable(), ShippingErrorCode::UNAVAILABLE];
    }

    /** @param array<string, mixed> $options */
    private function restart(array $options = []): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout' => array_replace_recursive([
                'settings' => ['currency' => 'EUR'],
                'products' => ['resolver' => static fn(string $reference): Product => new Product(
                    reference: $reference,
                    name: 'Product',
                    requiresShipping: $reference !== 'digital',
                    price: new Price(Money::of('16', 'EUR')),
                )],
                'shipping' => ['resolver' => static fn(): ShippingQuote => ShippingQuote::available([
                    new ShippingOption('standard', 'Standard', Money::of('5', 'EUR')),
                ])],
            ], $options)],
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
        );
        $this->kirby = $this->environment->app();
    }
}
