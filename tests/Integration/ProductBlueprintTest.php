<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Api\Controller\Changes;
use Kirby\Blueprint\Blueprint;
use Kirby\Data\Yaml;
use Kirby\Form\Field\SelectField;
use Kirby\Form\Form;
use PHPUnit\Framework\Attributes\TestWith;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;

final class ProductBlueprintTest extends KirbyTestCase
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    public function testPriceAndVariantBlueprintsUseEffectiveCurrency(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
            ],
        ]);
        $price = Blueprint::load('fields/stripe-checkout/price');
        $options = Blueprint::load('fields/stripe-checkout/options');

        $this->assertSame('EUR', $price['after'] ?? null);
        $this->assertSame('text', $price['type'] ?? null);
        $this->assertTrue($price['required'] ?? false);
        $this->assertSame('EUR', $options['currency'] ?? null);
        $this->assertSame(
            'stripe-checkout-options',
            $options['type'] ?? null,
        );
        $stripePrice = Blueprint::load('fields/stripe-checkout/stripe-price');
        $this->assertSame('stripe-checkout-price', $stripePrice['type'] ?? null);
        $this->assertTrue($stripePrice['disabled'] ?? false);
        $this->assertTrue($stripePrice['sourceInactive'] ?? false);
    }

    public function testOnlyTheConfiguredPriceSourceIsEditable(): void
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

        $price = Blueprint::load('fields/stripe-checkout/price');
        $stripePrice = Blueprint::load('fields/stripe-checkout/stripe-price');

        $this->assertSame('text', $price['type'] ?? null);
        $this->assertTrue($price['disabled'] ?? false);
        $this->assertArrayNotHasKey('required', $price);
        $this->assertSame('stripe-checkout-price', $stripePrice['type'] ?? null);
        $this->assertArrayNotHasKey('disabled', $stripePrice);
        $this->assertTrue($stripePrice['required'] ?? false);
    }

    public function testInactiveKirbyPriceIsPreservedWhenSavingAnUnrelatedSkuChange(): void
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
        $this->writeProductBlueprint();

        // Kirby skips validation on draft updates, so the SKU edit must target a published product.
        $page = $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'product',
            'content' => [
                'title' => 'Product',
                'stripePrice' => 'price_reference',
                'sku' => 'original',
            ],
        ])->changeStatus('unlisted');
        $page = $page->update(['price' => '19,90']);

        Changes::publish($page, ['sku' => 'updated']);

        $content = $this->kirby->site()->findPageOrDraft('product')?->version()->read();
        $this->assertNotNull($content);
        $this->assertSame('updated', $content['sku'] ?? null);
        $this->assertSame('19,90', $content['price'] ?? null);
    }

    public function testOnlyTheActivePriceFieldShowsAnIncompleteConfigurationWarning(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => ['priceSource' => 'stripe'],
            ],
        ]);

        $price = Blueprint::load('fields/stripe-checkout/price');
        $this->assertSame('text', $price['type'] ?? null);
        $this->assertTrue($price['disabled'] ?? false);
        $stripePrice = Blueprint::load('fields/stripe-checkout/stripe-price');
        $this->assertSame('info', $stripePrice['type'] ?? null);
        $this->assertSame('warning', $stripePrice['theme'] ?? null);
    }

    public function testProjectCanRenameTheShippingFieldAndKeepItsStoredValues(): void
    {
        $this->environment->workspace()->writePageBlueprint('product', [
            'title' => 'Product',
            'fields' => [
                'delivery' => [
                    'extends' => 'fields/stripe-checkout/requires-shipping',
                    'label' => 'Physical product',
                ],
            ],
        ]);
        $page = $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'product',
            'content' => ['delivery' => 'no'],
        ]);
        $form = Form::for($page);
        $delivery = $form->field('delivery');

        $this->assertInstanceOf(SelectField::class, $delivery);
        $this->assertSame('Physical product', $delivery->label());
        $this->assertFalse($delivery->translate());
        $this->assertEqualsCanonicalizing(['inherit', 'yes', 'no'], $delivery->optionValues());
        $this->assertSame('no', $form->toStoredValues()['delivery']);
    }

    public function testIncompleteSettingsOnlyReplaceDependentFieldsWithAWarning(): void
    {
        $this->writeProductBlueprint();
        $page = $this->kirby->site()->createChild(['slug' => 'product', 'template' => 'product']);
        $fields = Form::for($page)->toProps();

        $this->assertSame('info', $fields['price']['type']);
        $this->assertSame('warning', $fields['price']['theme']);
        $this->assertSame('info', $fields['options']['type']);
        $this->assertSame('warning', $fields['options']['theme']);
        $this->assertSame('textarea', $fields['description']['type']);
        $this->assertSame('stripe-checkout-price', $fields['stripeprice']['type']);
        $this->assertTrue($fields['stripeprice']['disabled']);
    }

    public function testSavingATranslatedDescriptionWithIncompleteSettingsKeepsProductDataInherited(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(languages: [
            ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
            ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
        ]);
        $this->kirby = $this->environment->app();
        $this->writeProductBlueprint();
        $page = $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'product',
            'content' => [
                'price' => '19.90',
                'stripePrice' => 'price_reference',
                'options' => Yaml::encode(['options' => [[
                    'id' => 'sizeOption',
                    'label' => 'Size',
                    'values' => [['id' => 'smallValue', 'label' => 'Small']],
                ]]]),
            ],
        ]);

        $this->kirby->setCurrentLanguage('pt');
        Changes::publish($page, ['description' => 'Produto']);

        // content('pt') merges in the English defaults and would hide which values were actually saved.
        $translation = $this->kirby->site()->findPageOrDraft('product')?->version()->read('pt');
        $this->assertNotNull($translation);
        $this->assertSame('Produto', $translation['description'] ?? null);
        $this->assertArrayNotHasKey('price', $translation);
        $this->assertArrayNotHasKey('stripeprice', $translation);
        $this->assertSame(['options' => [[
            'id' => 'sizeOption',
            'label' => '',
            'values' => [['id' => 'smallValue', 'label' => '']],
        ]]], Yaml::decode($translation['options']));
    }

    public function testPresetEntriesPreserveLabelsThroughPanelSaveAndImport(): void
    {
        $store = new StripeCheckoutPageStore($this->kirby);
        $presets = [
            ['label' => 'Size', 'values' => ['0', '38', '40']],
            ['label' => 'Colour', 'values' => ['Red', 'Blue, matte']],
            ['label' => 'Finish', 'values' => [str_repeat('é', 251)]],
        ];
        Changes::publish($store->initialize(), [
            'currency' => 'EUR',
            'defaultRequiresShipping' => 'no',
            'productOptionPresets' => $presets,
        ]);

        $page = $store->page();
        $this->assertNotNull($page);
        $this->assertSame($presets, Form::for($page)->toFormValues()['productoptionpresets']);

        $this->writeProductBlueprint();
        $product = $this->kirby->site()->createChild(['slug' => 'product', 'template' => 'product']);
        $options = Form::for($product)->toProps()['options'];
        $this->assertSame($presets, $options['productOptionPresets']);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testOnlyProductEditorsReceivePresetsWithoutSettingsAccess(bool $canUpdate): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            roles: [[
                'name' => 'catalogue',
                'permissions' => [
                    'access' => [
                        'panel' => true,
                        'stripe-checkout' => false,
                    ],
                    'pages' => ['update' => $canUpdate],
                ],
            ]],
            users: [[
                'id' => 'catalogue',
                'email' => 'catalogue@example.com',
                'role' => 'catalogue',
            ]],
            request: [
                'method' => 'GET',
                'query' => ['_json' => '1'],
                'url' => 'https://kirby-stripe-checkout.test/panel/pages/product?_json=1',
            ],
        );
        $this->kirby = $this->environment->app();
        $presets = [[
            'label' => 'Colour',
            'values' => ['Red', 'Blue'],
        ]];
        $settingsPage = (new StripeCheckoutPageStore($this->kirby))->initialize();
        Changes::publish($settingsPage, [
            'currency' => 'EUR',
            'defaultRequiresShipping' => 'no',
            'productOptionPresets' => $presets,
        ]);
        $this->writeProductBlueprint();
        $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'product',
        ]);
        $this->kirby->impersonate('catalogue');

        $response = $this->kirby->panel()->router()?->call('pages/product');
        $this->assertNotNull($response);
        $this->assertSame(200, $response->code());
        /** @var array{view: array{props: array{tab: array{columns: array<array{fields: array<string, mixed>}>}}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $fields = array_merge(...array_column($body['view']['props']['tab']['columns'], 'fields'));
        $this->assertIsArray($fields['options']);
        $this->assertSame($canUpdate ? $presets : [], $fields['options']['productOptionPresets']);
    }

    public function testAnInvalidPresetDoesNotDisableProductEditingOrOtherPresets(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        Changes::publish($page, [
            'currency' => 'EUR',
            'defaultRequiresShipping' => 'no',
            'productOptionPresets' => [
                ['label' => 'Colour', 'values' => ['Red', "Blue\u{2028}matte"]],
                ['label' => 'Size', 'values' => ['Small', 'Large', 'Small']],
            ],
        ]);

        $this->writeProductBlueprint();
        $product = $this->kirby->site()->createChild(['slug' => 'product', 'template' => 'product']);
        $options = Form::for($product)->toProps()['options'];
        $this->assertSame('stripe-checkout-options', $options['type']);
        $this->assertSame([[
            'label' => 'Size',
            'values' => ['Small', 'Large'],
        ]], $options['productOptionPresets']);
    }

    private function writeProductBlueprint(): void
    {
        $this->environment->workspace()->writePageBlueprint('product', [
            'title' => 'Product',
            'fields' => [
                'price' => ['extends' => 'fields/stripe-checkout/price'],
                'stripePrice' => ['extends' => 'fields/stripe-checkout/stripe-price'],
                'sku' => ['extends' => 'fields/stripe-checkout/sku'],
                'options' => ['extends' => 'fields/stripe-checkout/options'],
                'description' => ['extends' => 'fields/stripe-checkout/description'],
            ],
        ]);
    }

    /** @param array<string, mixed> $options */
    private function restart(array $options): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start($options);
        $this->kirby = $this->environment->app();
    }
}
