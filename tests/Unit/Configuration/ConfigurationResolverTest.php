<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Configuration;

use Closure;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Collection\BillingAddressCollection;
use ProgrammatorDev\StripeCheckout\Collection\CustomFieldType;
use ProgrammatorDev\StripeCheckout\Collection\NameCollectionMode;
use ProgrammatorDev\StripeCheckout\Collection\TaxIdCollection;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Configuration\PageSettings;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\SettingSource;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingResolverInterface;

final class ConfigurationResolverTest extends TestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    public function testRetentionDefaultsPageValuesAndPhpLocks(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $defaults = $configurationResolver->settings([]);
        $this->assertTrue($defaults->cleanupIncompleteOrders());
        $this->assertSame(7, $defaults->incompleteOrderRetentionDays());
        $this->assertTrue($defaults->cleanupUnpaidOrders());
        $this->assertSame(30, $defaults->unpaidOrderRetentionDays());
        $pageSettings = new PageSettings(cleanupIncompleteOrders: 'false', incompleteOrderRetentionDays: '14', cleanupUnpaidOrders: 'false', unpaidOrderRetentionDays: '60');
        $settings = $configurationResolver->settings([
            self::PREFIX . '.settings.cleanupIncompleteOrders' => true,
            self::PREFIX . '.settings.unpaidOrderRetentionDays' => 90,
        ], $pageSettings);
        $this->assertTrue($settings->cleanupIncompleteOrders());
        $this->assertSame(14, $settings->incompleteOrderRetentionDays());
        $this->assertFalse($settings->cleanupUnpaidOrders());
        $this->assertSame(90, $settings->unpaidOrderRetentionDays());
        $this->assertTrue($settings->setting('cleanupIncompleteOrders')?->isLocked());
        $this->assertFalse($settings->setting('cleanupIncompleteOrders')->shadowedValue());
        $this->assertSame(SettingSource::Page, $settings->setting('incompleteOrderRetentionDays')?->source());
        $this->assertNull($settings->setting('housekeeping'));
    }

    #[DataProvider('pageRetentionValues')]
    public function testNormalizesPageRetentionValuesAtTheInputBoundary(string $name, mixed $value, bool|int|null $expected): void
    {
        $pageSettings = new PageSettings(...[$name => $value]);

        $this->assertSame($expected, $pageSettings->value($name));
    }

    /** @return iterable<string, array{string, mixed, bool|int|null}> */
    public static function pageRetentionValues(): iterable
    {
        yield 'native toggle' => ['cleanupIncompleteOrders', true, true];
        yield 'native false toggle' => ['cleanupUnpaidOrders', false, false];
        yield 'text toggle' => ['cleanupIncompleteOrders', 'true', true];
        yield 'text false toggle' => ['cleanupUnpaidOrders', 'false', false];
        yield 'native retention days' => ['incompleteOrderRetentionDays', 14, 14];
        yield 'text retention days' => ['unpaidOrderRetentionDays', '60', 60];
        yield 'empty toggle remains unset' => ['cleanupIncompleteOrders', '', null];
        yield 'null retention remains unset' => ['unpaidOrderRetentionDays', null, null];
    }

    #[DataProvider('invalidPageRetentionValues')]
    public function testRejectsInvalidPageRetentionValuesWithTheirSettingPath(string $name, mixed $value): void
    {
        try {
            new PageSettings(...[$name => $value]);
            $this->fail('Expected invalid Page retention input to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame('persistence.content_invalid', $error->errorCode());
            $this->assertSame('settings.' . $name, $error->path());
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidPageRetentionValues(): iterable
    {
        yield 'numeric toggle' => ['cleanupIncompleteOrders', 1];
        yield 'numeric text toggle' => ['cleanupUnpaidOrders', '0'];
        yield 'boolean days' => ['incompleteOrderRetentionDays', true];
        yield 'whole-valued float days' => ['unpaidOrderRetentionDays', 1.0];
        yield 'fractional text days' => ['incompleteOrderRetentionDays', '1.5'];
        yield 'zero days' => ['unpaidOrderRetentionDays', 0];
        yield 'negative days' => ['incompleteOrderRetentionDays', '-1'];
    }

    public function testBatchSizeAndDeliveryRetentionResolveIndependently(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $this->assertSame(25, $configurationResolver->housekeepingBatchSize([]));
        $this->assertSame(30, $configurationResolver->lifecycleDeliveryPayloadRetentionDays([]));
        $this->assertSame(100, $configurationResolver->housekeepingBatchSize([
            self::PREFIX . '.housekeeping.batchSize' => 100,
            self::PREFIX . '.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 0,
        ]));
        $this->assertSame(14, $configurationResolver->lifecycleDeliveryPayloadRetentionDays([
            self::PREFIX . '.housekeeping.batchSize' => 0,
            self::PREFIX . '.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 14,
        ]));
        $this->assertSame(2, $configurationResolver->housekeepingBatchSize([
            self::PREFIX => ['housekeeping' => ['batchSize' => 1]],
            self::PREFIX . '.housekeeping.batchSize' => 2,
        ]));
    }

    #[DataProvider('invalidRetentionSettings')]
    public function testRejectsInvalidRetentionPhpValues(string $name, mixed $value): void
    {
        try {
            (new ConfigurationResolver())->settings([self::PREFIX => ['settings' => [$name => $value]]]);
            $this->fail('Expected invalid settings to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame('settings.' . $name, $error->path());
        }
    }

    /** @return iterable<array{string, mixed}> */
    public static function invalidRetentionSettings(): iterable
    {
        yield ['cleanupIncompleteOrders', 'true'];
        yield ['cleanupUnpaidOrders', 0];
        yield ['incompleteOrderRetentionDays', 0];
        yield ['incompleteOrderRetentionDays', -1];
        yield ['incompleteOrderRetentionDays', '7'];
        yield ['unpaidOrderRetentionDays', 2.5];
        yield ['unpaidOrderRetentionDays', true];
    }

    public function testOrderNumberFormatterSupportsDottedOptionsAndValidatesTheGroup(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $formatter = static fn(string $uuid): string => 'CUSTOM';
        $options = [self::PREFIX . '.orders.numberFormatter' => $formatter];
        $this->assertSame($formatter, $configurationResolver->orderNumberFormatter($options));
        $this->assertNull($configurationResolver->orderNumberFormatter([]));
        $invalid = [null, false, ['numberFormatter' => 'trim']];

        foreach ($invalid as $orders) {
            try {
                $configurationResolver->orderNumberFormatter([self::PREFIX => ['orders' => $orders]]);
                $this->fail('Expected invalid Order options to be rejected.');
            } catch (ConfigurationException $error) {
                $this->assertContains($error->path(), ['orders', 'orders.numberFormatter']);
            }
        }
    }

    public function testResolvesTheInternalDefaultWithoutCredentials(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $settings = $configurationResolver->settings([]);
        $stripeConfiguration = $configurationResolver->stripe([]);
        $priceSourceSetting = $settings->setting('priceSource');

        $this->assertSame(PriceSource::Kirby, $settings->priceSource());
        $this->assertNotNull($priceSourceSetting);
        $this->assertSame(PriceSource::Kirby->value, $priceSourceSetting->value());
        $this->assertSame(SettingSource::InternalDefault, $priceSourceSetting->source());
        $this->assertFalse($priceSourceSetting->isLocked());
        $this->assertFalse($priceSourceSetting->hasShadowedValue());
        $this->assertNull($priceSourceSetting->shadowedValue());
        $this->assertNull($settings->currency());
        $this->assertNull($settings->defaultRequiresShipping());
        $this->assertSame('hosted', $settings->uiMode()->value);
        $this->assertNull($settings->successDestination());
        $this->assertNull($settings->cancelDestination());
        $this->assertNull($settings->returnDestination());
        $this->assertSame(BillingAddressCollection::Auto, $settings->billingAddressCollection());
        $this->assertSame(NameCollectionMode::Optional, $settings->individualNameCollection());
        $this->assertSame(NameCollectionMode::Off, $settings->businessNameCollection());
        $this->assertFalse($settings->phoneNumberCollection());
        $this->assertSame(TaxIdCollection::Off, $settings->taxIdCollection());
        $this->assertFalse($settings->termsOfServiceConsent());
        $this->assertFalse($settings->promotionsConsent());
        $this->assertSame([], $settings->customFields());
        $this->assertFalse($settings->allowPromotionCodes());
        $this->assertFalse($stripeConfiguration->hasSecretKey());
        $this->assertFalse($stripeConfiguration->hasPublishableKey());
        $this->assertFalse($stripeConfiguration->hasWebhookSecret());
    }

    public function testResolvesNestedPhpConfigurationAndProvenance(): void
    {
        $options = [
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                    'priceSource' => 'stripe',
                ],
                'stripe' => [
                    'secretKey' => 'sk_test_secret',
                    'publishableKey' => 'pk_test_public',
                    'webhookSecret' => 'whsec_example',
                ],
            ],
        ];
        $configurationResolver = new ConfigurationResolver();
        $settings = $configurationResolver->settings($options);
        $stripeConfiguration = $configurationResolver->stripe($options);
        $priceSourceSetting = $settings->setting('priceSource');

        $this->assertSame(PriceSource::Stripe, $settings->priceSource());
        $this->assertSame('EUR', $settings->currency());
        $this->assertFalse($settings->defaultRequiresShipping());
        $this->assertNotNull($priceSourceSetting);
        $this->assertSame(SettingSource::Php, $priceSourceSetting->source());
        $this->assertTrue($priceSourceSetting->isLocked());
        $this->assertTrue($stripeConfiguration->hasSecretKey());
        $this->assertTrue($stripeConfiguration->hasPublishableKey());
        $this->assertTrue($stripeConfiguration->hasWebhookSecret());
        $this->assertSame(CredentialMode::Test, $stripeConfiguration->secretKeyMode());
        $this->assertSame(CredentialMode::Test, $stripeConfiguration->publishableKeyMode());
    }

    public function testResolvesFullyDottedConfiguration(): void
    {
        $options = [
            self::PREFIX . '.settings.priceSource' => 'stripe',
            self::PREFIX . '.settings.currency' => 'USD',
            self::PREFIX . '.settings.defaultRequiresShipping' => true,
            self::PREFIX . '.settings.uiMode' => 'embedded',
            self::PREFIX . '.settings.successDestination' => '/complete',
            self::PREFIX . '.settings.cancelDestination' => '/cancel',
            self::PREFIX . '.settings.returnDestination' => '/return',
            self::PREFIX . '.settings.billingAddressCollection' => 'required',
            self::PREFIX . '.settings.individualNameCollection' => 'required',
            self::PREFIX . '.settings.businessNameCollection' => 'optional',
            self::PREFIX . '.settings.phoneNumberCollection' => true,
            self::PREFIX . '.settings.taxIdCollection' => 'required_if_supported',
            self::PREFIX . '.settings.termsOfServiceConsent' => true,
            self::PREFIX . '.settings.promotionsConsent' => true,
            self::PREFIX . '.settings.allowPromotionCodes' => true,
            self::PREFIX . '.settings.customFields' => [[
                'key' => 'reference',
                'label' => 'Reference',
                'type' => 'text',
            ]],
            self::PREFIX . '.stripe.secretKey' => 'custom-server-key',
            self::PREFIX . '.stripe.publishableKey' => 'custom-public-key',
        ];
        $configurationResolver = new ConfigurationResolver();
        $settings = $configurationResolver->settings($options);
        $stripeConfiguration = $configurationResolver->stripe($options);

        $this->assertSame(PriceSource::Stripe, $settings->priceSource());
        $this->assertSame('USD', $settings->currency());
        $this->assertTrue($settings->defaultRequiresShipping());
        $this->assertSame('embedded', $settings->uiMode()->value);
        $this->assertSame('/complete', $settings->successDestination());
        $this->assertSame('/cancel', $settings->cancelDestination());
        $this->assertSame('/return', $settings->returnDestination());
        $this->assertSame(BillingAddressCollection::Required, $settings->billingAddressCollection());
        $this->assertSame(NameCollectionMode::Required, $settings->individualNameCollection());
        $this->assertSame(NameCollectionMode::Optional, $settings->businessNameCollection());
        $this->assertTrue($settings->phoneNumberCollection());
        $this->assertSame(TaxIdCollection::RequiredIfSupported, $settings->taxIdCollection());
        $this->assertTrue($settings->termsOfServiceConsent());
        $this->assertTrue($settings->promotionsConsent());
        $this->assertTrue($settings->allowPromotionCodes());
        $this->assertSame('reference', $settings->customFields()[0]->key());
        $this->assertSame(CredentialMode::Unknown, $stripeConfiguration->secretKeyMode());
        $this->assertSame(CredentialMode::Unknown, $stripeConfiguration->publishableKeyMode());
    }

    public function testAcceptsStripesMaximumCustomFieldIdentifierLengths(): void
    {
        $settings = (new ConfigurationResolver())->settings([
            self::PREFIX => [
                'settings' => [
                    'customFields' => [[
                        'key' => str_repeat('k', 200),
                        'label' => 'Reference',
                        'type' => 'dropdown',
                        'options' => [[
                            'value' => str_repeat('o', 100),
                            'label' => 'Option',
                        ]],
                    ]],
                ],
            ],
        ]);
        $customField = $settings->customFields()[0];

        $this->assertSame(200, strlen($customField->key()));
        $this->assertSame(100, strlen($customField->options()[0]->value()));
    }

    public function testOnlyRecognizedSettingsCanLockPanelFields(): void
    {
        $options = [
            self::PREFIX => [
                'settings' => [
                    'curency' => 'GBP',
                    'allowPromotionCodes' => false,
                ],
            ],
            self::PREFIX . '.settings.extra' => 'ignored',
        ];
        $configurationResolver = new ConfigurationResolver();
        $settings = $configurationResolver->settings($options, new PageSettings(currency: 'EUR'));

        $this->assertSame(['allowPromotionCodes'], $configurationResolver->lockedSettingNames($options));
        $this->assertSame('EUR', $settings->currency());
    }

    public function testDottedOptionsSelectTheWholeValueAndPreserveExplicitNullFields(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $renderer = static fn(): string => '';
        $options = [
            self::PREFIX => [
                'cart' => ['renderer' => null],
                'cart.renderer' => $renderer,
                'products' => ['fields' => [
                    'images' => ['cover', 'gallery'],
                    'description' => null,
                ]],
            ],
            self::PREFIX . '.products.fields.images' => ['photos'],
        ];

        $this->assertSame($renderer, $configurationResolver->cartRenderer($options));
        $fields = $configurationResolver->products($options)->fields();
        $this->assertSame(['photos'], $fields->images());
        $this->assertNull($fields->description());
    }

    public function testDottedNullFallsThroughToTheNestedValueForSettingsAndLocks(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $options = [
            self::PREFIX => ['settings' => ['currency' => 'GBP']],
            self::PREFIX . '.settings.currency' => null,
        ];

        $this->assertSame('GBP', $configurationResolver->settings($options)->currency());
        $this->assertSame(['currency'], $configurationResolver->lockedSettingNames($options));
    }

    public function testResolvesKirbysNormalizedDottedConfiguration(): void
    {
        $options = [
            self::PREFIX => [
                'settings.currency' => 'GBP',
                'settings.defaultRequiresShipping' => false,
                'settings.priceSource' => 'stripe',
                'stripe.secretKey' => 'sk_live_server',
                'stripe.publishableKey' => 'pk_live_public',
            ],
        ];
        $configurationResolver = new ConfigurationResolver();
        $settings = $configurationResolver->settings($options);
        $stripeConfiguration = $configurationResolver->stripe($options);

        $this->assertSame(PriceSource::Stripe, $settings->priceSource());
        $this->assertSame('GBP', $settings->currency());
        $this->assertFalse($settings->defaultRequiresShipping());
        $this->assertSame(CredentialMode::Live, $stripeConfiguration->secretKeyMode());
        $this->assertSame(CredentialMode::Live, $stripeConfiguration->publishableKeyMode());
    }

    public function testExplicitNullSettingFallsThroughToTheInternalDefault(): void
    {
        $settings = (new ConfigurationResolver())->settings([
            self::PREFIX => [
                'settings' => [
                    'priceSource' => null,
                ],
            ],
        ]);
        $priceSourceSetting = $settings->setting('priceSource');

        $this->assertSame(PriceSource::Kirby, $settings->priceSource());
        $this->assertNotNull($priceSourceSetting);
        $this->assertSame(SettingSource::InternalDefault, $priceSourceSetting->source());
        $this->assertFalse($priceSourceSetting->isLocked());
    }

    public function testResolvesLocalizedCustomFieldsFromPhpConfiguration(): void
    {
        $settings = (new ConfigurationResolver(languageCode: 'pt'))->settings([
            self::PREFIX => [
                'settings' => [
                    'customFields' => [
                        [
                            'key' => 'nif',
                            'label' => 'Tax number',
                            'labels' => ['pt' => 'NIF'],
                            'type' => 'text',
                            'minimumLength' => 9,
                            'maximumLength' => 9,
                        ],
                        [
                            'key' => 'delivery',
                            'label' => 'Delivery preference',
                            'type' => 'dropdown',
                            'required' => true,
                            'defaultValue' => 'morning',
                            'options' => [
                                [
                                    'value' => 'morning',
                                    'label' => 'Morning',
                                    'labels' => ['pt' => 'Manhã'],
                                ],
                                [
                                    'value' => 'afternoon',
                                    'label' => 'Afternoon',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ]);
        $fields = $settings->customFields();

        $this->assertCount(2, $fields);
        $this->assertSame('nif', $fields[0]->key());
        $this->assertSame('NIF', $fields[0]->label());
        $this->assertSame(CustomFieldType::Text, $fields[0]->type());
        $this->assertFalse($fields[0]->isRequired());
        $this->assertSame(9, $fields[0]->minimumLength());
        $this->assertSame(9, $fields[0]->maximumLength());
        $this->assertSame('Manhã', $fields[1]->options()[0]->label());
        $this->assertSame('Afternoon', $fields[1]->options()[1]->label());
        $this->assertSame('morning', $fields[1]->defaultValue());
        $customFieldsSetting = $settings->setting('customFields');
        $this->assertNotNull($customFieldsSetting);
        $this->assertTrue($customFieldsSetting->isLocked());
        $rawFields = $customFieldsSetting->value();
        $this->assertIsArray($rawFields);
        $rawField = $rawFields[0] ?? null;
        $this->assertIsArray($rawField);
        $this->assertSame('Tax number', $rawField['label'] ?? null);
        $rawDropdown = $rawFields[1] ?? null;
        $this->assertIsArray($rawDropdown);
        $rawOptions = $rawDropdown['options'] ?? null;
        $this->assertIsArray($rawOptions);
        $rawOption = $rawOptions[0] ?? null;
        $this->assertIsArray($rawOption);
        $this->assertSame('Morning', $rawOption['label'] ?? null);
        $this->assertSame(['pt' => 'Manhã'], $rawOption['labels'] ?? null);
    }

    #[DataProvider('invalidCollectionSettingProvider')]
    public function testRejectsInvalidCollectionSettings(string $name, mixed $value): void
    {
        try {
            (new ConfigurationResolver())->settings([self::PREFIX => ['settings' => [$name => $value]]]);
            $this->fail('Expected invalid settings to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame('settings.' . $name, $error->path());
        }
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidCollectionSettingProvider(): iterable
    {
        yield 'billing type' => ['billingAddressCollection', true];
        yield 'billing value' => ['billingAddressCollection', 'optional'];
        yield 'individual name' => ['individualNameCollection', 'auto'];
        yield 'business name' => ['businessNameCollection', 1];
        yield 'phone' => ['phoneNumberCollection', 'true'];
        yield 'tax ID' => ['taxIdCollection', 'required'];
        yield 'terms' => ['termsOfServiceConsent', 1];
        yield 'promotions consent' => ['promotionsConsent', 'false'];
        yield 'promotion codes' => ['allowPromotionCodes', 0];
    }

    /** @param array<mixed, mixed> $customFields */
    #[DataProvider('invalidCustomFieldsProvider')]
    public function testRejectsInvalidCustomFieldConfiguration(array $customFields, string $path): void
    {
        try {
            (new ConfigurationResolver())->settings([self::PREFIX => ['settings' => ['customFields' => $customFields]]]);
            $this->fail('Expected invalid settings to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame($path, $error->path());
        }
    }

    /** @return iterable<string, array{array<mixed, mixed>, string}> */
    public static function invalidCustomFieldsProvider(): iterable
    {
        $text = [
            'key' => 'reference',
            'label' => 'Reference',
            'type' => 'text',
        ];
        $dropdown = [
            'key' => 'delivery',
            'label' => 'Delivery',
            'type' => 'dropdown',
            'options' => [
                [
                    'value' => 'morning',
                    'label' => 'Morning',
                ],
            ],
        ];

        yield 'map instead of list' => [['field' => $text], 'settings.customFields'];
        yield 'more than three' => [[
            $text,
            [...$text, 'key' => 'second'],
            [...$text, 'key' => 'third'],
            [...$text, 'key' => 'fourth'],
        ], 'settings.customFields'];
        yield 'missing key' => [[array_diff_key($text, ['key' => true])], 'settings.customFields.0.key'];
        yield 'uppercase key' => [[[...$text, 'key' => 'Reference']], 'settings.customFields.0.key'];
        yield 'oversized key' => [[[...$text, 'key' => str_repeat('a', 201)]], 'settings.customFields.0.key'];
        yield 'duplicate key' => [[$text, $text], 'settings.customFields.1.key'];
        yield 'unknown type' => [[[...$text, 'type' => 'date']], 'settings.customFields.0.type'];
        yield 'invalid required type' => [[[...$text, 'required' => 'yes']], 'settings.customFields.0.required'];
        yield 'reversed bounds' => [[[...$text, 'minimumLength' => 10, 'maximumLength' => 5]], 'settings.customFields.0.maximumLength'];
        yield 'options on text' => [[[...$text, 'options' => $dropdown['options']]], 'settings.customFields.0.options'];
        yield 'empty dropdown' => [[[...$dropdown, 'options' => []]], 'settings.customFields.0.options'];
        yield 'oversized dropdown value' => [[[
            ...$dropdown,
            'options' => [[
                'value' => str_repeat('a', 101),
                'label' => 'Morning',
            ]],
        ]], 'settings.customFields.0.options.0.value'];
        yield 'length bound on dropdown' => [[[...$dropdown, 'minimumLength' => 1]], 'settings.customFields.0.minimumLength'];
        yield 'unknown default' => [[[...$dropdown, 'defaultValue' => 'evening']], 'settings.customFields.0.defaultValue'];
        yield 'invalid translated labels' => [[[...$text, 'labels' => ['invalid code' => 'Referência']]], 'settings.customFields.0.labels'];
        yield 'unknown property' => [[[...$text, 'placeholder' => 'Optional']], 'settings.customFields.0.placeholder'];
        yield 'invalid UTF-8 label' => [[[...$text, 'label' => "Invalid\xff"]], 'settings.customFields.0.label'];
        yield 'invalid UTF-8 translated label' => [[[...$text, 'labels' => ['pt' => "Invalid\xff"]]], 'settings.customFields.0.labels.pt'];
        yield 'invalid UTF-8 default' => [[[...$text, 'defaultValue' => "Invalid\xff"]], 'settings.customFields.0.defaultValue'];
        yield 'invalid UTF-8 option label' => [[[...$dropdown, 'options' => [[
            'value' => 'morning',
            'label' => "Invalid\xff",
        ]]]], 'settings.customFields.0.options.0.label'];
    }

    public function testResolvesProductDefaultsAndDottedFieldOverrides(): void
    {
        $productResolver = static fn(): never => throw new LogicException('Not called.');
        $products = (new ConfigurationResolver())->products([
            self::PREFIX . '.products.resolver' => $productResolver,
            self::PREFIX . '.products.fields.name' => 'productName',
            self::PREFIX . '.products.fields.description' => null,
            self::PREFIX . '.products.fields.images' => ['thumbnail', 'gallery'],
            self::PREFIX . '.products.fields.price' => 'unitPrice',
            self::PREFIX . '.products.fields.stripePrice' => 'paymentPrice',
            self::PREFIX . '.products.fields.taxCode' => 'taxClass',
        ]);

        $this->assertSame($productResolver, $products->resolver());
        $fields = $products->fields();
        $this->assertSame('productName', $fields->name());
        $this->assertNull($fields->description());
        $this->assertSame(['thumbnail', 'gallery'], $fields->images());
        $this->assertSame('sku', $fields->sku());
        $this->assertSame('unitPrice', $fields->price());
        $this->assertSame('paymentPrice', $fields->stripePrice());
        $this->assertSame('taxClass', $fields->taxCode());
        $this->assertSame('requiresShipping', $fields->requiresShipping());
        $this->assertSame('options', $fields->options());
    }

    public function testNullProductFieldMapKeepsDefaultsAndDottedOverrides(): void
    {
        $configurationResolver = new ConfigurationResolver();
        $products = ['fields' => null];
        $defaults = $configurationResolver->products([self::PREFIX => ['products' => $products]]);
        $this->assertSame('price', $defaults->fields()->price());

        $products['fields.price'] = 'salePrice';
        $products['fields.images'] = null;
        $overrides = $configurationResolver->products([self::PREFIX => ['products' => $products]]);
        $this->assertSame('salePrice', $overrides->fields()->price());
        $this->assertSame([], $overrides->fields()->images());

        $replacement = $configurationResolver->products([self::PREFIX => [
            'products' => $products,
            'products.fields' => ['price' => 'unitPrice'],
        ]]);
        $this->assertSame(['productImages'], $replacement->fields()->images());
    }

    public function testResolvesObjectAndDottedClosureShippingResolvers(): void
    {
        $objectResolver = new class implements ShippingResolverInterface {
            public function resolve(
                CheckoutContext $checkout,
                ShippingContext $shipping,
            ): ShippingQuote {
                return ShippingQuote::unavailable();
            }
        };
        $configurationResolver = new ConfigurationResolver();
        $nested = [self::PREFIX => ['shipping' => ['resolver' => $objectResolver]]];
        $closureResolver = static fn(
            CheckoutContext $checkout,
            ShippingContext $shipping,
        ): ShippingQuote => ShippingQuote::unavailable();
        $dotted = [self::PREFIX . '.shipping.resolver' => $closureResolver];

        $this->assertSame($objectResolver, $configurationResolver->shippingResolver($nested));
        $this->assertSame($closureResolver, $configurationResolver->shippingResolver($dotted));
        $this->assertSame($closureResolver, $configurationResolver->shippingResolver($nested + $dotted));
    }

    public function testPageSettingOverridesTheInternalDefault(): void
    {
        $settings = (new ConfigurationResolver())->settings(
            [],
            new PageSettings(PriceSource::Stripe->value),
        );
        $priceSourceSetting = $settings->setting('priceSource');

        $this->assertSame(PriceSource::Stripe, $settings->priceSource());
        $this->assertNotNull($priceSourceSetting);
        $this->assertSame(SettingSource::Page, $priceSourceSetting->source());
        $this->assertFalse($priceSourceSetting->isLocked());
        $this->assertFalse($priceSourceSetting->hasShadowedValue());
    }

    public function testPhpSettingOverridesAndReportsThePageShadow(): void
    {
        $settings = (new ConfigurationResolver())->settings(
            [
                self::PREFIX => [
                    'settings' => ['priceSource' => PriceSource::Stripe->value],
                ],
            ],
            new PageSettings(PriceSource::Kirby->value),
        );
        $priceSourceSetting = $settings->setting('priceSource');

        $this->assertSame(PriceSource::Stripe, $settings->priceSource());
        $this->assertNotNull($priceSourceSetting);
        $this->assertSame(SettingSource::Php, $priceSourceSetting->source());
        $this->assertTrue($priceSourceSetting->isLocked());
        $this->assertTrue($priceSourceSetting->hasShadowedValue());
        $this->assertSame(PriceSource::Kirby->value, $priceSourceSetting->shadowedValue());
    }

    public function testEveryStoreSettingRetainsIndependentPageAndPhpProvenance(): void
    {
        $settings = (new ConfigurationResolver())->settings(
            [
                self::PREFIX => [
                    'settings' => [
                        'currency' => 'USD',
                        'defaultRequiresShipping' => false,
                        'uiMode' => 'embedded',
                        'successDestination' => '/php-success',
                    ],
                ],
            ],
            new PageSettings(
                currency: 'EUR',
                defaultRequiresShipping: 'yes',
                uiMode: 'hosted',
                successDestination: '/page-success',
            ),
        );
        $currencySetting = $settings->setting('currency');
        $defaultRequiresShippingSetting = $settings->setting('defaultRequiresShipping');
        $uiModeSetting = $settings->setting('uiMode');
        $successDestinationSetting = $settings->setting('successDestination');

        $this->assertSame('USD', $settings->currency());
        $this->assertFalse($settings->defaultRequiresShipping());
        $this->assertNotNull($currencySetting);
        $this->assertSame(SettingSource::Php, $currencySetting->source());
        $this->assertSame('EUR', $currencySetting->shadowedValue());
        $this->assertNotNull($defaultRequiresShippingSetting);
        $this->assertSame(SettingSource::Php, $defaultRequiresShippingSetting->source());
        $this->assertTrue($defaultRequiresShippingSetting->shadowedValue());
        $this->assertSame('embedded', $settings->uiMode()->value);
        $this->assertNotNull($uiModeSetting);
        $this->assertSame(SettingSource::Php, $uiModeSetting->source());
        $this->assertSame('hosted', $uiModeSetting->shadowedValue());
        $this->assertSame('/php-success', $settings->successDestination());
        $this->assertNotNull($successDestinationSetting);
        $this->assertSame(SettingSource::Php, $successDestinationSetting->source());
        $this->assertSame('/page-success', $successDestinationSetting->shadowedValue());
    }

    public function testInvalidPageSettingUsesTheSafePersistenceFailure(): void
    {
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('persistence.content_invalid');

        new PageSettings('remote');
    }

    /**
     * @return iterable<string, array{Closure, array<string, mixed>, string, string|null}>
     */
    public static function invalidConfigurationProvider(): iterable
    {
        $configurationResolver = new ConfigurationResolver();

        yield 'null root' => [
            $configurationResolver->settings(...),
            [self::PREFIX => null],
            'configuration.root_invalid',
            null,
        ];
        yield 'scalar root' => [
            $configurationResolver->settings(...),
            [self::PREFIX => false],
            'configuration.root_invalid',
            null,
        ];
        yield 'invalid dotted value overrides a valid nested value' => [
            $configurationResolver->settings(...),
            [
                self::PREFIX => ['settings' => ['priceSource' => 'kirby']],
                self::PREFIX . '.settings.priceSource' => 'invalid',
            ],
            'configuration.value_invalid',
            'settings.priceSource',
        ];
        yield 'dotted value cannot replace malformed section' => [
            $configurationResolver->settings(...),
            [
                self::PREFIX => ['settings' => false],
                self::PREFIX . '.settings.priceSource' => 'stripe',
            ],
            'configuration.type_invalid',
            'settings',
        ];
        yield 'explicit null cannot enable the Cart by default' => [
            $configurationResolver->cartEnabled(...),
            [self::PREFIX => ['cart.enabled' => null]],
            'configuration.type_invalid',
            'cart.enabled',
        ];
        yield 'settings section has wrong type' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => 'stripe']],
            'configuration.type_invalid',
            'settings',
        ];
        yield 'price source boolean has wrong type' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['priceSource' => false]]],
            'configuration.type_invalid',
            'settings.priceSource',
        ];
        yield 'price source integer has wrong type' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['priceSource' => 0]]],
            'configuration.type_invalid',
            'settings.priceSource',
        ];
        yield 'price source array has wrong type' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['priceSource' => []]]],
            'configuration.type_invalid',
            'settings.priceSource',
        ];
        yield 'empty price source is invalid' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['priceSource' => '']]],
            'configuration.value_invalid',
            'settings.priceSource',
        ];
        yield 'unknown price source is invalid' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['priceSource' => 'remote']]],
            'configuration.value_invalid',
            'settings.priceSource',
        ];
        yield 'currency boolean has wrong type' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['currency' => false]]],
            'configuration.type_invalid',
            'settings.currency',
        ];
        yield 'currency must be uppercase' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['currency' => 'eur']]],
            'configuration.value_invalid',
            'settings.currency',
        ];
        yield 'currency must be supported by Stripe' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['currency' => 'XXX']]],
            'configuration.value_invalid',
            'settings.currency',
        ];
        yield 'shipping default must be boolean' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['defaultRequiresShipping' => 'yes']]],
            'configuration.type_invalid',
            'settings.defaultRequiresShipping',
        ];
        yield 'UI mode must be a string' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['uiMode' => false]]],
            'configuration.type_invalid',
            'settings.uiMode',
        ];
        yield 'UI mode must be supported' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['uiMode' => 'inline']]],
            'configuration.value_invalid',
            'settings.uiMode',
        ];
        yield 'Checkout destination must be a string' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['successDestination' => false]]],
            'configuration.type_invalid',
            'settings.successDestination',
        ];
        yield 'Checkout destination cannot have surrounding whitespace' => [
            $configurationResolver->settings(...),
            [self::PREFIX => ['settings' => ['returnDestination' => ' /return ']]],
            'configuration.value_invalid',
            'settings.returnDestination',
        ];
        yield 'product section has wrong type' => [
            $configurationResolver->products(...),
            [self::PREFIX => ['products' => false]],
            'configuration.type_invalid',
            'products',
        ];
        yield 'product resolver must be typed or a Closure' => [
            $configurationResolver->products(...),
            [self::PREFIX => ['products' => ['resolver' => 'resolver']]],
            'configuration.type_invalid',
            'products.resolver',
        ];
        yield 'shipping section has wrong type' => [
            $configurationResolver->shippingResolver(...),
            [self::PREFIX => ['shipping' => false]],
            'configuration.type_invalid',
            'shipping',
        ];
        yield 'shipping resolver must be typed or a Closure' => [
            $configurationResolver->shippingResolver(...),
            [self::PREFIX => ['shipping' => ['resolver' => 'resolver']]],
            'configuration.type_invalid',
            'shipping.resolver',
        ];
        yield 'non-array product field mapping is rejected' => [
            $configurationResolver->products(...),
            [self::PREFIX => ['products' => ['fields' => false]]],
            'configuration.type_invalid',
            'products.fields',
        ];
        yield 'invalid product field handle is rejected' => [
            $configurationResolver->products(...),
            [self::PREFIX => ['products' => ['fields' => ['price' => 'unit.price']]]],
            'configuration.value_invalid',
            'products.fields.price',
        ];
        yield 'duplicate image mappings are rejected' => [
            $configurationResolver->products(...),
            [self::PREFIX => ['products' => ['fields' => ['images' => ['gallery', 'gallery']]]]],
            'configuration.value_invalid',
            'products.fields.images',
        ];
        $invalidBatchSizes = [
            'zero' => [0, 'configuration.value_invalid'],
            'over the limit' => [101, 'configuration.value_invalid'],
            'fractional' => [2.5, 'configuration.type_invalid'],
            'boolean' => [true, 'configuration.type_invalid'],
        ];

        foreach ($invalidBatchSizes as $case => [$value, $errorCode]) {
            yield 'housekeeping batch size is ' . $case => [
                $configurationResolver->housekeepingBatchSize(...),
                [self::PREFIX => ['housekeeping' => ['batchSize' => $value]]],
                $errorCode,
                'housekeeping.batchSize',
            ];
        }

        $invalidRetentionDays = [
            'zero' => [0, 'configuration.value_invalid'],
            'null' => [null, 'configuration.type_invalid'],
            'a string' => ['30', 'configuration.type_invalid'],
            'fractional' => [1.5, 'configuration.type_invalid'],
        ];

        foreach ($invalidRetentionDays as $case => [$value, $errorCode]) {
            yield 'delivery payload retention is ' . $case => [
                $configurationResolver->lifecycleDeliveryPayloadRetentionDays(...),
                [self::PREFIX => ['housekeeping' => ['lifecycleDeliveryPayloadRetentionDays' => $value]]],
                $errorCode,
                'housekeeping.lifecycleDeliveryPayloadRetentionDays',
            ];
        }

        yield 'credential has wrong type' => [
            $configurationResolver->stripe(...),
            [self::PREFIX => ['stripe' => ['secretKey' => false]]],
            'configuration.type_invalid',
            'stripe.secretKey',
        ];
        yield 'blank credential is invalid' => [
            $configurationResolver->stripe(...),
            [self::PREFIX => ['stripe' => ['secretKey' => '']]],
            'configuration.value_invalid',
            'stripe.secretKey',
        ];
        yield 'server key contains whitespace' => [
            $configurationResolver->stripe(...),
            [self::PREFIX => ['stripe' => ['secretKey' => 'sk_test_one two']]],
            'configuration.value_invalid',
            'stripe.secretKey',
        ];
        yield 'publishable key used for webhook signatures' => [
            $configurationResolver->stripeWebhookSecret(...),
            [self::PREFIX => ['stripe' => ['webhookSecret' => 'pk_live_public']]],
            'configuration.value_invalid',
            'stripe.webhookSecret',
        ];
        yield 'publishable key used for server requests' => [
            $configurationResolver->stripeSecretKey(...),
            [self::PREFIX => ['stripe' => ['secretKey' => 'pk_test_public']]],
            'configuration.value_invalid',
            'stripe.secretKey',
        ];
        yield 'credential with surrounding whitespace is invalid' => [
            $configurationResolver->stripe(...),
            [self::PREFIX => ['stripe' => ['publishableKey' => ' pk_test_private ']]],
            'configuration.value_invalid',
            'stripe.publishableKey',
        ];

        yield 'translation locale must be text' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => [0 => ['label' => 'Label']]]],
            'configuration.translation_invalid',
            'translations',
        ];
        yield 'translation locale cannot be blank' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => [' ' => ['label' => 'Label']]]],
            'configuration.translation_invalid',
            'translations',
        ];
        yield 'translation locale must be a safe locale identifier' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['../pt' => ['area.label' => 'Loja']]]],
            'configuration.translation_invalid',
            'translations',
        ];
        yield 'translation locale value must be a map' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['en' => 'Label']]],
            'configuration.translation_invalid',
            'translations.en',
        ];
        yield 'translation key cannot be blank' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['en' => [' ' => 'Label']]]],
            'configuration.translation_invalid',
            'translations.en',
        ];
        yield 'translation value cannot be blank' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['en' => ['label' => ' ']]]],
            'configuration.translation_invalid',
            'translations.en.label',
        ];
        yield 'translation value must use valid UTF-8' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['en' => ['label' => "Invalid\xff"]]]],
            'configuration.translation_invalid',
            'translations.en.label',
        ];
        yield 'translation value must be single-line text' => [
            $configurationResolver->translations(...),
            [self::PREFIX => ['translations' => ['en' => ['label' => "Invalid\nlabel"]]]],
            'configuration.translation_invalid',
            'translations.en.label',
        ];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('invalidConfigurationProvider')]
    public function testReportsStableConfigurationFailures(
        Closure $resolve,
        array $options,
        string $errorCode,
        ?string $path,
    ): void {
        try {
            $resolve($options);
            $this->fail('Expected invalid configuration to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertSame($errorCode, $error->errorCode());
            $this->assertSame($path, $error->path());
            $this->assertStringNotContainsString('private', $error->getMessage());
        }
    }

    public function testMismatchedKeysBlockCheckoutWithoutBlockingServerAccess(): void
    {
        $stripeConfiguration = (new ConfigurationResolver())->stripe([
            self::PREFIX . '.stripe.secretKey' => 'sk_test_private',
            self::PREFIX . '.stripe.publishableKey' => 'pk_live_public',
        ]);
        $this->assertSame(CredentialMode::Test, $stripeConfiguration->secretKeyMode());

        try {
            $stripeConfiguration->requireMatchingKeyModes();
            $this->fail('Expected Checkout to reject mismatched keys.');
        } catch (ConfigurationException $error) {
            $this->assertSame('configuration.credential_mode_mismatch', $error->errorCode());
            $this->assertSame('stripe.publishableKey', $error->path());
        }
    }

    public function testSortsValidTranslationOverridesDeterministically(): void
    {
        $translations = (new ConfigurationResolver())->translations([
            self::PREFIX => [
                'translations' => [
                    'pt' => [
                        'tabs.settings' => 'Definições',
                        'area.label' => 'Stripe Checkout',
                    ],
                    'en' => ['diagnostics.summary.label' => 'Checks'],
                ],
            ],
        ]);

        $this->assertSame([
            'en' => ['diagnostics.summary.label' => 'Checks'],
            'pt' => [
                'area.label' => 'Stripe Checkout',
                'tabs.settings' => 'Definições',
            ],
        ], $translations);
    }

    public function testPublicSettingsExposeOnlySafeRelativeKeys(): void
    {
        $settings = (new ConfigurationResolver())->settings([
            self::PREFIX => [
                'settings' => ['priceSource' => 'stripe'],
                'stripe' => ['secretKey' => 'sk_test_private'],
            ],
        ]);

        $this->assertSame(
            [
                'priceSource',
                'currency',
                'defaultRequiresShipping',
                'uiMode',
                'successDestination',
                'cancelDestination',
                'returnDestination',
                'billingAddressCollection',
                'individualNameCollection',
                'businessNameCollection',
                'phoneNumberCollection',
                'taxIdCollection',
                'termsOfServiceConsent',
                'promotionsConsent',
                'customFields',
                'allowPromotionCodes',
                'automaticTax',
                'taxBehavior',
                'shippingZones',
                'shippingTaxBehavior',
                'shippingTaxCode',
                'cleanupIncompleteOrders',
                'incompleteOrderRetentionDays',
                'cleanupUnpaidOrders',
                'unpaidOrderRetentionDays',
            ],
            array_keys($settings->all()),
        );
        $this->assertNull($settings->setting('settings.priceSource'));
        $this->assertNull($settings->setting('stripe'));
        $this->assertNull($settings->setting('secretKey'));
        $this->assertNull($settings->setting('stripe.secretKey'));
    }

    public function testCredentialConfigurationCannotLeakThroughDebuggingOrSerialization(): void
    {
        $stripeConfiguration = (new ConfigurationResolver())->stripe([
            self::PREFIX => [
                'stripe' => [
                    'secretKey' => 'sk_test_private-value',
                    'publishableKey' => 'pk_test_public-value',
                    'webhookSecret' => 'whsec_private-value',
                ],
            ],
        ]);

        ob_start();
        var_dump($stripeConfiguration);
        $debugOutput = ob_get_clean();

        $this->assertIsString($debugOutput);
        $this->assertStringNotContainsString('private-value', $debugOutput);
        $this->assertStringNotContainsString('public-value', $debugOutput);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Stripe credentials cannot be serialized.');

        serialize($stripeConfiguration);
    }

    public function testConfigurationErrorsDoNotRetainCredentialArgumentsInTheirTrace(): void
    {
        try {
            (new ConfigurationResolver())->stripe([self::PREFIX . '.stripe.secretKey' => ' sk_test_private-trace-value ']);
            $this->fail('Expected invalid credentials to be rejected.');
        } catch (ConfigurationException $error) {
            $this->assertStringNotContainsString('private-trace-value', print_r($error->getTrace(), true));
        }
    }

    public function testConfigurationErrorsCanRetainASafeUnderlyingCause(): void
    {
        $cause = new LogicException('Internal storage context');
        $error = new ConfigurationException(
            'persistence.write_failed',
            'stripe-checkout',
            previous: $cause,
        );

        $this->assertSame($cause, $error->getPrevious());
        $this->assertStringNotContainsString($cause->getMessage(), $error->getMessage());
    }
}
