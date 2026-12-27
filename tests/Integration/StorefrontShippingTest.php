<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DOMElement;
use Kirby\Cms\Page;
use Kirby\Filesystem\Dir;
use Kirby\Toolkit\Dom;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class StorefrontShippingTest extends KirbyTestCase
{
    #[DataProvider('shippingRequirements')]
    public function testDirectCheckoutRequestsACountryOnlyWhenShippingIsRequired(
        bool $defaultRequiresShipping,
        string $requiresShipping,
        bool $expectsShippingCountry,
    ): void {
        $productPage = $this->productPage($defaultRequiresShipping, $requiresShipping);
        $dom = new Dom($productPage->render());
        $form = $dom->query('//form[.//input[@name="source" and @value="direct"]]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $form);
        $select = $dom->query('.//select[@name="shippingCountry"]', $form)->item(0);

        if (!$expectsShippingCountry) {
            $this->assertNull($select);

            return;
        }

        $this->assertInstanceOf(DOMElement::class, $select);
        $this->assertTrue($select->hasAttribute('required'));
        $this->assertFalse($select->hasAttribute('disabled'));
        $this->assertCount(1, $dom->query('option[@value="PT"]', $select));
    }

    /** @return iterable<string, array{bool, string, bool}> */
    public static function shippingRequirements(): iterable
    {
        yield 'store requires shipping' => [true, 'inherit', true];
        yield 'store does not require shipping' => [false, 'inherit', false];
        yield 'digital override' => [true, 'no', false];
        yield 'physical override' => [false, 'yes', true];
    }

    public function testNativeFormAllowsEitherShippingChoiceForMixedVariants(): void
    {
        $productPage = $this->productPage(defaultRequiresShipping: false, requiresShipping: 'inherit');
        $productPage = $productPage->update(['options' => [
            'options' => [[
                'id' => 'format',
                'label' => 'Format',
                'values' => [
                    [
                        'id' => 'digital',
                        'label' => 'Digital',
                    ],
                    [
                        'id' => 'printed',
                        'label' => 'Printed',
                    ],
                ],
            ]],
            'variants' => [
                [
                    'id' => 'download',
                    'selectedOptions' => ['format' => 'digital'],
                ],
                [
                    'id' => 'print',
                    'selectedOptions' => ['format' => 'printed'],
                    'requiresShipping' => 'yes',
                ],
            ],
        ]]);

        // A native form cannot update the country field when the shopper switches to Printed.
        $dom = new Dom($productPage->render());
        $select = $dom->query('//select[@name="shippingCountry"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $select);
        $this->assertFalse($select->hasAttribute('disabled'));
        $this->assertFalse($select->hasAttribute('required'));
        $this->assertCount(1, $dom->query('option[@value="PT"]', $select));
        $this->assertCount(1, $dom->query('//select[@name="items[0][options][format]"]/option[@value="printed"]'));
    }

    public function testPhysicalVariantKeepsItsShippingCountryWhenMissingFromThePriceCatalogue(): void
    {
        $productPage = $this->productPage(
            defaultRequiresShipping: false,
            requiresShipping: 'inherit',
            priceSource: PriceSource::Stripe,
        );
        $productPage = $productPage->update(['options' => [
            'options' => [[
                'id' => 'format',
                'label' => 'Format',
                'values' => [[
                    'id' => 'printed',
                    'label' => 'Printed',
                ]],
            ]],
            'variants' => [[
                'id' => 'print',
                'selectedOptions' => ['format' => 'printed'],
                'stripePriceId' => 'price_printed',
                'requiresShipping' => 'yes',
            ]],
        ]]);
        $client = $this->createStub(ClientInterface::class);
        $client->method('request')->willReturn(['{"object":"list","data":[],"has_more":false}', 200, []]);
        ApiRequestor::setHttpClient($client);

        $dom = new Dom($productPage->render());
        $select = $dom->query('//select[@name="shippingCountry"]')->item(0);
        $this->assertInstanceOf(DOMElement::class, $select);
        $this->assertTrue($select->hasAttribute('required'));
        $this->assertFalse($select->hasAttribute('disabled'));
        $this->assertCount(1, $dom->query('option[@value="PT"]', $select));
    }

    private function productPage(
        bool $defaultRequiresShipping,
        string $requiresShipping,
        PriceSource $priceSource = PriceSource::Kirby,
    ): Page {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout' => [
                'cart' => ['enabled' => false],
                'settings' => [
                    'currency' => 'EUR',
                    'priceSource' => $priceSource->value,
                    'defaultRequiresShipping' => $defaultRequiresShipping,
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
                'stripe' => [
                    'secretKey' => 'sk_test_server',
                    'webhookSecret' => 'whsec_test_hook',
                ],
            ]],
            request: [
                'method' => 'GET',
                'url' => 'https://kirby-stripe-checkout.test/products/book',
            ],
            beforeApp: static function (TestWorkspace $workspace): void {
                $storefront = dirname(__DIR__, 2) . '/site';
                Dir::copy($storefront . '/templates', $workspace->roots()['site'] . '/templates');
                Dir::copy($storefront . '/snippets', $workspace->roots()['site'] . '/snippets');
            },
        );
        $this->kirby = $this->environment->app();
        $catalogue = $this->kirby->site()->createChild([
            'slug' => 'products',
            'template' => 'products',
            'content' => ['title' => 'Products'],
        ])->changeStatus('unlisted');

        return $catalogue->createChild([
            'slug' => 'book',
            'template' => 'product',
            'content' => [
                'title' => 'Book',
                'price' => '10.00',
                'requiresShipping' => $requiresShipping,
            ],
        ])->changeStatus('unlisted');
    }
}
