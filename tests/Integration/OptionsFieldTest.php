<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Cms\Page;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Form\Form;
use ProgrammatorDev\StripeCheckout\Kirby\OptionsField;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;

final class OptionsFieldTest extends KirbyTestCase
{
    public function testFieldRemainsTechnicallyEditableOnSingleLanguageSites(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writePageBlueprint('single-language-product', [
                    'title' => 'Product',
                    'fields' => [
                        'variants' => [
                            'type' => 'stripe-checkout-options',
                            'priceSource' => 'kirby',
                            'currency' => 'EUR',
                        ],
                    ],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        $page = $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'single-language-product',
            'content' => [
                'title' => 'Product',
                'variants' => self::canonicalFixture(),
            ],
        ]);
        $form = Form::for($page);

        $this->assertFalse($form->field('variants')->toArray()['serverTechnicalLocked']);
        $value = $form->toFormValues()['variants'];
        $this->assertIsArray($value);
        $this->assertSame(self::canonicalFixture()['options'], $value['options'] ?? null);
        $variants = $value['variants'] ?? null;
        $this->assertIsArray($variants);
        $this->assertCount(2, $variants);
    }

    public function testFieldExposesCanonicalDataAndLocksTechnicalEditingInTranslations(): void
    {
        $page = $this->createMultilingualProduct();
        $presets = [[
            'label' => 'Size',
            'values' => ['Small', 'Large'],
        ]];
        (new StripeCheckoutPageStore($this->kirby))->initialize()->update(['productOptionPresets' => $presets]);

        $defaultForm = Form::for($page, language: 'en');
        $defaultProps = $defaultForm->field('variants')->toArray();

        $this->assertFalse($defaultProps['serverTechnicalLocked']);
        $this->assertSame($presets, $defaultProps['productOptionPresets']);
        $this->assertSame('stripe', $defaultProps['priceSource']);
        $this->assertSame('EUR', $defaultProps['currency']);
        $defaultValue = $defaultForm->toFormValues()['variants'];
        $this->assertIsArray($defaultValue);
        $this->assertIsArray($defaultValue['variants'] ?? null);
        $this->assertCount(2, $defaultValue['variants']);

        $page = $page->update([
            'variants' => [
                'options' => [[
                    'id' => 'colourOption',
                    'label' => 'Cor',
                    'values' => [
                        ['id' => 'redValue', 'label' => 'Vermelho'],
                        ['id' => 'blueValue', 'label' => 'Azul'],
                    ],
                ]],
            ],
        ], 'pt');
        $translatedField = Form::for($page, language: 'pt')->field('variants');
        $this->assertInstanceOf(OptionsField::class, $translatedField);
        $translatedProps = $translatedField->toArray();

        $this->assertTrue($translatedProps['serverTechnicalLocked']);
        $this->assertSame([], $translatedProps['productOptionPresets']);
        $translatedValue = $translatedField->toFormValue();
        $this->assertIsArray($translatedValue['options'] ?? null);
        $this->assertIsArray($translatedValue['options'][0] ?? null);
        $this->assertSame('Cor', $translatedValue['options'][0]['label'] ?? null);
        $this->assertIsArray($translatedValue['variants'] ?? null);
        $this->assertCount(2, $translatedValue['variants']);

        $stored = $translatedField->fill([
            ...$translatedValue,
            'variants' => [[
                'id' => 'malicious',
                'selectedOptions' => [],
                'enabled' => true,
                'price' => '0.01',
            ]],
        ])->toStoredValue();

        $this->assertSame(['options'], array_keys($stored));
    }

    public function testSavingOnlyATranslatedTitleKeepsOptionLabelsInherited(): void
    {
        $page = $this->createMultilingualProduct();
        $page = $page->update(['title' => 'Produto'], 'pt');
        $page = $page->update([
            'variants' => self::canonicalFixture(optionLabel: 'Color', redLabel: 'Scarlet'),
        ], 'en');

        $translated = Form::for($page, language: 'pt')->toFormValues()['variants'];
        $this->assertIsArray($translated);
        $this->assertSame([[
            'id' => 'colourOption',
            'label' => 'Color',
            'values' => [
                ['id' => 'redValue', 'label' => 'Scarlet'],
                ['id' => 'blueValue', 'label' => 'Blue'],
            ],
        ]], $translated['options']);
    }

    public function testMalformedOptionYamlUsesKirbysFieldValidationException(): void
    {
        $page = $this->createMultilingualProduct();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid YAML');
        $page->update(['variants' => '[invalid'], 'en');
    }

    private function createMultilingualProduct(): Page
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            languages: [
                ['code' => 'en', 'default' => true, 'locale' => 'en_US', 'name' => 'English'],
                ['code' => 'pt', 'locale' => 'pt_PT', 'name' => 'Português'],
            ],
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writePageBlueprint('product', [
                    'title' => 'Product',
                    'fields' => [
                        'variants' => [
                            'type' => 'stripe-checkout-options',
                            'priceSource' => 'stripe',
                            'currency' => 'EUR',
                        ],
                    ],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        return $this->kirby->site()->createChild([
            'slug' => 'product',
            'template' => 'product',
            'content' => [
                'title' => 'Product',
                'variants' => self::canonicalFixture(),
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function canonicalFixture(string $optionLabel = 'Colour', string $redLabel = 'Red'): array
    {
        return [
            'options' => [[
                'id' => 'colourOption',
                'label' => $optionLabel,
                'values' => [
                    ['id' => 'redValue', 'label' => $redLabel],
                    ['id' => 'blueValue', 'label' => 'Blue'],
                ],
            ]],
            'variants' => [],
        ];
    }
}
