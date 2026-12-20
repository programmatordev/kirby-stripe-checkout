<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Closure;
use Kirby\Exception\PermissionException;
use Kirby\Form\Form;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
use ProgrammatorDev\StripeCheckout\Kirby\StripePriceField;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;

final class StripePriceFieldTest extends KirbyTestCase
{
    public function testProductAndVariantReadStripeAmountsFromTheCatalogueOnDemand(): void
    {
        $page = $this->restartWithStripePriceField()->update([
            'stripePrice' => 'price_canvas',
            'options' => [
                'options' => [[
                    'id' => 'size',
                    'label' => 'Size',
                    'values' => [['id' => 'small', 'label' => 'Small'], ['id' => 'large', 'label' => 'Large']],
                ]],
                'variants' => [
                    ['id' => 'smallVariant', 'selectedOptions' => ['size' => 'small'], 'enabled' => true],
                    ['id' => 'largeVariant', 'selectedOptions' => ['size' => 'large'], 'enabled' => true, 'stripePriceId' => 'price_missing'],
                ],
            ],
        ])->changeStatus('listed');
        $this->seedCatalogue();

        $product = (new RuntimeFactory($this->kirby))->product($page->id());
        $this->assertSame('16.00', (string) $product->price()?->getAmount());
        $this->assertSame('price_canvas', $product->stripePrice()?->priceId());
        $this->assertSame('16.00', (string) $product->matchVariant(['size' => 'small'])?->price()?->getAmount());
        $large = $product->matchVariant(['size' => 'large']);
        $this->assertNotNull($large);
        $this->assertFalse($large->requiresShipping());

        $this->expectException(InvalidProductException::class);
        $large->price();
    }

    public function testStoresAnOpaquePriceReferenceBeforeAuthoritativeResolution(): void
    {
        $page = $this->restartWithStripePriceField();
        $priceId = 'price.reference-' . str_repeat('p', 3000);
        $form = Form::for($page)->fill(['price' => $priceId]);

        $this->assertSame($priceId, $form->toStoredValues()['price']);
    }

    public function testFieldConvertsItsStoredIdToCachedProductStripePrice(): void
    {
        $page = $this->restartWithStripePriceField();
        $this->seedCatalogue();

        /** @phpstan-ignore-next-line method.nonObject, method.notFound */
        $price = $page->price()->toProductStripePrice();

        $this->assertInstanceOf(StripePrice::class, $price);
        $this->assertSame('price_canvas', $price->priceId());
        $this->assertSame('prod_canvas', $price->productId());
        $this->assertSame('Canvas bag', $price->name());
        $this->assertSame('16.00', $price->price()->getAmount()->toString());
        $this->assertSame('EUR', $price->price()->getCurrency()->getCurrencyCode());
        $this->assertSame(['https://example.test/canvas.jpg'], $price->images());
    }

    public function testEmptyFieldConvertsToNull(): void
    {
        $page = $this->restartWithStripePriceField()->update(['price' => '']);

        /** @phpstan-ignore-next-line method.nonObject, method.notFound */
        $price = $page->price()->toProductStripePrice();

        $this->assertNull($price);
    }

    public function testProductOptionsExposeResolvedStripePricesExclusively(): void
    {
        $page = $this->restartWithStripePriceField()->update([
            'variants' => [
                'options' => [[
                    'id' => 'sizeOption000001',
                    'label' => 'Size',
                    'values' => [[
                        'id' => 'smallValue00001',
                        'label' => 'Small',
                    ]],
                ]],
                'variants' => [[
                    'id' => 'smallVariant001',
                    'selectedOptions' => [
                        'sizeOption000001' => 'smallValue00001',
                    ],
                    'enabled' => true,
                    'sku' => 'BAG-S',
                    'price' => null,
                    'stripePriceId' => 'price_canvas',
                    'taxCode' => 'retained_local_code',
                    'requiresShipping' => 'no',
                ]],
            ],
        ]);
        $this->seedCatalogue([$this->priceItem(taxCode: 'txcd_stripe')]);

        /** @var ProductOptions $options */
        /** @phpstan-ignore-next-line method.nonObject, method.notFound */
        $options = $page->variants()->toProductOptions();
        $variant = $options->variants()[0];
        $stripePrice = $variant->stripePrice();

        $this->assertSame('16.00', (string) $variant->price()?->getAmount());
        $this->assertNull($variant->taxCode());
        $this->assertInstanceOf(StripePrice::class, $stripePrice);
        $this->assertSame('price_canvas', $stripePrice->priceId());
        $this->assertSame('txcd_stripe', $stripePrice->taxCode());
        $this->assertSame('16.00', $stripePrice->price()->getAmount()->toString());
        $variantData = $variant->toArray();
        $stripePriceData = $variantData['stripePrice'];
        $this->assertSame('16.00', $variantData['price']['amount'] ?? null);
        $this->assertIsArray($stripePriceData);
        $this->assertSame('16.00', $stripePriceData['price']['amount']);
    }

    public function testReusingACustomProductKeepsVariantPricesLocalToEachCatalogueRead(): void
    {
        $catalogueProduct = new Product(
            reference: 'catalogue:bag',
            name: 'Canvas bag',
            productOptions: ProductFixture::singleVariant(
                options: [new SelectedOption('size', 'Size', 'small', 'Small')],
                price: new StripePriceReference('price_canvas'),
                requiresShipping: false,
                id: 'smallVariant',
            ),
        );
        $this->restartWithStripePriceField(resolver: static fn(): Product => $catalogueProduct);
        $this->seedCatalogue();

        $runtime = new RuntimeFactory($this->kirby);
        $selectedOptions = ['size' => 'small'];
        $product = $runtime->product('catalogue:bag');
        $variant = $product->matchVariant($selectedOptions);
        $this->assertNotNull($variant);
        $this->assertSame('16.00', (string) $variant->price()?->getAmount());

        $this->seedCatalogue([$this->priceItem(minorAmount: 1800)]);
        $refreshedProduct = $runtime->product('catalogue:bag');
        $this->assertSame('18.00', (string) $refreshedProduct->matchVariant($selectedOptions)?->price()?->getAmount());
        $this->assertSame('16.00', (string) $product->matchVariant($selectedOptions)?->price()?->getAmount());
        $this->assertSame([
            'priceId' => 'price_canvas',
            'productId' => 'prod_canvas',
            'name' => 'Canvas bag',
            'price' => [
                'amount' => '16.00',
                'currency' => 'EUR',
            ],
            'taxBehavior' => 'exclusive',
            'description' => null,
            'images' => ['https://example.test/canvas.jpg'],
            'nickname' => 'Standard',
            'taxCode' => null,
        ], $variant->toArray()['stripePrice']);
    }

    public function testUnavailableStoredPriceCannotBeConverted(): void
    {
        $page = $this->restartWithStripePriceField()->update([
            'price' => 'price_missing',
        ]);
        $this->seedCatalogue();

        try {
            /** @phpstan-ignore-next-line method.nonObject, method.notFound */
            $page->price()->toProductStripePrice();
            $this->fail('The unavailable Stripe Price was accepted.');
        } catch (InvalidProductException $error) {
            $this->assertSame('product.stripe_price_unavailable', $error->errorCode());
        }
    }

    public function testFieldStoresOneScalarPriceIdAndPreservesCachedSelectionDetails(): void
    {
        $page = $this->restartWithStripePriceField();
        $this->seedCatalogue();
        $field = Form::for($page)->fields()->field('price');
        /** @var array{selected: array{info: string, text: string}, catalogue: array{status: string}} $props */
        $props = $field->toArray();

        $this->assertInstanceOf(StripePriceField::class, $field);
        $this->assertSame('price_canvas', $field->toStoredValue());
        $this->assertSame('price_canvas', $field->toFormValue());
        $this->assertSame('Canvas bag (Standard)', $props['selected']['text']);
        $this->assertSame('16.00 EUR', $props['selected']['info']);
        $this->assertSame('ready', $props['catalogue']['status']);
    }

    public function testStoredPriceSurvivesWhenItIsMissingFromTheCatalogue(): void
    {
        $page = $this->restartWithStripePriceField();
        $field = Form::for($page)->fields()->field('price');
        /** @var array{selected: array{id: string, unavailable: bool}} $props */
        $props = $field->toArray();

        $this->assertSame('price_canvas', $props['selected']['id']);
        $this->assertTrue($props['selected']['unavailable']);
    }

    public function testInactiveSourceHydratesTheValueFromTheExistingCatalogue(): void
    {
        $page = $this->restartWithStripePriceField(sourceInactive: true);
        $this->seedCatalogue();
        $field = Form::for($page)->fields()->field('price');
        /** @var array{disabled: bool, sourceInactive: bool, selected: array{id: string, info: string, text: string}, catalogue: array{status: string}} $props */
        $props = $field->toArray();

        $this->assertTrue($props['disabled']);
        $this->assertTrue($props['sourceInactive']);
        $this->assertSame('price_canvas', $props['selected']['id']);
        $this->assertSame('Canvas bag (Standard)', $props['selected']['text']);
        $this->assertSame('16.00 EUR', $props['selected']['info']);
        $this->assertSame('ready', $props['catalogue']['status']);
    }

    public function testInactiveSourcePreservesTheValueWhenTheCatalogueIsEmpty(): void
    {
        $page = $this->restartWithStripePriceField(sourceInactive: true);
        $field = Form::for($page)->fields()->field('price');
        /** @var array{disabled: bool, sourceInactive: bool, selected: array{id: string, unavailable: bool}, catalogue: array{status: string}} $props */
        $props = $field->toArray();

        $this->assertTrue($props['disabled']);
        $this->assertTrue($props['sourceInactive']);
        $this->assertSame('price_canvas', $props['selected']['id']);
        $this->assertFalse($props['selected']['unavailable']);
        $this->assertSame('empty', $props['catalogue']['status']);
    }

    public function testFieldApiSearchesCachedPricesWithoutARequestToStripe(): void
    {
        $this->restartWithStripePriceField();
        $this->seedCatalogue();
        /** @var array{data: list<array{id: string}>, pagination: array{total: int}, catalogue: array{status: string}} $response */
        $response = $this->kirby->api()->call(
            'pages/product/fields/price',
            'GET',
            ['query' => ['search' => 'canvas']],
        );

        $this->assertSame('price_canvas', $response['data'][0]['id'] ?? null);
        $this->assertSame(1, $response['pagination']['total']);
        $this->assertSame('ready', $response['catalogue']['status']);
    }

    public function testEmptyPickerResponsesPreservePanelPagination(): void
    {
        $this->restartWithStripePriceField();
        $this->seedCatalogue([]);
        $responses = [
            StripePriceField::apiResponse($this->kirby, null, 99, false),
            StripePriceField::pickerResponse($this->kirby, 'products', null, null, 99),
            StripePriceField::pickerResponse($this->kirby, 'prices', 'prod_missing', null, 99),
        ];

        foreach ($responses as $response) {
            $this->assertSame([], $response['data']);
            $this->assertSame([
                'limit' => 20,
                'page' => 1,
                'pages' => 1,
                'total' => 0,
            ], $response['pagination']);
        }
    }

    public function testFieldApiListsProductsBeforeTheirPrices(): void
    {
        $this->restartWithStripePriceField();
        $this->seedCatalogue([
            $this->priceItem(),
            $this->priceItem(
                priceId: 'price_canvaslarge',
                nickname: 'Large',
                minorAmount: 2400,
            ),
            $this->priceItem(
                priceId: 'price_poster',
                productId: 'prod_poster',
                name: 'Poster',
                nickname: null,
                minorAmount: 2500,
                images: [],
            ),
        ]);
        /** @var array{data: list<array{id: string, info: string, image: array<string, string>}>, pagination: array{total: int}} $products */
        $products = $this->kirby->api()->call(
            'pages/product/fields/price',
            'GET',
            ['query' => ['view' => 'products']],
        );
        /** @var array{data: list<array{id: string, info: string, text: string, image: array<string, string>, selected: array{text: string}}>, pagination: array{total: int}} $prices */
        $prices = $this->kirby->api()->call(
            'pages/product/fields/price',
            'GET',
            ['query' => ['view' => 'prices', 'product' => 'prod_canvas']],
        );

        $this->assertSame(2, $products['pagination']['total']);
        $this->assertSame('prod_canvas', $products['data'][0]['id']);
        $this->assertSame('2 eligible Prices', $products['data'][0]['info']);
        $this->assertSame('https://example.test/canvas.jpg', $products['data'][0]['image']['src']);
        $this->assertSame('pattern', $products['data'][1]['image']['back']);
        $this->assertSame(2, $prices['pagination']['total']);
        $this->assertSame('Standard', $prices['data'][0]['text']);
        $this->assertSame('16.00 EUR', $prices['data'][0]['info']);
        $this->assertSame('https://example.test/canvas.jpg', $prices['data'][0]['image']['src']);
        $this->assertSame(
            'Canvas bag (Standard)',
            $prices['data'][0]['selected']['text'],
        );
    }

    public function testFieldApiHydratesOneSavedSelectionFromCache(): void
    {
        $this->restartWithStripePriceField();
        $this->seedCatalogue();
        /** @var array{data: list<array{id: string, info: string, text: string}>, pagination: array{total: int}} $response */
        $response = $this->kirby->api()->call(
            'pages/product/fields/price',
            'GET',
            ['query' => ['view' => 'selected', 'price' => 'price_canvas']],
        );

        $this->assertSame(1, $response['pagination']['total']);
        $this->assertSame('price_canvas', $response['data'][0]['id']);
        $this->assertSame('Canvas bag (Standard)', $response['data'][0]['text']);
        $this->assertSame('16.00 EUR', $response['data'][0]['info']);
    }

    public function testOptionsFieldReusesTheSameCatalogueEndpointForVariantPrices(): void
    {
        $page = $this->restartWithStripePriceField();
        $this->seedCatalogue();
        $options = Form::for($page)->fields()->field('variants')->toArray();
        /** @var array{data: list<array{id: string}>} $response */
        $response = $this->kirby->api()->call(
            'pages/product/fields/variants/prices',
            'GET',
            ['query' => [
                'view' => 'selected',
                'prices' => 'price_canvas,price_missing',
            ]],
        );

        $this->assertTrue($options['pricesReadable'] ?? false);
        $this->assertSame('price_canvas', $response['data'][0]['id'] ?? null);
    }

    public function testPermissionDenialDisablesTheFieldAndBlocksItsApi(): void
    {
        $page = $this->restartWithStripePriceField(false);
        $field = Form::for($page)->fields()->field('price');

        $this->assertTrue($field->toArray()['disabled']);

        $this->expectException(PermissionException::class);
        $this->kirby->api()->call('pages/product/fields/price', 'GET');
    }

    public function testFailedExplicitRefreshReturnsARecoverableErrorState(): void
    {
        $this->restartWithStripePriceField();
        /** @var array{data: list<mixed>, catalogue: array{status: string, error: string}} $response */
        $response = $this->kirby->api()->call(
            'pages/product/fields/price',
            'POST',
        );

        $this->assertSame('error', $response['catalogue']['status']);
        $this->assertSame('prices.refresh_failed', $response['catalogue']['error']);
        $this->assertSame([], $response['data']);
    }

    public function testInvalidUtf8PriceIdCannotBeStored(): void
    {
        $page = $this->restartWithStripePriceField();
        $form = Form::for($page)->fill(['price' => "invalid\xff"]);

        $this->expectException(\Kirby\Exception\InvalidArgumentException::class);
        $form->toStoredValues();
    }

    private function restartWithStripePriceField(
        ?bool $pricesRead = null,
        bool $sourceInactive = false,
        ?Closure $resolver = null,
    ): \Kirby\Cms\Page {
        $template = $sourceInactive ? 'inactive-price-product' : 'price-product';
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: [
                'api.allowImpersonation' => true,
                'programmatordev.stripe-checkout' => [
                    'products' => ['resolver' => $resolver],
                    'settings' => [
                        'currency' => 'EUR',
                        'defaultRequiresShipping' => false,
                        'priceSource' => 'stripe',
                    ],
                    'stripe' => [
                        'secretKey' => 'sk_test_example',
                    ],
                ],
            ],
            beforeApp: static function (TestWorkspace $workspace) use ($sourceInactive, $template): void {
                $workspace->writePageBlueprint($template, [
                    'title' => 'Price product',
                    'fields' => [
                        'price' => [
                            'label' => 'Price',
                            'disabled' => $sourceInactive,
                            'sourceInactive' => $sourceInactive,
                            'type' => 'stripe-checkout-price',
                        ],
                        'variants' => [
                            'currency' => 'EUR',
                            'priceSource' => 'stripe',
                            'type' => 'stripe-checkout-options',
                        ],
                    ],
                ]);
            },
            roles: $pricesRead === null ? null : [[
                'name' => 'price-editor',
                'permissions' => [
                    'access' => ['panel' => true],
                    'programmatordev.stripe-checkout' => [
                        'prices.read' => $pricesRead,
                    ],
                ],
            ]],
            users: $pricesRead === null ? null : [[
                'id' => 'price-editor',
                'email' => 'price-editor@example.com',
                'role' => 'price-editor',
            ]],
            impersonate: $pricesRead === null ? 'kirby' : 'price-editor',
        );
        $this->kirby = $this->environment->app();

        return $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => $template,
            'content' => [
                'title' => 'Product',
                'price' => 'price_canvas',
                'variants' => [
                    'options' => [],
                    'variants' => [],
                ],
            ],
        ]);
    }

    /** @param list<array<string, mixed>>|null $items */
    private function seedCatalogue(?array $items = null): void
    {
        $stripe = new StripeConfiguration(secretKey: 'sk_test_example', publishableKey: null, webhookSecret: null);
        $cacheKey = $stripe->secretKeyFingerprint('prices') . '-eur';
        $this->kirby->cache('programmatordev.stripe-checkout.prices')->set($cacheKey, [
            'error' => null,
            'failedAt' => null,
            'refreshedAt' => time(),
            'items' => $items ?? [$this->priceItem()],
        ]);
    }

    /**
     * @param list<string> $images
     * @return array<string, mixed>
     */
    private function priceItem(
        string $priceId = 'price_canvas',
        string $productId = 'prod_canvas',
        string $name = 'Canvas bag',
        ?string $nickname = 'Standard',
        int $minorAmount = 1600,
        array $images = ['https://example.test/canvas.jpg'],
        ?string $taxCode = null,
    ): array {
        return [
            'priceId' => $priceId,
            'productId' => $productId,
            'name' => $name,
            'currency' => 'EUR',
            'minorAmount' => $minorAmount,
            'taxBehavior' => 'exclusive',
            'description' => null,
            'images' => $images,
            'nickname' => $nickname,
            'taxCode' => $taxCode,
        ];
    }
}
