<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Context\CustomContext;
use Brick\Money\Money;
use DateTimeImmutable;
use Kirby\Cms\File;
use Kirby\Cms\Files;
use Kirby\Cms\Page;
use Kirby\Data\Yaml;
use Kirby\Filesystem\F;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Cart\Exception\CartException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;
use ProgrammatorDev\StripeCheckout\Shipping\StripeShippingCountryRegistry;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class CartApiTest extends KirbyTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->restart();
    }

    public function testReadsAreLazyAndRespectTheNormalSessionLifetime(): void
    {
        $session = $this->kirby->session();
        $this->assertNull($session->token());
        $plugin = new StripeCheckout($this->kirby);
        $plugin->settings();
        $this->assertNull($session->token());
        $cart = $plugin->cart();
        $this->assertNotNull($cart);
        $this->assertNotNull($session->token());
        $this->assertSame(900, $session->duration());
        $this->assertSame(300, $session->timeout());
        $this->assertTrue($cart->isEmpty());
        $this->assertTrue($cart->isAvailable());
        $this->assertFalse($cart->hasErrors());
        $this->assertSame('0.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame('EUR', $cart->currency()?->getCurrencyCode());
        $this->assertNull($cart->shippingCountry());
        $this->assertSame([], $cart->shippingCountryOptions());
        $this->assertNull($cart->shippingQuote());
    }

    public function testDisabledCartCreatesNoSessionAndSupportsDottedConfiguration(): void
    {
        $this->restart(['programmatordev.stripe-checkout.cart.enabled' => false]);
        $this->assertNull((new StripeCheckout($this->kirby))->cart());
        $this->assertNull($this->kirby->session()->token());
        $resolver = new ConfigurationResolver();
        $this->assertFalse($resolver->cartEnabled(['programmatordev.stripe-checkout' => ['cart.enabled' => false]]));
        $this->assertFalse($resolver->cartEnabled(['programmatordev.stripe-checkout' => [
            'cart' => ['enabled' => true],
            'cart.enabled' => false,
        ]]));

        $this->expectException(ConfigurationException::class);
        $resolver->cartEnabled(['programmatordev.stripe-checkout' => ['cart' => ['enabled' => 'false']]]);
    }

    public function testCartCountsSkipProductAndShippingResolutionUntilDetailsAreNeeded(): void
    {
        $calls = new class {
            public int $products = 0;
            public int $shipping = 0;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference) use ($calls): Product {
                $calls->products++;

                return new Product($reference, $reference, true, new Price(Money::of('10', 'EUR')));
            }],
            'shipping' => ['resolver' => static function () use ($calls): ShippingQuote {
                $calls->shipping++;

                return ShippingQuote::available([
                    new ShippingOption('standard', 'Standard delivery', Money::of('5', 'EUR')),
                ]);
            }],
        ]]);
        $originalCart = $this->cart()->add('shirt', 2)->add('bag')->updateShippingCountry('PT');
        $calls->products = 0;
        $calls->shipping = 0;

        $stripeCheckout = new StripeCheckout($this->kirby);
        $cart = $stripeCheckout->cart();
        $this->assertNotNull($cart);
        $this->assertSame($originalCart->revision(), $cart->revision());
        $this->assertSame('PT', $cart->shippingCountry());
        $this->assertFalse($cart->isEmpty());
        $this->assertSame(2, $cart->count());
        $this->assertSame(3, $cart->totalQuantity());
        $this->assertSame(0, $calls->products);
        $this->assertSame(0, $calls->shipping);

        $this->assertSame('30.00', (string) $cart->subtotal()?->getAmount());
        $this->assertCount(2, $cart->items());
        $this->assertSame(ShippingQuoteStatus::Available, $stripeCheckout->cart()?->shippingQuote()?->status());
        $this->assertSame(2, $calls->products);
        $this->assertSame(1, $calls->shipping);
    }

    public function testFirstSubtotalReadPreservesACartClearedByItsProductResolver(): void
    {
        $state = new class {
            public ?Cart $cart = null;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference) use ($state): Product {
                $state->cart?->clear();

                return new Product($reference, 'Shirt', false, new Price(Money::of('10', 'EUR')));
            }],
        ]]);
        $this->cart()->add('shirt', 2);
        $cart = $this->cart();
        $state->cart = $cart;

        $this->assertSame(2, $cart->totalQuantity());
        $this->assertSame('0.00', (string) $cart->subtotal()?->getAmount());
        $this->assertTrue($cart->isEmpty());
        $this->assertSame([], $cart->items());
    }

    public function testFirstItemReadUsesTheRefreshedCartAfterAConflictInTheProductResolver(): void
    {
        $state = new class {
            public ?Cart $cart = null;
            public ?string $errorCode = null;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference) use ($state): Product {
                // Attempt the stale write only once. Resolving the refreshed Cart looks up the shirt again.
                if ($state->cart !== null && $state->errorCode === null) {
                    try {
                        $state->cart->clear();
                    } catch (CartException $error) {
                        $state->errorCode = $error->errorCode();
                    }
                }

                return new Product($reference, 'Shirt', false, new Price(Money::of('10', 'EUR')));
            }],
        ]]);
        $otherTab = $this->cart()->add('shirt');
        $cart = $this->cart();
        $otherTab->add('shirt');
        $state->cart = $cart;

        $items = $cart->items();

        $this->assertSame('cart.revision_conflict', $state->errorCode);
        $this->assertSame($otherTab->revision(), $cart->revision());
        $this->assertSame(2, $items[0]->quantity());
        $this->assertSame('20.00', (string) $cart->subtotal()?->getAmount());
    }

    public function testCartPreservesAnItemAddedWhileResolvingTheUpdatedCart(): void
    {
        $state = new class {
            public ?Cart $cart = null;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference) use ($state): Product {
                if ($reference === 'shirt' && $state->cart !== null) {
                    $cart = $state->cart;
                    // Adding the bag resolves the shirt again, so trigger the nested write only once.
                    $state->cart = null;
                    $cart->add('bag');
                }

                return new Product($reference, $reference, false, new Price(Money::of('10', 'EUR')));
            }],
        ]]);
        $cart = $this->cart()->add('shirt', 2);
        $state->cart = $cart;

        // Adding the hat resolves the existing shirt again after the write.
        $cart->add('hat');

        $this->assertSame(3, $cart->count());
        $this->assertSame('40.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame($this->cart()->revision(), $cart->revision());
    }

    public function testPhpMutationsMergeReferencesAndRefreshTheSameObject(): void
    {
        $page = $this->product();
        $pageUuid = self::uuidString($page);
        $cart = $this->cart();
        $this->assertSame($cart, $cart->add($page->id(), 2));
        $first = $cart->items()[0];
        $cart->add($pageUuid);
        $this->assertSame(1, $cart->count());
        $this->assertSame(3, $cart->totalQuantity());
        $this->assertSame($first->id(), $cart->items()[0]->id());
        $this->assertSame('48.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame('16.00', (string) $cart->items()[0]->price()?->getAmount());
        $this->assertSame('48.00', (string) $cart->items()[0]->subtotal()?->getAmount());
        $this->assertSame([], $cart->items()[0]->options());
        $this->assertSame(2, $first->quantity());
        $this->assertSame($pageUuid, $first->request()->reference());
        $cart->update($first->id(), 4);
        $revision = $cart->revision();
        $cart->update($first->id(), 4);
        $this->assertSame($revision, $cart->revision());
        $this->assertSame(4, $this->cart()->totalQuantity());
        $cart->remove($first->id());
        $this->assertNull($cart->item($first->id()));
        $this->assertTrue($cart->isEmpty());
        $revision = $cart->revision();
        $cart->clear();
        $this->assertSame($revision, $cart->revision());
        $this->assertNull($cart->shippingQuote());
    }

    public function testShippingQuoteProjectsBuiltInOptionsAndBlocksUnavailableCountries(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => ['settings' => [
            'defaultRequiresShipping' => true,
            'shippingZones' => [[
                'name' => 'Portugal',
                'scope' => 'selected_countries',
                'countries' => ['PT'],
                'options' => [[
                    'key' => 'standard',
                    'label' => 'Standard delivery',
                    'amount' => '4.90',
                    'deliveryEstimate' => [
                        'minimum' => 2,
                        'maximum' => 4,
                        'unit' => 'business_day',
                    ],
                ]],
            ]],
        ]]]);
        $cart = $this->cart()->add($this->product()->id());
        $required = $cart->shippingQuote();

        $this->assertNotNull($required);
        $this->assertSame(ShippingQuoteStatus::CountryRequired, $required->status());
        $this->assertSame([], $required->options());
        $this->assertSame(['PT' => 'Portugal'], $cart->shippingCountryOptions());
        $this->assertFalse($cart->hasErrors());

        $cart->updateShippingCountry('PT');
        $available = $cart->shippingQuote();
        $this->assertNotNull($available);
        $this->assertSame(ShippingQuoteStatus::Available, $available->status());
        $this->assertNull($available->reasonCode());
        $this->assertFalse($cart->hasErrors());
        $this->assertCount(1, $available->options());
        $this->assertSame('standard', $available->options()[0]->key());
        $this->assertSame('4.90', (string) $available->options()[0]->amount()->getAmount());
        $deliveryEstimate = $available->options()[0]->deliveryEstimate();
        $this->assertNotNull($deliveryEstimate);
        $this->assertSame(2, $deliveryEstimate->minimum());
        $this->assertSame(4, $deliveryEstimate->maximum());

        $cart->updateShippingCountry('ES');
        $unavailable = $cart->shippingQuote();
        $this->assertNotNull($unavailable);
        $this->assertSame(ShippingQuoteStatus::Unavailable, $unavailable->status());
        $this->assertSame('shipping.unavailable', $unavailable->reasonCode());
        $this->assertTrue($cart->hasErrors());
        $this->assertSame('shipping.unavailable', $cart->errors()[0]->code());
        $this->assertSame('16.00', (string) $cart->subtotal()?->getAmount());
    }

    public function testFallbackZoneExposesEveryStripeShippingCountry(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => ['settings' => [
            'defaultRequiresShipping' => true,
            'shippingZones' => [[
                'name' => 'Rest of the world',
                'scope' => 'fallback',
                'countries' => [],
                'options' => [[
                    'key' => 'standard',
                    'label' => 'Standard delivery',
                    'amount' => '9.90',
                ]],
            ]],
        ]]]);
        $cart = $this->cart()->add($this->product()->id());
        $shippingCountryOptions = $cart->shippingCountryOptions();

        $this->assertCount(count((new StripeShippingCountryRegistry())->codes()), $shippingCountryOptions);
        $this->assertSame('Portugal', $shippingCountryOptions['PT']);
        $this->assertArrayHasKey('US', $shippingCountryOptions);
        $this->assertSame(ShippingQuoteStatus::Available, $cart->shippingQuote()?->status());
    }

    public function testDisabledUuidsDoNotQuoteShippingForASignedInCustomerAsAGuest(): void
    {
        $quoted = false;
        $this->restart([
            'content.uuid' => false,
            'programmatordev.stripe-checkout' => [
                'products' => ['resolver' => static fn(string $reference): Product => new Product(
                    reference: $reference,
                    name: 'Physical product',
                    requiresShipping: true,
                    price: new Price(Money::of('10.00', 'EUR')),
                )],
                'shipping' => ['resolver' => static function () use (&$quoted): ShippingQuote {
                    $quoted = true;
                    return ShippingQuote::unavailable();
                }],
            ],
        ]);
        $user = $this->kirby->users()->create([
            'email' => 'shipping@example.test',
            'role' => 'admin',
            'password' => 'test-password-123',
        ]);
        $this->kirby->impersonate($user->id());

        $cart = $this->cart()->add('physical')->updateShippingCountry('PT');

        $this->assertFalse($quoted);
        $this->assertSame('cart.configuration_invalid', $cart->errors()[0]->code());
    }

    public function testCartBuildsCompleteTrustedShippingResolverContexts(): void
    {
        $receivedCheckout = null;
        $receivedShipping = null;
        $this->restart(['programmatordev.stripe-checkout' => [
            'settings' => [
                'automaticTax' => false,
                'shippingTaxBehavior' => 'inclusive',
                'shippingTaxCode' => 'shipping',
                'uiMode' => 'embedded',
            ],
            'products' => ['resolver' => static fn(string $reference): Product => new Product(
                reference: $reference,
                name: $reference,
                requiresShipping: $reference === 'physical',
                price: new Price(Money::of('10.00', 'EUR')),
                metadata: ['shippingClass' => $reference],
            )],
            'shipping' => ['resolver' => static function (
                CheckoutContext $checkout,
                ShippingContext $shipping,
            ) use (&$receivedCheckout, &$receivedShipping): ShippingQuote {
                $receivedCheckout = $checkout;
                $receivedShipping = $shipping;

                return ShippingQuote::available([
                    new ShippingOption('standard', 'Standard delivery', Money::of('5.00', 'EUR')),
                ]);
            }],
        ]], languages: [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
            ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
        ]);
        $this->kirby->setCurrentLanguage('pt');
        $user = $this->kirby->users()->create([
            'email' => 'shipping@example.test',
            'role' => 'admin',
            'password' => 'test-password-123',
        ]);
        $this->kirby->impersonate($user->id());
        $cart = $this->cart()
            ->add('digital', 2)
            ->add('physical', 3)
            ->updateShippingCountry('PT');

        $this->assertInstanceOf(CheckoutContext::class, $receivedCheckout);
        $this->assertSame(CheckoutSource::Cart, $receivedCheckout->checkoutSource());
        $this->assertSame('pt', $receivedCheckout->languageCode());
        $this->assertSame('pt_PT', $receivedCheckout->locale());
        $this->assertSame(self::uuidString($user), $receivedCheckout->userUuid());
        $this->assertSame(UiMode::Embedded, $receivedCheckout->uiMode());
        $this->assertCount(2, $receivedCheckout->items());
        $this->assertCount(1, $receivedCheckout->shippableItems());
        $this->assertSame('physical', $receivedCheckout->shippableItems()[0]->productReference());
        $this->assertSame(3, $receivedCheckout->shippableItems()[0]->quantity());
        $this->assertSame(['shippingClass' => 'physical'], $receivedCheckout->shippableItems()[0]->metadata());
        $this->assertSame('50.00', (string) $receivedCheckout->subtotal()->getAmount());
        $this->assertInstanceOf(ShippingContext::class, $receivedShipping);
        $this->assertSame('PT', $receivedShipping->shippingCountry());
        $this->assertCount(
            count((new StripeShippingCountryRegistry())->codes()),
            $cart->shippingCountryOptions(),
        );
        $this->assertSame('stripe_default', $receivedShipping->taxBehavior()->value);
        $this->assertNull($receivedShipping->taxCode());
        $this->assertSame(ShippingQuoteStatus::Available, $cart->shippingQuote()?->status());
    }

    public function testCartPassesActiveShippingTaxDefaultsToTheResolver(): void
    {
        $receivedShipping = null;
        $this->restart(['programmatordev.stripe-checkout' => [
            'settings' => [
                'automaticTax' => true,
                'defaultRequiresShipping' => true,
                'shippingTaxBehavior' => 'inclusive',
                'shippingTaxCode' => 'shipping',
            ],
            'shipping' => ['resolver' => static function (
                CheckoutContext $checkout,
                ShippingContext $shipping,
            ) use (&$receivedShipping): ShippingQuote {
                $receivedShipping = $shipping;

                return ShippingQuote::available([
                    new ShippingOption('standard', 'Standard delivery', Money::of('5.00', 'EUR')),
                ]);
            }],
        ]]);

        $cart = $this->cart()->add($this->product()->id());

        $this->assertSame(ShippingQuoteStatus::Available, $cart->shippingQuote()?->status());
        $this->assertInstanceOf(ShippingContext::class, $receivedShipping);
        $this->assertSame(TaxBehavior::Inclusive, $receivedShipping->taxBehavior());
        $this->assertSame('txcd_92010001', $receivedShipping->taxCode());
    }

    public function testShippingResolverFailuresKeepTheCartAvailable(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'settings' => ['defaultRequiresShipping' => true],
            'shipping' => ['resolver' => static fn(): never => throw new RuntimeException('private carrier token')],
        ]]);
        $cart = $this->cart()->add($this->product()->id());
        $quote = $cart->shippingQuote();

        $this->assertTrue($cart->isAvailable());
        $this->assertNotNull($quote);
        $this->assertSame(ShippingQuoteStatus::Unavailable, $quote->status());
        $this->assertSame('shipping.resolver_failed', $quote->reasonCode());
        $this->assertSame('shipping.unavailable', $cart->errors()[0]->code());
        $this->assertSame('16.00', (string) $cart->subtotal()?->getAmount());
        $this->assertStringNotContainsString(
            'private carrier token',
            serialize([$cart->errors(), $quote->reasonCode()]),
        );
    }

    public function testPhpShippingCountryMutationRefreshesTheCartAndReportsSafeInputErrors(): void
    {
        $cart = $this->cart();
        $initialRevision = $cart->revision();
        $this->assertSame($cart, $cart->updateShippingCountry('PT'));
        $this->assertSame('PT', $cart->shippingCountry());
        $this->assertNotSame($initialRevision, $cart->revision());

        $revision = $cart->revision();
        $cart->updateShippingCountry('PT');
        $this->assertSame($revision, $cart->revision());

        try {
            $cart->updateShippingCountry('pt');
            $this->fail('Expected an invalid shipping country.');
        } catch (CartException $error) {
            $this->assertSame('shipping.country_invalid', $error->errorCode());
            $this->assertSame('Choose a supported shipping country and try again.', $error->error()->message());
        }

        $this->assertSame('PT', $cart->shippingCountry());
        $this->assertSame('PT', $this->cart()->shippingCountry());
        $cart->updateShippingCountry(null);
        $this->assertNull($cart->shippingCountry());
    }

    public function testItemImageReturnsTheOriginalKirbyFileForTransforms(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['fields' => ['images' => ['hero', 'gallery']]],
        ]]);
        $page = $this->product();
        $source = $this->environment->workspace()->root() . '/image.png';
        // A real image exercises Kirby's dimensions and thumbnail API, not merely a filename that happens to have an image extension.
        F::write($source, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aZ1sAAAAASUVORK5CYII=', true));
        $hero = $page->createFile(['filename' => 'hero.png', 'source' => $source, 'content' => ['alt' => 'Shirt image']]);
        $gallery = $page->createFile(['filename' => 'gallery.png', 'source' => $hero->root()]);
        $heroUuid = self::uuidString($hero);
        $page = $page->update([
            'hero' => Yaml::encode([$heroUuid]),
            'gallery' => Yaml::encode([self::uuidString($gallery), $heroUuid]),
        ]);
        $cart = $this->cart()->add($page->id());
        $item = $cart->items()[0];
        $image = $item->image();
        $this->assertInstanceOf(File::class, $image);
        $this->assertSame($heroUuid, self::uuidString($image));
        $this->assertSame($hero->root(), $image->root());
        $this->assertSame('Shirt image', $image->content()->toArray()['alt']);
        // Kirby forwards image methods through File::__call().
        /** @phpstan-ignore-next-line method.notFound */
        $this->assertSame(1, $image->width());
        $product = $item->product();
        $this->assertNotNull($product);
        $this->assertSame([$hero->url(), $gallery->url()], $item->imageUrls());
        $this->assertCount(2, $product->images());
        $this->assertSame($gallery->root(), $product->images()->nth(1)?->root());

        $page->update(['hero' => '', 'gallery' => '']);
        $this->assertNull($this->cart()->items()[0]->image());
    }

    public function testCartUsesUniquePublicImageUrlsWithoutFilteringTheProductGallery(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static fn(string $reference, ProductResolutionContext $context): Product => new Product(
                $reference,
                'Shirt',
                false,
                new Price(Money::of('16.00', 'EUR')),
                images: Files::factory([
                    [
                        'filename' => 'cover.jpg',
                        'url' => '/media/cover.jpg',
                    ],
                    [
                        'filename' => 'front.jpg',
                        'url' => 'https://cdn.example.test/front.jpg',
                    ],
                    [
                        'filename' => 'same.jpg',
                        'url' => 'https://cdn.example.test/front.jpg',
                    ],
                    [
                        'filename' => 'back.jpg',
                        'url' => 'https://cdn.example.test/back.jpg',
                    ],
                ], $context->site()),
            )],
        ]]);
        $item = $this->cart()->add('shirt')->items()[0];

        $this->assertSame('cover.jpg', $item->image()?->filename());
        $this->assertSame(['https://cdn.example.test/front.jpg', 'https://cdn.example.test/back.jpg'], $item->imageUrls());
        $this->assertSame(['cover.jpg', 'front.jpg', 'same.jpg', 'back.jpg'], $item->product()?->images()->pluck('filename'));
    }

    public function testChosenOptionsExposeStableIdsAndCurrentLanguageLabels(): void
    {
        $state = new class {
            public bool $available = true;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference, ProductResolutionContext $context) use ($state): Product {
                if ($state->available === false) {
                    throw new RuntimeException('Product no longer available');
                }

                $portuguese = $context->languageCode() === 'pt';

                return new Product(
                    $reference,
                    'Shirt',
                    false,
                    new Price(Money::of('16.00', 'EUR')),
                    productOptions: ProductFixture::singleVariant(
                        options: [new SelectedOption('size', $portuguese ? 'Tamanho' : 'Size', 'large', $portuguese ? 'Grande' : 'Large')],
                        price: new Price(Money::of('16.00', 'EUR')),
                        requiresShipping: false,
                        id: 'large-shirt',
                    ),
                );
            }],
        ]], languages: [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
            ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
        ]);
        $this->kirby->setCurrentLanguage('en');
        $cart = $this->cart()->add('shirt', quantity: 2, options: ['size' => 'large']);
        $item = $cart->items()[0];
        $this->assertCount(1, $item->options());
        $option = $item->options()[0];
        $this->assertSame('size', $option->optionId());
        $this->assertSame('large', $option->valueId());
        $this->assertSame('Size', $option->optionName());
        $this->assertSame('Large', $option->valueName());
        $this->assertSame('16.00', (string) $item->price()?->getAmount());
        $this->assertSame('32.00', (string) $item->subtotal()?->getAmount());

        $this->kirby->setCurrentLanguage('pt');
        $translated = $this->cart();
        $this->assertSame($cart->revision(), $translated->revision());
        $translatedOption = $translated->items()[0]->options()[0];
        $this->assertSame('size', $translatedOption->optionId());
        $this->assertSame('large', $translatedOption->valueId());
        $this->assertSame('Tamanho', $translatedOption->optionName());
        $this->assertSame('Grande', $translatedOption->valueName());
        $this->assertSame('Size', $option->optionName());

        $state->available = false;
        $unavailable = $this->cart()->items()[0];
        $this->assertTrue($unavailable->hasErrors());
        $this->assertNull($unavailable->image());
        $this->assertSame([], $unavailable->options());
        $this->assertSame(['size' => 'large'], $unavailable->request()->selectedOptions());
    }

    public function testPurchaseChecksRunOnTheResultingCartQuantityBeforeWriting(): void
    {
        $page = $this->product();
        $limit = 3;
        $accepted = [];
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.validate' => [
                function (ProductRequest $request) use (&$limit): void {
                    if ($request->quantity() > $limit) {
                        throw new ProductUnavailableException();
                    }
                },
                function (ProductRequest $request) use (&$accepted): void {
                    $accepted[] = $request->quantity();
                },
            ],
            'programmatordev.stripe-checkout.purchase.price' => function (Money $price, ProductRequest $request): Money {
                return $request->quantity() >= 3 ? Money::of('8', 'EUR') : $price;
            },
        ]]);
        $cart = $this->cart()->add($page->id());
        $cart->add(self::uuidString($page), 2);
        $this->assertSame('24.00', (string) $cart->subtotal()?->getAmount());
        $item = $cart->items()[0];
        $cart = $this->cart()->update($item->id(), 2);
        $this->assertSame('32.00', (string) $cart->subtotal()?->getAmount());
        $revision = $cart->revision();
        $limit = 2;

        try {
            $cart->add($page->id());
            $this->fail('The merged quantity exceeds the new limit.');
        } catch (CartException $error) {
            $this->assertSame('cart.product_unavailable', $error->errorCode());
        }

        $this->assertSame([1, 3, 2], $accepted);
        $limit = 1;
        $refreshed = $this->cart();
        $this->assertSame($revision, $refreshed->revision());
        $this->assertSame(2, $refreshed->totalQuantity());
        $this->assertTrue($refreshed->items()[0]->hasErrors());
        $this->assertNull($refreshed->subtotal());
        $this->assertTrue($refreshed->remove($item->id())->isEmpty());
    }

    #[DataProvider('invalidPurchasePrices')]
    public function testInvalidPurchasePricesCannotEnterTheCart(mixed $result): void
    {
        $page = $this->product();
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.purchase.price' => fn(): mixed => $result,
        ]]);

        try {
            $this->cart()->add($page->id());
            $this->fail('An invalid purchase price was accepted.');
        } catch (CartException $error) {
            $this->assertSame('cart.product_unavailable', $error->errorCode());
            $this->assertTrue($this->cart()->isEmpty());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidPurchasePrices(): iterable
    {
        yield 'changed source' => [new StripePriceReference('other')];
        yield 'changed currency' => [Money::of('8', 'USD')];
        yield 'negative price' => [Money::of('-1', 'EUR')];
        yield 'fractional cent' => [Money::of('8.001', 'EUR', new CustomContext(scale: 3))];
        yield 'untyped amount' => ['8.00'];
    }

    public function testConflictRefreshesTheSameCartAndStillRejectsTheSubmittedRevision(): void
    {
        $page = $this->product();
        $cart = $this->cart()->add($page->id());
        $this->assertSame('16.00', (string) $cart->subtotal()?->getAmount());
        $submittedRevision = $cart->revision();
        $otherTab = $this->cart()->add($page->id());

        try {
            $cart->clear();
            $this->fail('Expected a revision conflict.');
        } catch (CartException $error) {
            $this->assertSame('cart.revision_conflict', $error->errorCode());
            $this->assertSame($cart, $error->cart());
            $this->assertNull($error->getPrevious());
        }

        $this->assertSame($otherTab->revision(), $cart->revision());
        $this->assertSame(2, $cart->totalQuantity());
        $this->assertSame('32.00', (string) $cart->subtotal()?->getAmount());

        try {
            $cart->remove($cart->items()[0]->id(), $submittedRevision);
            $this->fail('Expected a submitted revision conflict.');
        } catch (CartException $error) {
            $this->assertSame('cart.revision_conflict', $error->errorCode());
        }

        $this->assertSame(2, $this->cart()->totalQuantity());
        $cart->clear();
        $this->assertTrue($this->cart()->isEmpty());
    }

    public function testAddingAnItemCannotOverwriteACartChangeMadeByItsProductResolver(): void
    {
        $giftRevision = null;
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => function (string $reference) use (&$giftRevision): Product {
                if ($reference === 'shirt' && $giftRevision === null) {
                    $giftRevision = $this->cart()->add('gift')->revision();
                }

                return new Product($reference, $reference, false, new Price(Money::of('10', 'EUR')));
            }],
        ]]);

        $cart = $this->cart();

        try {
            $cart->add('shirt');
            $this->fail('Expected a revision conflict.');
        } catch (CartException $error) {
            $this->assertSame('cart.revision_conflict', $error->errorCode());
            $this->assertSame($cart, $error->cart());
        }

        $this->assertSame($giftRevision, $this->cart()->revision());
        $this->assertSame($giftRevision, $cart->revision());
        $this->assertCount(1, $cart->items());
        $this->assertSame('gift', $cart->items()[0]->request()->reference());
    }

    public function testInvalidMutationsLeaveSelectionsUnchanged(): void
    {
        $cart = $this->cart()->add($this->product()->id());
        $revision = $cart->revision();

        foreach ([
            fn() => $cart->add('missing'),
            fn() => $cart->add('shirt', 0),
            fn() => $cart->update($cart->items()[0]->id(), 0),
            fn() => $cart->remove('missing'),
            fn() => $cart->clear(''),
        ] as $operation) {
            try {
                $operation();
                $this->fail('Expected a rejected operation.');
            } catch (CartException $error) {
                $this->assertStringStartsWith('cart.', $error->errorCode());
            }

            $this->assertSame($revision, $this->cart()->revision());
        }
    }

    public function testSavedCartItemBecomesUnavailableWhenItsReferenceResolvesToAnotherProduct(): void
    {
        $reference = 'shirt';
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function () use (&$reference): Product {
                return new Product($reference, 'Product', false, new Price(Money::of('10', 'EUR')));
            }],
        ]]);
        $original = $this->cart()->add('shirt');

        $reference = 'replacement';
        $cart = $this->cart();

        $this->assertSame('cart.product_unavailable', $cart->errors()[0]->code());
        $this->assertNull($cart->shippingQuote());
        $this->assertNull($cart->items()[0]->product());
        $this->assertSame($original->revision(), $cart->revision());

        try {
            $cart->update($cart->items()[0]->id(), 2);
            $this->fail('A quantity update cannot substitute a different product.');
        } catch (CartException $error) {
            $this->assertSame('cart.product_unavailable', $error->errorCode());
            $this->assertSame($original->revision(), $cart->revision());
        }
    }

    public function testMissingCurrencyProducesAnErrorInsteadOfAFalseZeroSubtotal(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => ['settings' => ['currency' => null]]]);
        $cart = $this->cart();
        $this->assertFalse($cart->isAvailable());
        $this->assertTrue($cart->hasErrors());
        $this->assertNull($cart->currency());
        $this->assertNull($cart->subtotal());
        $this->assertSame('cart.configuration_invalid', $cart->errors()[0]->code());
        $cart->clear();
        $this->assertTrue($cart->isEmpty());
    }

    /** @param array<string, string|null> $settings */
    #[DataProvider('invalidCartSettings')]
    public function testBrokenStoreConfigurationIsReportedOnceAndSavedItemsRemainRemovable(array $settings): void
    {
        $this->restart(['programmatordev.stripe-checkout' => ['settings' => $settings]]);
        $store = new KirbySessionCartStore($this->kirby->session(), Uuid::generate(...));
        $store->mutate(static fn(CartSnapshot $current): CartSnapshot => new CartSnapshot(
            $current->id(),
            'saved-revision',
            [
                new CartEntry('saved-shirt', new ProductRequest('shirt', 2)),
                new CartEntry('saved-bag', new ProductRequest('bag')),
            ],
            $current->createdAt(),
            $current->updatedAt(),
        ));
        $cart = $this->cart();
        $this->assertFalse($cart->isAvailable());
        $this->assertCount(1, $cart->errors());
        $this->assertSame('cart.configuration_invalid', $cart->errors()[0]->code());
        $this->assertNull($cart->errors()[0]->itemId());
        $this->assertNull($cart->subtotal());
        $this->assertSame(3, $cart->totalQuantity());
        $this->assertSame(2, $cart->count());
        $this->assertSame([], $cart->items());
        $this->assertNull($cart->item('saved-shirt'));
        $this->assertNull($cart->shippingQuote());
        $this->assertSame([], $cart->shippingCountryOptions());
        $cart->remove('saved-shirt', 'saved-revision');
        $this->assertSame(1, $cart->count());
        $cart->clear();

        $this->assertTrue($cart->isEmpty());
        $this->assertNull($cart->subtotal());
    }

    /** @return iterable<string, array{array<string, string|null>}> */
    public static function invalidCartSettings(): iterable
    {
        yield 'invalid Checkout mode' => [['uiMode' => 'invalid']];
        yield 'missing currency' => [['currency' => null]];
        yield 'Stripe pricing without a server key' => [['priceSource' => 'stripe']];
    }

    public function testSiteScopedApiDoesNotReadAnotherActiveAppsCart(): void
    {
        $plugin = new StripeCheckout($this->kirby);
        $first = $this->cart()->add($this->product()->id());
        $other = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => ['settings' => ['currency' => 'JPY']],
        ]);

        try {
            $second = (new StripeCheckout($other->app()))->cart();
            $this->assertNotNull($second);
            $this->assertTrue($second->isEmpty());
            $this->assertSame('JPY', $second->currency()?->getCurrencyCode());
            $reread = $plugin->cart();
            $this->assertNotNull($reread);
            $this->assertSame($first->revision(), $reread->revision());
            $this->assertSame('EUR', $reread->currency()?->getCurrencyCode());
            $this->assertSame('16.00', (string) $reread->subtotal()?->getAmount());
        } finally {
            $other->close();
            \Kirby\Cms\App::instance($this->kirby);
        }
    }

    public function testPartialFailuresNeverReturnAPartialSubtotal(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => ['products' => ['resolver' => static fn(string $reference): Product => new Product(
            $reference,
            'Product',
            false,
            new Price(Money::of('16.00', 'EUR')),
        )]]]);
        $cart = $this->cart()->add('first')->add('second', PHP_INT_MAX - 1);
        $this->assertSame(PHP_INT_MAX, $cart->totalQuantity());
        $this->assertFalse($cart->items()[0]->hasErrors());
        $this->assertTrue($cart->items()[1]->hasErrors());
        $this->assertNull($cart->subtotal());
        $remaining = $cart->remove($cart->items()[1]->id());
        $this->assertSame('16.00', (string) $remaining->subtotal()?->getAmount());
    }

    public function testResolutionUsesCurrentLanguageAndUserAndSanitizesFailures(): void
    {
        $state = new class {
            public bool $fail = false;
        };
        $this->restart(['programmatordev.stripe-checkout' => [
            'products' => ['resolver' => static function (string $reference, ProductResolutionContext $context) use ($state): Product {
                if ($state->fail) {
                    throw new RuntimeException('secret_token private/customer/data');
                }

                return new Product($reference, $context->languageCode() . ':' . ($context->user()?->id() ?? 'guest'), false, new Price(Money::of('2.00', 'EUR')));
            }],
        ]], languages: [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
            ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
        ]);
        $this->kirby->setCurrentLanguage('en');
        $cart = $this->cart()->add('external-product');
        $this->assertSame('en:kirby', $cart->items()[0]->product()?->name());
        $revision = $cart->revision();
        $this->kirby->setCurrentLanguage('pt');
        $this->assertSame('pt:kirby', $cart->items()[0]->product()->name());
        $this->kirby->impersonate(null);
        $this->assertSame('pt:guest', $cart->items()[0]->product()->name());
        $this->assertSame($revision, $cart->revision());
        // Reusing the same Cart must refresh the injected resolver too, not just a newly obtained Cart after a language or authentication change.
        $cart->update($cart->items()[0]->id(), 2);
        $this->assertSame('pt:guest', $cart->items()[0]->product()->name());
        $this->kirby->setCurrentLanguage('en');
        $this->kirby->impersonate('kirby');
        $cart->add('external-product');
        $this->assertSame('en:kirby', $cart->items()[0]->product()->name());
        $this->kirby->setCurrentLanguage('pt');
        $this->kirby->impersonate(null);
        $state->fail = true;
        $invalid = $this->cart();
        $this->assertSame('cart.provider_unavailable', $invalid->errors()[0]->code());
        $this->assertSame('A informação do produto está temporariamente indisponível. Tente novamente.', $invalid->errors()[0]->message());
        $this->assertStringNotContainsString('secret_token', serialize($invalid->errors()));
        $invalid->clear();
        $this->assertTrue($invalid->isEmpty());
    }

    public function testStoredPayloadContainsSelectionsOnlyAndPreservesUnrelatedSessionData(): void
    {
        $this->kirby->session()->data()->set('unrelated', ['hello' => 'world']);
        $this->cart()->add($this->product()->id());
        $payload = $this->kirby->session()->data()->get(KirbySessionCartStore::KEY);
        $this->assertIsArray($payload);
        $this->assertSame(['schema', 'id', 'revision', 'createdAt', 'updatedAt', 'shippingCountry', 'entries'], array_keys($payload));
        $this->assertStringNotContainsString('16.00', serialize($payload));
        $this->assertSame(['hello' => 'world'], $this->kirby->session()->data()->get('unrelated'));
    }

    public function testNativeLoginLogoutAndAnotherLoginPreserveTheGuestCart(): void
    {
        $cart = $this->cart()
            ->add($this->product()->id(), 2)
            ->updateShippingCountry('PT');
        $firstUser = $this->kirby->users()->create(['email' => 'first@example.test', 'role' => 'admin', 'password' => 'test-password-123']);
        $secondUser = $this->kirby->users()->create(['email' => 'second@example.test', 'role' => 'admin', 'password' => 'test-password-456']);
        $this->kirby->impersonate(null);
        $session = $this->kirby->session();
        $token = $session->token();
        $firstUser->loginPasswordless();
        $this->assertNotSame($token, $session->token());
        $this->assertSame($cart->revision(), $this->cart()->revision());
        $this->assertSame(2, $this->cart()->totalQuantity());
        $this->assertSame('PT', $this->cart()->shippingCountry());
        $token = $session->token();
        $firstUser->logout();
        $this->assertNotSame($token, $session->token());
        $this->assertSame($cart->revision(), $this->cart()->revision());
        $secondUser->loginPasswordless();
        $this->assertSame($cart->revision(), $this->cart()->revision());
        $this->assertSame($cart->items()[0]->id(), $this->cart()->items()[0]->id());
        $this->assertSame('PT', $this->cart()->shippingCountry());
        $this->assertSame(300, $session->timeout());
    }

    public function testStripePricesAreReusedWithinEachCartOperationAndRetrievedFreshForTheNext(): void
    {
        $this->restart(['programmatordev.stripe-checkout' => [
            'settings' => [
                'priceSource' => 'stripe',
                'successDestination' => '/complete',
                'cancelDestination' => '/cart',
            ],
            'stripe' => [
                'secretKey' => 'sk_test_cart_fixture',
                'webhookSecret' => 'whsec_test_cart_fixture',
            ],
        ]]);
        $page = $this->product()->update(['stripePrice' => 'price_fixture']);
        $other = $this->kirby->site()->createChild([
            'slug' => 'bag',
            'template' => 'default',
            'content' => [
                'title' => 'Bag',
                'stripePrice' => 'price_fixture',
            ],
        ])->changeStatus('unlisted');
        $stripe = new class {
            public int $amount = 2000;
            public bool $active = true;
            public int $requests = 0;
        };
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturnCallback(static function (string $method, string $url) use ($stripe): array {
            $priceId = match (parse_url($url, PHP_URL_PATH)) {
                '/v1/prices/price_fixture' => 'price_fixture',
                '/v1/prices/price_other' => 'price_other',
                default => throw new RuntimeException('Unexpected Stripe request.'),
            };
            $unitAmount = $priceId === 'price_fixture' ? $stripe->amount : 1000;
            $stripe->requests++;

            return [json_encode([
                'id' => $priceId, 'object' => 'price', 'active' => $priceId === 'price_fixture' ? $stripe->active : true,
                'billing_scheme' => 'per_unit', 'currency' => 'eur', 'type' => 'one_time',
                'unit_amount' => $unitAmount, 'unit_amount_decimal' => (string) $unitAmount,
                'custom_unit_amount' => null, 'nickname' => null, 'recurring' => null,
                'tax_behavior' => 'unspecified', 'tiers_mode' => null, 'transform_quantity' => null,
                'product' => [
                    'id' => 'prod_fixture', 'object' => 'product', 'active' => true, 'name' => 'Stripe shirt',
                    'description' => "Stripe line one\nStripe line two", 'images' => [], 'tax_code' => null,
                ],
            ], JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($client);
        $cart = $this->cart()->add($page->id(), 2);
        $this->assertSame('40.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame(1, $stripe->requests);

        $stripe->amount = 2500;
        $cart->add(self::uuidString($page));
        $this->assertSame('75.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame(2, $stripe->requests);

        $cart->add($other->id());
        $this->assertCount(2, $cart->items());
        $this->assertSame('100.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame(3, $stripe->requests);

        $stripe->amount = 3000;
        $freshCart = $this->cart();
        $this->assertSame('120.00', (string) $freshCart->subtotal()?->getAmount());
        $this->assertSame($cart->revision(), $freshCart->revision());
        $this->assertSame(4, $stripe->requests);

        $stripe->amount = 3500;
        $cart->update($cart->items()[0]->id(), 4);
        $this->assertSame('175.00', (string) $cart->subtotal()?->getAmount());
        $this->assertSame(5, $stripe->requests);

        $stripe->requests = 0;
        $directSelection = new DirectSelection([
            new ProductRequest(self::uuidString($page)),
            new ProductRequest(self::uuidString($other)),
        ]);
        $checkoutResolver = (new RuntimeFactory($this->kirby))->checkoutResolver();
        $this->assertSame('70.00', (string) $checkoutResolver->resolveDirectCheckoutContext($directSelection)->subtotal()->getAmount());
        $this->assertSame(1, $stripe->requests);

        $stripe->amount = 4000;
        $this->assertSame('80.00', (string) $checkoutResolver->resolveDirectCheckoutContext($directSelection)->subtotal()->getAmount());
        $this->assertSame(2, $stripe->requests);

        $stripe->amount = 3500;
        $other->update(['stripePrice' => 'price_other']);
        $this->assertSame('150.00', (string) $this->cart()->subtotal()?->getAmount());
        $this->assertSame(4, $stripe->requests);

        $submissionData = (new StripeCheckout($this->kirby))->checkout()->submissionData();
        $stripe->active = false;
        $stripe->requests = 0;

        $checkoutSubmissionInput = new CheckoutSubmissionInput(
            checkoutSource: CheckoutSource::Cart,
            attemptToken: new AttemptToken($submissionData['attemptToken']),
            cartRevision: $submissionData['revision'] ?? null,
            directSelection: null,
        );
        $acceptedAt = new DateTimeImmutable();
        $checkoutSubmissionResolver = (new RuntimeFactory($this->kirby))->checkoutSubmissionResolver($checkoutSubmissionInput);
        $checkoutSubmissionAuthorization = $checkoutSubmissionResolver->authorize($acceptedAt);

        try {
            $checkoutSubmissionResolver->resolve($checkoutSubmissionAuthorization, $acceptedAt);
            $this->fail('Checkout must reject a Price archived after the cart was displayed.');
        } catch (InvalidProductException $error) {
            $this->assertSame(ProductErrorCode::STRIPE_PRICE_INELIGIBLE, $error->errorCode());
            $this->assertSame(1, $stripe->requests);
        }

        $unavailableCart = $this->cart();
        $this->assertNull($unavailableCart->subtotal());
        $this->assertTrue($unavailableCart->hasErrors());

        try {
            $cart->add($page->id());
            $this->fail('An archived price cannot be added.');
        } catch (CartException $error) {
            $this->assertSame('cart.product_unavailable', $error->errorCode());
        }

        $stripe->requests = 0;
        $cart = $this->cart()->clear();
        $this->assertSame(0, $stripe->requests);
        $this->assertTrue($cart->isEmpty());
    }

    public function testCartErrorsRespectConfiguredTranslationOverrides(): void
    {
        $this->restart([
            'locale' => [
                'LC_ALL' => 'en_US',
                'LC_MESSAGES' => 'pt_PT.UTF-8',
            ],
            'programmatordev.stripe-checkout' => [
                'settings' => ['currency' => null],
                'translations' => ['pt_PT' => ['cart.configuration_invalid' => 'A loja não está pronta.']],
            ],
        ]);
        $this->assertSame('A loja não está pronta.', $this->cart()->errors()[0]->message());
    }

    public function testUntranslatedCartErrorsFallBackToEnglishRegardlessOfTheCurrencyFormat(): void
    {
        $this->restart(
            options: ['programmatordev.stripe-checkout' => ['settings' => ['currency' => null]]],
            languages: [
                ['code' => 'pt', 'default' => true, 'locale' => 'pt_PT'],
                ['code' => 'fr', 'locale' => [LC_ALL => 'fr_FR', LC_MONETARY => 'pt_PT']],
            ],
        );
        $this->kirby->setCurrentLanguage('fr');

        $this->assertSame('The store settings need attention. Please try again later.', $this->cart()->errors()[0]->message());
    }

    private function product(): Page
    {
        return $this->kirby->site()->createChild([
            'slug' => 'shirt', 'template' => 'default',
            'content' => ['title' => 'Shirt', 'price' => '16.00'],
        ])->changeStatus('unlisted');
    }

    private function cart(): Cart
    {
        $cart = (new StripeCheckout($this->kirby))->cart();
        $this->assertNotNull($cart);

        return $cart;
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
            'session' => ['durationNormal' => 900, 'timeout' => 300],
            'programmatordev.stripe-checkout' => ['settings' => ['currency' => 'EUR', 'defaultRequiresShipping' => false]],
        ], $options);
        $this->environment = KirbyTestEnvironment::start(options: $mergedOptions, languages: $languages);
        $this->kirby = $this->environment->app();
    }
}
