<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Kirby\Cms\App;
use Kirby\Cms\File;
use Kirby\Cms\Page;
use Kirby\Data\Yaml;
use Kirby\Filesystem\F;
use Kirby\Toolkit\A;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Exception\CartException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartResponseMapper;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductNotFoundException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductPriceSourceMismatchException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;

final class ProductResolverTest extends KirbyTestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    protected function setUp(): void
    {
        parent::setUp();

        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
            ],
        ]);
    }

    public function testDefaultResolverUsesKirbyLocatorsAndCanonicalizesThePageReference(): void
    {
        $page = $this->publishedProduct('simple-product', [
            'title' => 'Simple product',
            'price' => '16',
            'requiresShipping' => 'yes',
            'sku' => 'SIMPLE-1',
        ]);
        $pageUuid = self::uuidString($page);
        $references = [$page->id(), $pageUuid];
        $plugin = $this->stripeCheckout();

        foreach ($references as $reference) {
            $product = $plugin->product($reference);

            $this->assertSame($pageUuid, $product->reference());
            $this->assertSame('Simple product', $product->name());
            $this->assertTrue($product->requiresShipping());
            $this->assertSame('SIMPLE-1', $product->sku());
            $price = $product->price();
            $this->assertInstanceOf(Money::class, $price);
            $this->assertSame('16.00', $price->getAmount()->toString());
        }

        $unlisted = $this->kirby->site()->createChild([
            'slug' => 'unlisted-product',
            'template' => 'default',
            'content' => [
                'title' => 'Unlisted product',
                'price' => '8',
                'requiresShipping' => 'no',
            ],
        ])->changeStatus('unlisted');

        $this->assertSame(
            self::uuidString($unlisted),
            $plugin->product($unlisted->id())
                ->reference(),
        );
    }

    public function testPageAndSiteReadsUseTheSameCatalogueWithoutRunningPurchaseHooks(): void
    {
        $this->restart([self::PREFIX => [
            'settings' => ['currency' => 'EUR'],
            'products' => ['resolver' => static fn(): Product => new Product(
                reference: 'catalogue:external',
                name: 'External product',
                requiresShipping: true,
                price: new Price(Money::of('12', 'EUR')),
            )],
        ]]);
        $page = $this->publishedProduct('external', ['title' => 'Local title']);
        $this->kirby->extend(['hooks' => [
            self::PREFIX . '.purchase.validate' => function (): never {
                throw new ProductUnavailableException();
            },
            self::PREFIX . '.purchase.price' => function (): never {
                throw new ProductUnavailableException();
            },
        ]]);

        /** @phpstan-ignore-next-line method.notFound */
        $product = $page->toProduct();
        $this->assertInstanceOf(Product::class, $product);
        $this->assertSame('catalogue:external', $product->reference());
        $this->assertEquals($product, $this->stripeCheckout()->product($page->id()));

        $this->expectException(ProductUnavailableException::class);
        (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest($product->reference())]));
    }

    public function testLongVariantTextSurvivesCheckoutAndOrderStorage(): void
    {
        $sku = str_repeat('A', 501);
        $name = str_repeat('é', 251);
        $valueName = str_repeat('大', 2050);
        $page = $this->publishedProduct('shirt', [
            'title' => $name,
            'options' => self::variantFixture(
                largeSku: $sku,
                largePrice: '24.' . str_repeat('0', 500),
                largeLabel: $valueName,
            ),
        ]);
        $checkoutResolver = (new RuntimeFactory($this->kirby))->checkoutResolver();
        $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]));
        $snapshot = InitiatingLineItemSnapshot::fromCheckoutLineItem($checkoutContext->items()[0]);
        $restored = InitiatingLineItemSnapshot::fromArray($snapshot->toArray());

        $this->assertSame($name, $restored->name());
        $this->assertSame($valueName, $restored->options()[0]->valueName());
        $this->assertSame($sku, $restored->sku());
        $this->assertSame('24.00', (string) $restored->price()->getAmount());
    }

    public function testVariantCanSupplyMissingBaseValuesWithoutInheritingTheProductSku(): void
    {
        $this->restart([self::PREFIX => ['settings' => ['currency' => 'EUR']]]);
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'sku' => 'BASE',
            'stripePrice' => 'inactive',
            'options' => self::variantFixture(largeSku: null),
        ]);

        /** @phpstan-ignore-next-line method.notFound */
        $product = $page->toProduct();
        $this->assertInstanceOf(Product::class, $product);
        $this->assertNull($product->price());
        $this->assertNull($product->requiresShipping());
        $this->assertNull($product->sku());
        $checkoutResolver = (new RuntimeFactory($this->kirby))->checkoutResolver();
        $checkoutLineItem = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: $product->reference(),
            selectedOptions: ['sizeOption000001' => 'largeValue00001'],
        )]))->items()[0];

        $this->assertTrue($checkoutLineItem->requiresShipping());
        $this->assertSame('24.00', (string) $checkoutLineItem->price()->getAmount());
        $this->assertNull($checkoutLineItem->sku());
        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.selected_options_invalid');
        $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest($product->reference())]));
    }

    #[DataProvider('unusedKirbyPrices')]
    public function testVariantPurchaseIgnoresInvalidUnusedPrices(string $basePrice, ?string $smallPrice): void
    {
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'price' => $basePrice,
            'options' => self::variantFixture(smallPrice: $smallPrice),
        ]);
        $selectedOptions = ['sizeOption000001' => 'largeValue00001'];
        $product = $this->stripeCheckout()->product($page->id());
        $this->assertSame('24.00', (string) $product->matchVariant($selectedOptions)?->price()?->getAmount());

        $checkoutLineItem = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: $product->reference(),
            selectedOptions: $selectedOptions,
        )]))->items()[0];
        $this->assertSame('24.00', (string) $checkoutLineItem->price()->getAmount());
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function unusedKirbyPrices(): iterable
    {
        yield 'disabled sibling' => ['20', '10.001'];
        yield 'overridden base' => ['10.001', '20'];
    }

    public function testInvalidInheritedPriceFailsWhenTheVariantPriceIsRead(): void
    {
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'price' => '20.001',
            'options' => self::variantFixture(largePrice: null),
        ]);
        $product = $this->stripeCheckout()->product($page->id());
        $variant = $product->matchVariant(['sizeOption000001' => 'largeValue00001']);
        $this->assertNotNull($variant);
        $this->assertTrue($variant->requiresShipping());

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.price_invalid');
        $variant->price();
    }

    public function testInvalidVariantPriceCannotFallBackToTheBasePriceForPurchase(): void
    {
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'price' => '20',
            'options' => self::variantFixture(largePrice: '24.001'),
        ]);
        $selectedOptions = ['sizeOption000001' => 'largeValue00001'];
        $cart = $this->stripeCheckout()->cart();
        $this->assertNotNull($cart);

        try {
            $cart->add($page->id(), options: $selectedOptions);
            $this->fail('The Cart accepted a fractional cent.');
        } catch (CartException $error) {
            $this->assertSame('cart.product_unavailable', $error->errorCode());
            $this->assertTrue($this->stripeCheckout()->cart()?->isEmpty());
        }

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.price_invalid');
        (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
            reference: self::uuidString($page),
            selectedOptions: $selectedOptions,
        )]));
    }

    /** @param array<string, string> $content */
    #[DataProvider('missingPurchaseFacts')]
    public function testIncompleteCatalogueValuesAreRejectedAtPurchase(array $content, string $errorCode): void
    {
        $this->restart([self::PREFIX => ['settings' => ['currency' => 'EUR']]]);
        $page = $this->publishedProduct('incomplete', ['title' => 'Incomplete', ...$content]);
        $product = $this->stripeCheckout()->product($page->id());
        $this->assertSame('Incomplete', $product->name());

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage($errorCode);
        (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest($product->reference())]));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function missingPurchaseFacts(): iterable
    {
        yield 'price' => [['requiresShipping' => 'no'], 'product.price_missing'];
        yield 'shipping' => [['price' => '12'], 'product.shipping_missing'];
    }

    public function testProductResolutionRequiresACanonicalPageUuid(): void
    {
        $this->restart([
            'content.uuid' => false,
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
            ],
        ]);
        $page = $this->publishedProduct('without-uuid', [
            'title' => 'Product without UUID',
            'price' => '16',
        ]);

        $this->expectException(ProductNotFoundException::class);
        $this->stripeCheckout()->product($page->id());
    }

    public function testVariantResolutionUsesTechnicalFactsAndLocalizedLabels(): void
    {
        $page = $this->createMultilingualShirt(smallLabel: 'Pequeno');
        $this->kirby->setCurrentLanguage('pt');
        $product = $this->stripeCheckout()->product($page->id());

        $this->assertSame('Camisola', $product->name());
        $this->assertNull($product->sku());
        $this->assertSame('20.00', (string) $product->price()?->getAmount());
        $this->assertNull($product->matchVariant([]));
        $this->assertNull($product->matchVariant(['sizeOption000001' => 'smallValue00001']));
        $this->assertNull($product->matchVariant(['sizeOption000001' => 'unknownValue0001']));

        /** @phpstan-ignore-next-line method.notFound */
        $fieldView = $page->options()->toProductOptions();

        $this->assertInstanceOf(ProductOptions::class, $fieldView);
        $this->assertSame('Tamanho', $product->options()[0]->name());
        $this->assertEquals($product->options(), $fieldView->options());
        $this->assertEquals($product->variants(), $fieldView->variants());
        $smallVariant = $product->variants()[0];
        $largeVariant = $product->variants()[1];

        $smallPrice = $smallVariant->price();
        $this->assertInstanceOf(Money::class, $smallPrice);
        $this->assertSame('20.00', $smallPrice->getAmount()->toString());
        $this->assertNull($smallVariant->stripePrice());
        $this->assertFalse($smallVariant->requiresShipping());

        $this->assertSame('SHIRT-L', $largeVariant->sku());
        $variantPrice = $largeVariant->price();
        $this->assertInstanceOf(Money::class, $variantPrice);
        $this->assertSame('24.00', $variantPrice->getAmount()->toString());
        $this->assertNull($largeVariant->stripePrice());
        $this->assertTrue($largeVariant->requiresShipping());
        $this->assertSame(
            'largeVariant001',
            $product->matchVariant(['sizeOption000001' => 'largeValue00001'])?->id(),
        );
    }

    public function testCartPriceHooksReceiveTheSelectedVariantAndKeepItsCataloguePrice(): void
    {
        $page = $this->createMultilingualShirt('Pequeno');
        $this->kirby->setCurrentLanguage('pt');
        $this->kirby->extend(['hooks' => [
            self::PREFIX . '.purchase.price' => function (
                Money $price,
                Product $product,
                ProductVariant $variant,
                ProductResolutionContext $context,
            ): Money {
                if ($context->languageCode() === 'pt' && $product->name() === 'Camisola' && $variant->sku() === 'SHIRT-L') {
                    return $price->minus(Money::of('4', 'EUR'));
                }

                return $price;
            },
        ]]);
        $cart = $this->stripeCheckout()->cart();
        $this->assertNotNull($cart);
        $cart->add($page->id(), quantity: 2, options: ['sizeOption000001' => 'largeValue00001']);
        $item = $cart->items()[0];
        $this->assertSame('24.00', (string) $item->variant()?->price()?->getAmount());
        $this->assertSame('20.00', (string) $item->price()?->getAmount());
        $this->assertSame('40.00', (string) $item->subtotal()?->getAmount());
        $this->assertSame('SHIRT-L', $item->sku());
        $this->assertTrue($item->requiresShipping());
        $this->assertSame('Grande', $item->options()[0]->valueName());
    }

    public function testExplicitlyTranslatedOptionsKeepDefaultLanguageVariants(): void
    {
        $page = $this->createMultilingualShirt(smallLabel: '');
        $this->kirby->setCurrentLanguage('en');
        /** @phpstan-ignore-next-line method.notFound */
        $view = $page->content('pt')->get('options')->toProductOptions();

        $this->assertInstanceOf(ProductOptions::class, $view);
        $this->assertSame('Tamanho', $view->options()[0]->name());
        $this->assertSame('Small', $view->options()[0]->values()[0]->name());
        $this->assertSame('Grande', $view->options()[0]->values()[1]->name());
        $this->assertFalse($view->variants()[0]->enabled());

        $largeVariant = $view->matchVariant(['sizeOption000001' => 'largeValue00001']);
        $this->assertNotNull($largeVariant);
        $this->assertSame('largeVariant001', $largeVariant->id());
        $this->assertSame('SHIRT-L', $largeVariant->sku());
        $this->assertSame('24.00', $largeVariant->price()?->getAmount()->toString());
        $this->assertTrue($largeVariant->requiresShipping());
    }

    public function testProductOptionsFieldConverterUsesTheCallingField(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
                'products' => [
                    'fields' => ['options' => 'variants'],
                ],
            ],
        ]);
        $page = $this->publishedProduct('custom-options-field', [
            'title' => 'Custom options field',
            'price' => '20',
            'variants' => self::variantFixture(),
        ]);

        /** @phpstan-ignore-next-line method.notFound */
        $fieldView = $page->variants()->toProductOptions();
        $configuredView = $this->stripeCheckout()->product($page->id());

        $this->assertInstanceOf(ProductOptions::class, $fieldView);
        $this->assertEquals($configuredView->variants(), $fieldView->variants());
        $this->assertSame('Size', $fieldView->options()[0]->name());

        /** @phpstan-ignore-next-line method.notFound */
        $this->assertSame([], $page->options()->toProductOptions()->options());
    }

    public function testProductOptionsFieldConverterRequiresAPageField(): void
    {
        $field = $this->kirby->site()->content()->get('options');

        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.field_invalid');

        /** @phpstan-ignore-next-line method.notFound */
        $field->toProductOptions();
    }

    public function testResolverRejectsDisabledStaleAndDraftProducts(): void
    {
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'price' => '20',
            'requiresShipping' => 'no',
            'options' => self::variantFixture(),
        ]);

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
                self::uuidString($page),
                selectedOptions: ['sizeOption000001' => 'smallValue00001'],
            )]));
            $this->fail('Expected the disabled variant to be rejected.');
        } catch (ProductUnavailableException $error) {
            $this->assertSame('product.variant_unavailable', $error->errorCode());
        }

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest(
                self::uuidString($page),
                selectedOptions: ['sizeOption000001' => 'unknownValue0001'],
            )]));
            $this->fail('Expected a stale option selection to be rejected.');
        } catch (InvalidProductException $error) {
            $this->assertSame('product.selected_options_invalid', $error->errorCode());
        }

        $draft = $this->kirby->site()->createChild([
            'slug' => 'draft-product',
            'template' => 'default',
            'content' => [
                'title' => 'Draft product',
                'price' => '10',
                'requiresShipping' => 'no',
            ],
        ]);

        $this->expectException(ProductNotFoundException::class);
        $this->stripeCheckout()->product($draft->id());
    }

    public function testShippingAndVariantLookupDoNotRequireStripePrices(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                    'priceSource' => 'stripe',
                ],
            ],
        ]);
        $page = $this->publishedProduct('stripe-product', [
            'title' => 'Stripe product',
            'stripePrice' => 'price_fixture',
            'options' => self::variantFixture(largeStripePriceId: 'another_price'),
            'requiresShipping' => 'no',
        ]);
        $product = $this->stripeCheckout()->product($page->id());

        $this->assertFalse($product->requiresShipping());
        $this->assertTrue($product->matchVariant(['sizeOption000001' => 'largeValue00001'])?->requiresShipping());

        $this->expectException(InvalidProductException::class);
        $product->price();
    }

    public function testExistingProductSchemasCanUseStrictFieldMappings(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => true,
                ],
                'products' => [
                    'fields' => [
                        'name' => 'productName',
                        'description' => null,
                        'images' => null,
                        'price' => 'unitPrice',
                        'requiresShipping' => 'shippingOverride',
                    ],
                ],
            ],
        ]);
        $page = $this->publishedProduct('mapped-product', [
            'title' => 'Ignored title',
            'productName' => 'Mapped product',
            'unitPrice' => '7.50',
            'shippingOverride' => 'inherit',
        ]);
        $product = $this->stripeCheckout()->product($page->id());

        $this->assertSame('Mapped product', $product->name());
        $this->assertNull($product->description());
        $this->assertTrue($product->images()->isEmpty());
        $this->assertNull($product->image());
        $this->assertTrue($product->requiresShipping());
    }

    public function testNullDottedGroupPreservesThePriceMappingForTheProductAndCart(): void
    {
        $this->restart([self::PREFIX => [
            'settings' => ['currency' => 'EUR'],
            'products' => [
                'fields' => ['description' => null],
                'fields.price' => 'salePrice',
            ],
            'products.fields' => null,
        ]]);
        $page = $this->publishedProduct('book', [
            'title' => 'Book',
            'description' => 'Hidden description',
            'price' => '19.00',
            'salePrice' => '14.00',
            'requiresShipping' => 'no',
        ]);

        $this->assertSame('salePrice', $this->kirby->option(self::PREFIX . '.products.fields.price'));
        $stripeCheckout = $this->stripeCheckout();
        $product = $stripeCheckout->product($page->id());
        $this->assertNull($product->description());
        $this->assertSame('14.00', (string) $product->price()?->getAmount());

        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $cart->add($page->id());
        $this->assertSame('14.00', (string) $cart->subtotal()?->getAmount());
    }

    public function testProductKeepsAnIndependentGalleryOfOnlyTheSuppliedImages(): void
    {
        $page = $this->publishedProduct('shirt', ['title' => 'Shirt']);
        $this->createFile($page, 'manual.pdf');
        $file = $this->createFile($page, 'shirt.jpg');
        $images = $page->files();
        $product = new Product('shirt', 'Shirt', images: $images);

        $images->remove($file->id());

        $this->assertSame($file->id(), $product->image()?->id());
        $this->assertSame(['shirt.jpg'], $product->images()->pluck('filename'));
    }

    public function testNonImageFilesCannotBecomeTheCoverOrPreventTranslatedGalleryFallback(): void
    {
        $page = $this->createMultilingualShirt('Pequeno');
        $manual = $this->createFile($page, 'manual.pdf');
        $shirt = $this->createFile($page, 'shirt.jpg');
        $page = $page->update(['productImages' => Yaml::encode([self::uuidString($manual), self::uuidString($shirt)])], 'en');
        $page = $page->update(['productImages' => Yaml::encode([self::uuidString($manual)])], 'pt');
        $this->kirby->setCurrentLanguage('pt');

        $product = $this->stripeCheckout()->product($page->id());
        $this->assertSame('shirt.jpg', $product->image()?->filename());
        $this->assertSame(['shirt.jpg'], $product->images()->pluck('filename'));

        $cart = $this->stripeCheckout()->cart();
        $this->assertNotNull($cart);
        $cart->add($page->id(), options: ['sizeOption000001' => 'largeValue00001']);
        $this->assertSame([$shirt->url()], $cart->items()[0]->imageUrls());
    }

    public function testPageImagesAreResolvedOnceOnFirstUse(): void
    {
        $page = $this->publishedProduct('lazy-images', [
            'title' => 'Shirt',
            'price' => '16',
            'productImages' => Yaml::encode(['shirt.jpg']),
        ]);
        $product = $this->stripeCheckout()->product($page->id());
        $this->assertSame('Shirt', $product->name());
        $this->assertFalse($product->requiresShipping());
        $this->assertSame([], $product->metadata());

        // The referenced file only becomes available after the product was read.
        $file = $this->createFile($page, 'shirt.jpg');
        $this->assertSame($file->url(), $product->image()?->url());

        $page->files()->remove($file->id());
        $this->assertNull($this->stripeCheckout()->product($page->id())->image());
        $this->assertSame([$file->url()], $product->images()->pluck('url'));
    }

    public function testFailedImageLookupCannotLeaveAnUnavailableItemInTheCart(): void
    {
        $page = $this->publishedProduct('broken-image', [
            'title' => 'Shirt',
            'price' => '16',
            'productImages' => Yaml::encode(['shirt.jpg']),
        ]);
        $this->createFile($page, 'shirt.jpg');
        $this->kirby->extend(['components' => [
            'file::url' => static function (): never {
                throw new \RuntimeException('Image host unavailable.');
            },
        ]]);
        $this->assertSame('shirt.jpg', $this->stripeCheckout()->product($page->id())->image()?->filename());
        $cart = $this->stripeCheckout()->cart();
        $this->assertNotNull($cart);

        try {
            $cart->add($page->id());
            $this->fail('The Cart accepted a product with an unresolved image.');
        } catch (CartException $error) {
            $this->assertSame('cart.provider_unavailable', $error->errorCode());
            $this->assertTrue($this->stripeCheckout()->cart()?->isEmpty());
        }
    }

    public function testPurchaseStopsResolvingUrlsAfterEightImagesAndKeepsTheFullGallery(): void
    {
        $page = $this->publishedProduct('image-product', [
            'title' => 'Image product',
            'price' => '16',
            'requiresShipping' => 'no',
        ]);
        $references = [];
        $filenames = [];
        $expectedImageUrls = [];

        for ($index = 1; $index <= 9; $index++) {
            $file = $this->createFile($page, 'image-' . $index . '.jpg');
            $references[] = self::uuidString($file);
            $filenames[] = $file->filename();

            if ($index <= 8) {
                $expectedImageUrls[] = $file->mediaUrl();
            }
        }

        $page = $page->update(['productImages' => Yaml::encode($references)]);
        $this->kirby->extend(['components' => [
            'file::url' => static function (App $kirby, File $file): string {
                if ($file->filename() === 'image-9.jpg') {
                    throw new \RuntimeException('The ninth image is unavailable.');
                }

                return $file->mediaUrl();
            },
        ]]);
        $product = $this->stripeCheckout()->product($page->id());

        $images = $product->images();
        $this->assertSame($filenames, $images->pluck('filename'));
        $this->assertSame([], $product->metadata());
        $this->assertNotNull($product->image());
        $this->assertSame($references[0], self::uuidString($product->image()));
        $this->assertSame($product->image(), $images->first());

        $images->remove($product->image()->id());
        $this->assertSame($filenames, $product->images()->pluck('filename'));

        $checkoutContext = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest($product->reference()),
        ]));
        $checkoutLineItem = $checkoutContext->items()[0];
        $this->assertSame($expectedImageUrls, $checkoutLineItem->imageUrls());
        $this->assertSame([], $checkoutLineItem->metadata());

        $cart = $this->stripeCheckout()->cart();
        $this->assertNotNull($cart);
        $cart->add($page->id());
        $this->assertSame($expectedImageUrls, A::get(CartResponseMapper::cart($cart), 'items.0.product.images'));
        $this->assertSame(9, $cart->items()[0]->product()?->images()->count());

        $snapshot = InitiatingLineItemSnapshot::fromCheckoutLineItem($checkoutLineItem);
        $page->update(['productImages' => '']);
        $restored = InitiatingLineItemSnapshot::fromArray($snapshot->toArray());
        $this->assertSame($expectedImageUrls, $restored->imageUrls());
        $this->assertSame($checkoutLineItem->metadata(), $restored->metadata());
    }

    public function testCustomClosureResolverReplacesTheBuiltInPageResolver(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
                'products' => [
                    'resolver' => static function (
                        string $reference,
                        ProductResolutionContext $context,
                    ): Product {
                        return new Product(
                            reference: $reference,
                            name: 'External catalogue product',
                            requiresShipping: $context->settings()->defaultRequiresShipping() ?? false,
                            price: new Price(Money::of('9.50', 'EUR')),
                            description: "  First line\nSecond line\n",
                        );
                    },
                ],
            ],
        ]);
        $product = $this->stripeCheckout()->product('catalogue:42');

        $this->assertSame('External catalogue product', $product->name());
        $this->assertSame("  First line\nSecond line\n", $product->description());
        $this->assertSame('catalogue:42', $product->reference());
    }

    public function testCustomResolverMustMatchTheConfiguredPriceSource(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
                'products' => [
                    'resolver' => static fn(string $reference): Product => new Product(
                        reference: $reference,
                        name: 'Invalid product',
                        requiresShipping: false,
                        price: new StripePriceReference('price_fixture'),
                    ),
                ],
            ],
        ]);

        $this->expectException(ProductPriceSourceMismatchException::class);
        $this->stripeCheckout()->product('catalogue:42');
    }

    public function testCustomResolverMustUseTheConfiguredCurrency(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
                'products' => [
                    'resolver' => static fn(string $reference): Product => new Product(
                        reference: $reference,
                        name: 'Invalid product',
                        requiresShipping: false,
                        price: new Price(Money::of('9.50', 'USD')),
                    ),
                ],
            ],
        ]);

        try {
            $this->stripeCheckout()->product('catalogue:42');
            $this->fail('Expected a mismatched resolver currency to be rejected.');
        } catch (InvalidProductException $error) {
            $this->assertSame('product.currency_mismatch', $error->errorCode());
        }
    }

    public function testCustomResolverFailuresUseTheStableProductErrorContract(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
                'products' => [
                    'resolver' => static function (): Product {
                        throw new \RuntimeException('External catalogue failed.');
                    },
                ],
            ],
        ]);

        try {
            $this->stripeCheckout()->product('catalogue:42');
            $this->fail('Expected the resolver failure to be normalized.');
        } catch (InvalidProductException $error) {
            $this->assertSame('product.resolver_failed', $error->errorCode());
            $this->assertInstanceOf(\RuntimeException::class, $error->getPrevious());
        }
    }

    private function createFile(Page $page, string $filename): File
    {
        $source = $this->environment->workspace()->root() . '/' . $filename;
        F::write($source, $filename);

        return $page->createFile(['source' => $source]);
    }

    private function createMultilingualShirt(string $smallLabel): Page
    {
        $this->restart(
            [
                self::PREFIX => [
                    'settings' => [
                        'currency' => 'EUR',
                        'defaultRequiresShipping' => false,
                    ],
                ],
            ],
            [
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
            ],
        );
        $page = $this->publishedProduct('shirt', [
            'title' => 'Shirt',
            'price' => '20',
            'requiresShipping' => 'no',
            'options' => self::variantFixture(),
        ]);

        return $page->update([
            'title' => 'Camisola',
            'options' => [
                'options' => [[
                    'id' => 'sizeOption000001',
                    'label' => 'Tamanho',
                    'values' => [
                        [
                            'id' => 'smallValue00001',
                            'label' => $smallLabel,
                        ],
                        [
                            'id' => 'largeValue00001',
                            'label' => 'Grande',
                        ],
                    ],
                ]],
            ],
        ], 'pt');
    }

    /** @param array<string, mixed> $content */
    private function publishedProduct(string $slug, array $content): Page
    {
        return $this->kirby->site()->createChild([
            'slug' => $slug,
            'template' => 'default',
            'content' => $content,
        ])->changeStatus('listed');
    }

    /**
     * @param array<string, mixed> $options
     * @param list<array<string, mixed>>|null $languages
     */
    private function restart(array $options, ?array $languages = null): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start($options, $languages);
        $this->kirby = $this->environment->app();
    }

    private function stripeCheckout(): \ProgrammatorDev\StripeCheckout\StripeCheckout
    {
        /** @phpstan-ignore-next-line method.notFound */
        return $this->kirby->site()->stripeCheckout();
    }

    /** @return array<string, mixed> */
    private static function variantFixture(
        ?string $largeSku = 'SHIRT-L',
        ?string $largeStripePriceId = null,
        ?string $smallPrice = null,
        ?string $largePrice = '24',
        string $largeLabel = 'Large',
    ): array {
        return [
            'options' => [[
                'id' => 'sizeOption000001',
                'label' => 'Size',
                'values' => [
                    ['id' => 'smallValue00001', 'label' => 'Small'],
                    ['id' => 'largeValue00001', 'label' => $largeLabel],
                ],
            ]],
            'variants' => [
                [
                    'id' => 'smallVariant001',
                    'selectedOptions' => ['sizeOption000001' => 'smallValue00001'],
                    'enabled' => false,
                    'sku' => 'SHIRT-S',
                    'price' => $smallPrice,
                    'stripePriceId' => null,
                    'requiresShipping' => 'inherit',
                ],
                [
                    'id' => 'largeVariant001',
                    'selectedOptions' => ['sizeOption000001' => 'largeValue00001'],
                    'enabled' => true,
                    'sku' => $largeSku,
                    'price' => $largePrice,
                    'stripePriceId' => $largeStripePriceId,
                    'requiresShipping' => 'yes',
                ],
            ],
        ];
    }
}
