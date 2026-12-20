<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Blueprint\Blueprint;
use Kirby\Form\Field\SelectField;
use Kirby\Form\Form;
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
        $price = Blueprint::load('fields/stripe-checkout/price');
        $options = Blueprint::load('fields/stripe-checkout/options');

        $this->assertSame('info', $price['type'] ?? null);
        $this->assertSame('warning', $price['theme'] ?? null);
        $this->assertSame('info', $options['type'] ?? null);
        $this->assertSame('warning', $options['theme'] ?? null);
        $this->assertSame('textarea', Blueprint::load('fields/stripe-checkout/description')['type'] ?? null);

        $stripePrice = Blueprint::load('fields/stripe-checkout/stripe-price');
        $this->assertSame('stripe-checkout-price', $stripePrice['type'] ?? null);
        $this->assertTrue($stripePrice['disabled'] ?? false);
    }

    public function testSettingsPresetsAreCopiedIntoTheOptionsFieldDefinition(): void
    {
        $this->restart([
            self::PREFIX => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
            ],
        ]);
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $page->update(['optionPresets' => [[
            'label' => 'T-shirt',
            'options' => [[
                'label' => 'Size',
                'values' => ['Small', 'Large'],
            ]],
        ]]]);
        $options = Blueprint::load('fields/stripe-checkout/options');

        $this->assertSame([
            [
                'label' => 'T-shirt',
                'options' => [[
                    'label' => 'Size',
                    'values' => ['Small', 'Large'],
                ]],
            ],
        ], $options['presets'] ?? null);
    }

    /** @param array<string, mixed> $options */
    private function restart(array $options): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start($options);
        $this->kirby = $this->environment->app();
    }
}
