<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\InvalidShippingQuoteException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use RuntimeException;

final class ShippingQuoteRuntimeTest extends KirbyTestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    public function testRuntimeUsesTheConfiguredZonesByDefault(): void
    {
        $this->restart([
            self::PREFIX => [
                'cart' => ['enabled' => false],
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
                    ]],
                ],
            ],
        ]);

        $stripeCheckout = new StripeCheckout($this->kirby);
        $this->assertNull($stripeCheckout->cart());
        $this->assertSame(['PT' => 'Portugal'], $stripeCheckout->shippingCountryOptions());

        $quote = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
            self::checkout(),
            self::shipping(),
        );

        $this->assertNotNull($quote);
        $this->assertSame('standard', $quote->options()[0]->key());
        $this->assertSame('4.90', (string) $quote->options()[0]->amount()->getAmount());
    }

    public function testShippingCountryLabelsFollowTheOwningSiteLanguage(): void
    {
        $options = self::zoneConfiguration(countries: ['DE', 'AC']);
        $languages = [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US'],
            ['code' => 'pt', 'locale' => 'pt_PT'],
        ];

        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start($options, languages: $languages);
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('pt');
        $this->kirby->setCurrentTranslation('pt');
        $portugueseCheckout = new StripeCheckout($this->kirby);

        $english = KirbyTestEnvironment::start($options, languages: $languages);

        try {
            $englishCheckout = new StripeCheckout($english->app());

            $this->assertSame([
                'AC' => 'Ascension Island',
                'DE' => 'Germany',
            ], $englishCheckout->shippingCountryOptions());
            $this->assertSame([
                'DE' => 'Alemanha',
                'AC' => 'Ilha de Ascensão',
            ], $portugueseCheckout->shippingCountryOptions());
        } finally {
            $english->close();
            App::instance($this->kirby);
        }
    }

    public function testConfiguredResolverReplacesTheBuiltInZones(): void
    {
        $receivedCheckout = null;
        $receivedShipping = null;
        $this->restart([
            self::PREFIX => [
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
                    ]],
                ],
                'shipping' => [
                    'resolver' => static function (
                        CheckoutContext $checkout,
                        ShippingContext $shipping,
                    ) use (&$receivedCheckout, &$receivedShipping): ShippingQuote {
                        $receivedCheckout = $checkout;
                        $receivedShipping = $shipping;

                        return ShippingQuote::available([
                            new ShippingOption(
                                key: 'custom',
                                label: 'Custom carrier',
                                amount: Money::of('8.00', 'EUR'),
                            ),
                        ]);
                    },
                ],
            ],
        ]);
        $checkout = self::checkout();
        $shipping = self::shipping();

        $quote = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
            $checkout,
            $shipping,
        );

        $this->assertSame($checkout, $receivedCheckout);
        $this->assertSame($shipping, $receivedShipping);
        $this->assertNotNull($quote);
        $this->assertSame('custom', $quote->options()[0]->key());
    }

    public function testQuoteFilterCanDecorateTheResolvedQuote(): void
    {
        $received = null;
        $this->restart([
            self::PREFIX => [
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
                    ]],
                ],
            ],
        ], hooks: [
            'programmatordev.stripe-checkout.shipping.quote' => function (
                ShippingQuote $quote,
                CheckoutContext $checkout,
                ShippingContext $shipping,
            ) use (&$received): ShippingQuote {
                $received = [$quote, $checkout, $shipping];

                return ShippingQuote::available([
                    new ShippingOption(
                        key: 'free',
                        label: 'Free delivery',
                        amount: Money::zero($checkout->currency()),
                    ),
                ]);
            },
        ]);
        $checkout = self::checkout();
        $shipping = self::shipping();

        $quote = (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
            $checkout,
            $shipping,
        );

        $this->assertNotNull($received);
        $this->assertSame('standard', $received[0]->options()[0]->key());
        $this->assertSame($checkout, $received[1]);
        $this->assertSame($shipping, $received[2]);
        $this->assertNotNull($quote);
        $this->assertSame('free', $quote->options()[0]->key());
    }

    public function testQuoteFilterOutputUsesTheCheckoutCurrency(): void
    {
        $this->restart(self::zoneConfiguration(), hooks: [
            'programmatordev.stripe-checkout.shipping.quote' => function (): ShippingQuote {
                return ShippingQuote::available([
                    new ShippingOption(
                        key: 'invalid',
                        label: 'Invalid currency',
                        amount: Money::of('5.00', 'USD'),
                    ),
                ]);
            },
        ]);

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
                self::checkout(),
                self::shipping(),
            );
            self::fail('The decorated quote should use the Checkout currency.');
        } catch (InvalidShippingQuoteException $error) {
            $this->assertSame(ShippingErrorCode::CURRENCY_MISMATCH, $error->errorCode());
        }
    }

    public function testQuoteFilterRequiresAShippingQuote(): void
    {
        $this->restart(self::zoneConfiguration(), hooks: [
            'programmatordev.stripe-checkout.shipping.quote' => function (): array {
                return [];
            },
        ]);

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
                self::checkout(),
                self::shipping(),
            );
            self::fail('The quote filter should return a ShippingQuote.');
        } catch (InvalidShippingQuoteException $error) {
            $this->assertSame(ShippingErrorCode::FILTER_INVALID, $error->errorCode());
        }
    }

    public function testQuoteFilterFailuresAreSanitized(): void
    {
        $this->restart(self::zoneConfiguration(), hooks: [
            'programmatordev.stripe-checkout.shipping.quote' => function (): never {
                throw new RuntimeException('Private carrier response.');
            },
        ]);

        try {
            (new RuntimeFactory($this->kirby))->checkoutResolver()->resolveShippingQuote(
                self::checkout(),
                self::shipping(),
            );
            self::fail('The quote filter failure should be normalized.');
        } catch (InvalidShippingQuoteException $error) {
            $this->assertSame(ShippingErrorCode::FILTER_FAILED, $error->errorCode());
            $this->assertStringNotContainsString('Private carrier response', $error->getMessage());
        }
    }

    private static function checkout(): CheckoutContext
    {
        return new CheckoutContext(
            items: [new CheckoutLineItem(new Product(
                request: new ProductRequest('page://product', 1, []),
                name: 'Product',
                requiresShipping: true,
                price: new Price(Money::of('20.00', 'EUR')),
            ))],
            languageCode: 'en',
            locale: 'en_US',
            userUuid: null,
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
        );
    }

    private static function shipping(): ShippingContext
    {
        return new ShippingContext(
            shippingCountry: 'PT',
        );
    }

    /**
     * @param list<string> $countries
     * @return array<string, mixed>
     */
    private static function zoneConfiguration(array $countries = ['PT']): array
    {
        return [
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'shippingZones' => [[
                        'name' => 'Delivery zone',
                        'scope' => 'selected_countries',
                        'countries' => $countries,
                        'options' => [[
                            'key' => 'standard',
                            'label' => 'Standard delivery',
                            'amount' => '4.90',
                        ]],
                    ]],
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $options
     * @param array<string, callable|list<callable>> $hooks
     */
    private function restart(array $options, array $hooks = []): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start($options, hooks: $hooks);
        $this->kirby = $this->environment->app();
    }
}
