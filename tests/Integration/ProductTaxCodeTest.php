<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Kirby\Cms\Page;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogue;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeListResult;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeRecord;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\FakeTaxProvider;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class ProductTaxCodeTest extends KirbyTestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    protected function setUp(): void
    {
        parent::setUp();

        $this->restart();
    }

    #[DataProvider('omittedCodes')]
    public function testOmittedCodeNeedsNeitherCatalogueNorCredentials(?string $code): void
    {
        $page = $this->product(['taxCode' => $code]);
        $runtime = new RuntimeFactory($this->kirby);

        $this->assertNull($runtime->product($page->id())->taxCode());
        $this->assertSame([], $runtime->taxCodeCatalogue()->cached()->items());
    }

    /** @return iterable<string, array{?string}> */
    public static function omittedCodes(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'whitespace' => ['  '];
    }

    public function testMappedCodeUsesTheDefaultLanguage(): void
    {
        $this->restart(
            ['fields' => ['taxCode' => 'classification']],
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
        );
        $page = $this->product(['classification' => ' txcd_test ', 'taxCode' => 'txcd_unused']);
        $page = $page->update(['classification' => 'txcd_wrong_language'], 'pt');
        $this->kirby->setCurrentLanguage('pt');

        $product = (new RuntimeFactory($this->kirby))->product($page->id());

        $this->assertSame('txcd_test', $product->taxCode()?->id());
    }

    public function testVariantsInheritTheProductClassification(): void
    {
        $page = $this->product([
            'taxCode' => 'txcd_test',
            'options' => [
                'options' => [[
                    'id' => 'sizeOption000001',
                    'label' => 'Size',
                    'values' => [['id' => 'largeValue00001', 'label' => 'Large']],
                ]],
                'variants' => [[
                    'id' => 'largeVariant001',
                    'selectedOptions' => ['sizeOption000001' => 'largeValue00001'],
                    'enabled' => true,
                    'price' => '24',
                    'stripePriceId' => null,
                    'sku' => 'SHIRT-L',
                    'requiresShipping' => 'inherit',
                ]],
            ],
        ]);
        $checkoutLineItem = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]))->items()[0];

        $this->assertSame('largeVariant001', $checkoutLineItem->variantId());
        $this->assertSame('txcd_test', $checkoutLineItem->taxCode()?->id());
    }

    #[DataProvider('variantCodes')]
    public function testVariantClassificationMatchesThePhpProjection(?string $root, ?string $override, ?string $expected): void
    {
        $page = $this->product([
            'taxCode' => $root,
            'options' => $this->variantData($override),
        ]);
        $runtime = new RuntimeFactory($this->kirby);
        $checkoutLineItem = $runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]))->items()[0];
        $variant = $runtime->product($page->id())->variants()[0];

        $this->assertSame($expected, $checkoutLineItem->taxCode()?->id());
        $this->assertSame($expected, $variant->taxCode()?->id());
        $this->assertSame($expected, $variant->toArray()['taxCode']);
    }

    /** @return iterable<string, array{?string, ?string, ?string}> */
    public static function variantCodes(): iterable
    {
        yield 'inherit' => ['txcd_test', null, 'txcd_test'];
        yield 'override' => ['txcd_unknown', 'txcd_test', 'txcd_test'];
        yield 'empty override inherits' => ['txcd_test', '', 'txcd_test'];
        yield 'no classification' => [null, null, null];
        yield 'override without root' => [null, 'txcd_test', 'txcd_test'];
    }

    public function testClearingAnOverrideRestoresTheProductDefault(): void
    {
        $page = $this->product([
            'taxCode' => 'txcd_test',
            'options' => $this->variantData('txcd_unknown'),
        ]);
        $runtime = new RuntimeFactory($this->kirby);
        $product = $runtime->product($page->id());
        $this->assertSame('txcd_test', $product->taxCode()?->id());

        $this->assertSame('txcd_unknown', $product->variants()[0]->taxCode()?->id());

        $page = $page->update(['options' => $this->variantData(null)]);
        $this->assertSame('txcd_test', $runtime->product($page->id())->variants()[0]->taxCode()?->id());
    }

    public function testDisabledSiblingCannotBlockCatalogueReadsOrAValidPurchase(): void
    {
        $page = $this->productWithTwoVariants(smallTaxCode: 'txcd_removed', smallEnabled: false);
        $this->seedCatalogue();
        $selectedOptions = ['sizeOption000001' => 'largeValue00001'];
        $runtime = new RuntimeFactory($this->kirby);
        $product = $runtime->product($page->id());
        /** @phpstan-ignore-next-line method.notFound */
        $options = $page->options()->toProductOptions();
        $this->assertInstanceOf(ProductOptions::class, $options);
        $this->assertSame('txcd_test', $product->matchVariant($selectedOptions)?->taxCode()?->id());
        $this->assertSame('txcd_test', $options->matchVariant($selectedOptions)?->taxCode()?->id());

        $checkoutLineItem = $runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest(reference: self::uuidString($page), selectedOptions: $selectedOptions),
        ]))->items()[0];
        $this->assertSame('txcd_test', $checkoutLineItem->taxCode()?->id());

        $this->assertSame('txcd_removed', $options->toArray()['variants'][1]['taxCode']);
    }

    public function testDifferentVariantsOfOneProductHaveIndependentClassifications(): void
    {
        $page = $this->productWithTwoVariants(smallTaxCode: 'txcd_other');
        $runtime = new RuntimeFactory($this->kirby);
        $this->assertSame(['txcd_test', 'txcd_other'], array_map(
            static fn(ProductVariant $variant): ?string => $variant->taxCode()?->id(),
            $runtime->product($page->id())->variants(),
        ));
        $this->assertSame('txcd_other', $runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'smallValue00001'],
        )]))->items()[0]->taxCode()?->id());
    }

    public function testTranslationCannotReplaceVariantClassification(): void
    {
        $this->restart(languages: [
            [
                'code' => 'en',
                'default' => true,
                'locale' => 'en_US',
                'name' => 'English',
            ],
            [
                'code' => 'pt',
                'locale' => 'pt_PT',
                'name' => 'Português',
            ],
        ]);
        $page = $this->product(['options' => $this->variantData('txcd_test')]);
        $page = $page->update(['options' => $this->variantData('txcd_unknown')], 'pt');
        $this->kirby->setCurrentLanguage('pt');
        $runtime = new RuntimeFactory($this->kirby);

        $this->assertSame('txcd_test', $runtime->product($page->id())->variants()[0]->taxCode()?->id());
        $this->assertSame('txcd_test', $runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]))->items()[0]->taxCode()?->id());
    }

    public function testInactiveVariantClassificationIsRetainedButIgnored(): void
    {
        $this->restart(settings: ['automaticTax' => false]);
        $data = $this->variantData('retained_unknown_code');
        $page = $this->product(['options' => $data]);
        $runtime = new RuntimeFactory($this->kirby);

        $this->assertNull($runtime->product($page->id())->variants()[0]->taxCode());
        $this->assertNull($runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]))->items()[0]->taxCode());
        $this->assertSame(
            'retained_unknown_code',
            (new \ProgrammatorDev\StripeCheckout\Product\Internal\ProductOptionsSchema())
                ->canonical($data)
                ->variants()[0]
                ->taxCodeId(),
        );
    }

    /** @return array{options: list<array{id: string, label: string, values: list<array{id: string, label: string}>}>, variants: list<array{id: string, selectedOptions: array<string, string>, taxCode: ?string}>} */
    private function variantData(?string $code): array
    {
        return [
            'options' => [[
                'id' => 'sizeOption000001',
                'label' => 'Size',
                'values' => [[
                    'id' => 'largeValue00001',
                    'label' => 'Large',
                ]],
            ]],
            'variants' => [[
                'id' => 'largeVariant001',
                'selectedOptions' => ['sizeOption000001' => 'largeValue00001'],
                'taxCode' => $code,
            ]],
        ];
    }

    private function productWithTwoVariants(string $smallTaxCode, bool $smallEnabled = true): Page
    {
        $data = $this->variantData('txcd_test');
        $data['options'][0]['values'][] = [
            'id' => 'smallValue00001',
            'label' => 'Small',
        ];
        $data['variants'][] = [
            'id' => 'smallVariant001',
            'selectedOptions' => ['sizeOption000001' => 'smallValue00001'],
            'enabled' => $smallEnabled,
            'taxCode' => $smallTaxCode,
        ];

        return $this->product(['options' => $data]);
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('inactiveSettings')]
    public function testInactiveClassificationDoesNotValidateRetainedContent(array $settings): void
    {
        $this->restart(settings: $settings);
        $page = $this->product(['taxCode' => ['invalid'], 'stripePrice' => 'price_test']);

        $this->assertNull((new RuntimeFactory($this->kirby))->product($page->id())->taxCode());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function inactiveSettings(): iterable
    {
        yield 'Automatic Tax off' => [['automaticTax' => false]];
        yield 'Stripe Price authority' => [['priceSource' => 'stripe']];
    }

    public function testFlushingTheCatalogueDoesNotBlockCartReadsOrQuantityChanges(): void
    {
        $page = $this->product(['taxCode' => 'txcd_test']);
        $this->seedCatalogue();
        $cart = (new RuntimeFactory($this->kirby))->cart();
        $this->assertNotNull($cart);
        $cart->add($page->id());
        $this->kirby->cache(self::PREFIX . '.taxCodes')->flush();

        $cart = (new RuntimeFactory($this->kirby))->cart();
        $this->assertNotNull($cart);
        $this->assertSame('txcd_test', $cart->items()[0]->product()?->taxCode()?->id());
        $cart->update($cart->items()[0]->id(), 2);
        $this->assertSame('32.00', (string) $cart->subtotal()?->getAmount());
    }

    public function testCredentialRotationDoesNotRequireRefreshingTheCatalogue(): void
    {
        $secretKey = 'sk_test_product_tax';
        $this->restart(secretKey: $secretKey);
        $page = $this->product(['taxCode' => 'txcd_test']);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('request');
        ApiRequestor::setHttpClient($client);
        $this->seedCatalogue($secretKey);
        $this->assertSame('txcd_test', (new RuntimeFactory($this->kirby))->product($page->id())->taxCode()?->id());

        // Keep the same content and cache root while changing only the credentials.
        $rotatedSecretKey = 'sk_test_rotated_product_tax';
        $this->kirby = $this->kirby->clone([
            'options' => [self::PREFIX => ['stripe' => ['secretKey' => $rotatedSecretKey]]],
        ]);
        $runtime = new RuntimeFactory($this->kirby);

        $product = $runtime->product($page->id());
        $this->assertSame('Tax product', $product->name());
        $this->assertFalse($product->requiresShipping());

        $this->assertSame('txcd_test', $product->taxCode()?->id());
    }

    #[DataProvider('customVariantCodes')]
    public function testCustomResolverSuppliesTheEffectiveVariantTaxCode(?string $variantTaxCodeId): void
    {
        $this->restart(['resolver' => static fn(string $reference): Product => new Product(
            reference: $reference,
            name: 'Custom shirt',
            productOptions: ProductFixture::singleVariant(
                options: [new SelectedOption('size', 'Size', 'large', 'Large')],
                price: new Price(Money::of('16', 'EUR')),
                requiresShipping: false,
                id: 'large-variant',
                taxCode: $variantTaxCodeId === null ? null : new TaxCode($variantTaxCodeId),
            ),
            taxCode: new TaxCode('txcd_test'),
        )]);
        $runtime = new RuntimeFactory($this->kirby);
        $selectedOptions = ['size' => 'large'];
        $product = $runtime->product('external:42');
        $variant = $product->matchVariant($selectedOptions);
        $checkoutLineItem = $runtime->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest(reference: 'external:42', selectedOptions: $selectedOptions),
        ]))->items()[0];

        $this->assertSame('txcd_test', $product->taxCode()?->id());
        $this->assertNotNull($variant);
        $this->assertSame($variantTaxCodeId, $variant->taxCode()?->id());
        $this->assertSame($variantTaxCodeId, $checkoutLineItem->taxCode()?->id());
    }

    /** @return iterable<string, array{?string}> */
    public static function customVariantCodes(): iterable
    {
        yield 'variant classification' => ['txcd_other'];
        yield 'Stripe preset despite product default' => [null];
    }

    /** @param array<string, mixed> $content */
    private function product(array $content = []): Page
    {
        return $this->kirby->site()->createChild([
            'slug' => 'tax-product',
            'template' => 'default',
            'content' => [
                'title' => 'Tax product',
                'price' => '16',
                ...$content,
            ],
        ])->changeStatus('listed');
    }

    private function seedCatalogue(?string $secretKey = null): FakeTaxProvider
    {
        $provider = new FakeTaxProvider(pages: [
            'first' => new TaxCodeListResult([
                new TaxCodeRecord('txcd_test', 'Test category', 'Test description'),
                new TaxCodeRecord('txcd_other', 'Other category', ''),
            ], false),
        ]);
        $this->catalogue($provider, $secretKey)->refresh();

        return $provider;
    }

    private function catalogue(FakeTaxProvider $provider, ?string $secretKey = null): TaxCodeCatalogue
    {
        // Seed the runtime's credential namespace with an explicit offline fake.
        $stripe = new StripeConfiguration(secretKey: $secretKey, publishableKey: null, webhookSecret: null);

        return new TaxCodeCatalogue(
            cache: $this->kirby->cache(self::PREFIX . '.taxCodes'),
            provider: $provider,
            cacheKey: $secretKey === null ? 'unconfigured' : $stripe->secretKeyFingerprint('tax-codes'),
        );
    }

    /**
     * @param array<string, mixed> $products
     * @param array<string, mixed> $settings
     * @param list<array<string, mixed>>|null $languages
     */
    private function restart(array $products = [], array $settings = [], ?array $languages = null, ?string $secretKey = null): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                    'automaticTax' => true,
                    ...$settings,
                ],
                'products' => $products,
                'stripe' => ['secretKey' => $secretKey],
            ],
        ], languages: $languages);
        $this->kirby = $this->environment->app();
    }
}
