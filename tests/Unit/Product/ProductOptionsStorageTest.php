<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Product;

use Brick\Money\Money;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Product\Internal\ProductOptionsSchema;
use ProgrammatorDev\StripeCheckout\Product\Internal\VariantDefinition;
use ProgrammatorDev\StripeCheckout\Product\Internal\VariantMatrix;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;

final class ProductOptionsStorageTest extends TestCase
{
    public function testPreservesOpaqueVariantProviderReferences(): void
    {
        $priceId = 'price.reference-' . str_repeat('p', 3000);
        $taxCode = 'classification.reference-' . str_repeat('t', 3000);
        $canonical = (new ProductOptionsSchema())->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'opaqueVariant',
                'selectedOptions' => ['sizeOption' => 'smallValue', 'colourOption' => 'redValue'],
                'enabled' => true,
                'stripePriceId' => $priceId,
                'taxCode' => $taxCode,
            ]],
        ]);

        $this->assertSame($priceId, $canonical->variants()[0]->stripePriceId());
        $this->assertSame($taxCode, $canonical->variants()[0]->taxCodeId());
    }

    public function testReconcilesTheMatrixWithoutDiscardingExistingVariantValues(): void
    {
        $schema = new ProductOptionsSchema();
        $canonical = $schema->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'existingVariant',
                'selectedOptions' => ['sizeOption' => 'smallValue', 'colourOption' => 'redValue'],
                'enabled' => false,
                'sku' => 'RED-S',
                'price' => '19.95',
                'stripePriceId' => 'price_fixture',
                'taxCode' => 'txcd_test',
                'requiresShipping' => 'yes',
            ]],
        ]);

        $variants = $canonical->variants();

        $this->assertCount(4, $variants);
        $this->assertSame('existingVariant', $variants[0]->id());
        $this->assertSame('RED-S', $variants[0]->sku());
        $this->assertFalse($variants[0]->enabled());
        $this->assertSame('txcd_test', $variants[0]->taxCodeId());
        $this->assertNull($variants[1]->taxCodeId());
        $this->assertNotSame('', $variants[1]->id());
    }

    public function testGeneratedIdsRemainStableBeforeTheFieldIsSaved(): void
    {
        $schema = new ProductOptionsSchema();
        $value = ['options' => self::fixtureOptions(), 'variants' => []];

        $first = $schema->canonical($value);
        $second = $schema->canonical($value);

        $this->assertSame(
            array_map(static fn(VariantDefinition $variant): string => $variant->id(), $first->variants()),
            array_map(static fn(VariantDefinition $variant): string => $variant->id(), $second->variants()),
        );
    }

    public function testRejectsUnknownSelectedOptionKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('A variant contains an unknown selected option.');
        (new ProductOptionsSchema())->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'extraOptionVariant',
                'selectedOptions' => [
                    'colourOption' => 'redValue',
                    'sizeOption' => 'smallValue',
                    'unknownOption' => 'unknownValue',
                ],
                'enabled' => true,
            ]],
        ]);
    }

    public function testRejectsNumericOnlyOptionIdsThatCannotRemainStringSelectionKeys(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each option requires a stable ID.');

        (new ProductOptionsSchema())->canonical([
            'options' => [[
                'id' => '1234',
                'label' => 'Size',
                'values' => [['id' => '5678', 'label' => 'Small']],
            ]],
            'variants' => [],
        ]);
    }

    public function testPreservesStringZeroAsAVariantPrice(): void
    {
        $canonical = (new ProductOptionsSchema())->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'freeVariant',
                'selectedOptions' => ['colourOption' => 'redValue', 'sizeOption' => 'smallValue'],
                'enabled' => true,
                'sku' => null,
                'price' => '0',
                'stripePriceId' => null,
                'requiresShipping' => 'inherit',
            ]],
        ]);

        $this->assertSame('0', $canonical->variants()[0]->price());
    }

    public function testRejectsNumericVariantPricesAtTheCanonicalBoundary(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The variant field "price" must be a string.');

        (new ProductOptionsSchema())->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'floatVariant',
                'selectedOptions' => ['colourOption' => 'redValue', 'sizeOption' => 'smallValue'],
                'enabled' => true,
                'sku' => null,
                'price' => 19.95,
                'stripePriceId' => null,
                'requiresShipping' => 'inherit',
            ]],
        ]);
    }

    public function testRejectsVariantsWithoutSelectionOptions(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Variants require at least one option.');

        (new ProductOptionsSchema())->canonical([
            'options' => [],
            'variants' => [[
                'id' => 'orphanVariant001',
                'selectedOptions' => [],
                'enabled' => true,
                'sku' => null,
                'price' => null,
                'stripePriceId' => null,
                'requiresShipping' => 'inherit',
            ]],
        ]);
    }

    public function testLabelsAndOptionOrderDoNotReplaceVariantIdentity(): void
    {
        $schema = new ProductOptionsSchema();
        $canonical = $schema->canonical([
            'options' => self::fixtureOptions(),
            'variants' => [],
        ]);
        $canonicalData = $canonical->toArray();
        $canonicalData['variants'] = array_map(
            static fn(array $variant): array => [...$variant, 'taxCode' => 'txcd_test'],
            $canonicalData['variants'],
        );
        $reorderedOptions = array_reverse(self::fixtureOptions());
        $option = $reorderedOptions[1];
        $reorderedOptions[1] = [
            ...$option,
            'label' => 'Cor',
            'values' => array_reverse($option['values']),
        ];
        $reconciled = $schema->canonical([
            'options' => $reorderedOptions,
            'variants' => $canonicalData['variants'],
        ]);
        $before = [];
        $after = [];

        foreach ($schema->canonical($canonicalData)->variants() as $variant) {
            $before[VariantMatrix::optionCombinationKey($variant->selectedOptions())] = [$variant->id(), $variant->taxCodeId()];
        }

        foreach ($reconciled->variants() as $variant) {
            $after[VariantMatrix::optionCombinationKey($variant->selectedOptions())] = [$variant->id(), $variant->taxCodeId()];
        }

        ksort($before);
        ksort($after);

        $this->assertSame($before, $after);
    }

    public function testLargeFixtureGeneratesFiftyVariants(): void
    {
        $options = [
            ['id' => 'colourOption', 'label' => 'Colour', 'values' => []],
            ['id' => 'sizeOption', 'label' => 'Size', 'values' => []],
        ];

        for ($index = 1; $index <= 10; $index++) {
            $options[0]['values'][] = ['id' => 'colour' . $index, 'label' => 'Colour ' . $index];
        }

        for ($index = 1; $index <= 5; $index++) {
            $options[1]['values'][] = ['id' => 'sizeValue' . $index, 'label' => 'Size ' . $index];
        }

        $this->assertCount(
            50,
            (new ProductOptionsSchema())->canonical(['options' => $options, 'variants' => []])->variants(),
        );
    }

    public function testTranslatedOverlayCannotReplaceTechnicalData(): void
    {
        $schema = new ProductOptionsSchema();
        $canonical = $schema->canonical(['options' => self::fixtureOptions(), 'variants' => []]);
        $overlay = $schema->overlay($canonical, [
            'options' => [[
                'id' => 'colourOption',
                'label' => 'Cor',
                'values' => [[
                    'id' => 'redValue',
                    'label' => 'Vermelho',
                ]],
            ]],
            'variants' => [[
                'id' => 'injectedVariant',
                'selectedOptions' => [],
                'price' => '0.01',
            ]],
        ]);
        $localized = $schema->localized($canonical, $overlay);

        $localizedOption = $localized->options()[0];

        $this->assertSame('Cor', $localizedOption->label());
        $labels = [];

        foreach ($localizedOption->values() as $value) {
            $labels[$value->id()] = $value->label();
        }

        $this->assertSame(['redValue' => 'Vermelho', 'blueValue' => 'Blue'], $labels);
        $this->assertSame($canonical->variants(), $localized->variants());
    }

    public function testLongOptionLabelsSurviveTranslation(): void
    {
        $schema = new ProductOptionsSchema();
        $options = self::fixtureOptions();
        $options[0]['label'] = str_repeat('色', 200);
        $canonical = $schema->canonical(['options' => $options]);
        $translation = str_repeat('ç', 251);
        $options[0]['label'] = $translation;
        $overlay = $schema->overlay($canonical, ['options' => $options]);

        $this->assertSame($translation, $schema->localized($canonical, $overlay)->options()[0]->label());
    }

    public function testTranslatedNamesRejectInvalidText(): void
    {
        $schema = new ProductOptionsSchema();
        $canonical = $schema->canonical(['options' => self::fixtureOptions(), 'variants' => []]);

        foreach (["Invalid\nname", "Invalid\xff", 123] as $name) {
            try {
                $schema->overlay($canonical, [
                    'options' => [[
                        'id' => 'colourOption',
                        'label' => $name,
                        'values' => [],
                    ]],
                ]);
                $this->fail('Expected an invalid translated name to be rejected.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStorefrontRematchesSelectedOptionsAndRejectsDisabledOrStaleSelections(): void
    {
        $canonical = [
            'options' => self::fixtureOptions(),
            'variants' => [[
                'id' => 'disabledVariant',
                'selectedOptions' => ['colourOption' => 'redValue', 'sizeOption' => 'smallValue'],
                'enabled' => false,
                'sku' => null,
                'price' => null,
                'stripePriceId' => null,
                'requiresShipping' => 'inherit',
            ]],
        ];
        $view = self::productOptions($canonical['variants'][0]);

        $this->assertNull($view->matchVariant([
            'sizeOption' => 'smallValue',
            'colourOption' => 'redValue',
        ]));
        $this->assertNull($view->matchVariant([
            'sizeOption' => 'staleValue',
            'colourOption' => 'redValue',
        ]));
        $this->assertNull($view->matchVariant([
            'colourOption' => 'redValue',
        ]));

        $canonical['variants'][0]['enabled'] = true;
        $this->assertSame(
            'disabledVariant',
            self::productOptions($canonical['variants'][0])->matchVariant([
                'sizeOption' => 'smallValue',
                'colourOption' => 'redValue',
            ])?->id(),
        );
    }

    public function testCanonicalSelectedOptionKeysDoNotDependOnSubmissionOrder(): void
    {
        $this->assertSame(
            VariantMatrix::optionCombinationKey(['colourOption' => 'redValue', 'sizeOption' => 'smallValue']),
            VariantMatrix::optionCombinationKey(['sizeOption' => 'smallValue', 'colourOption' => 'redValue']),
        );
    }

    public function testStorefrontMatchingRejectsDelimiterCollisions(): void
    {
        $this->assertNull(self::productOptions([
            'id' => 'canonicalVariant',
            'selectedOptions' => ['colourOption' => 'redValue', 'sizeOption' => 'smallValue'],
            'enabled' => true,
        ])->matchVariant([
            'colourOption' => 'redValue|sizeOption:smallValue',
        ]));
    }

    /** @param array{id: string, selectedOptions: array<string, string>, enabled: bool} $variant */
    private static function productOptions(array $variant): ProductOptions
    {
        $selections = [
            ['colourOption' => 'redValue', 'sizeOption' => 'smallValue'],
            ['colourOption' => 'redValue', 'sizeOption' => 'largeValue'],
            ['colourOption' => 'blueValue', 'sizeOption' => 'smallValue'],
            ['colourOption' => 'blueValue', 'sizeOption' => 'largeValue'],
        ];
        $variants = [];

        foreach ($selections as $index => $selectedOptions) {
            $matchesFixture = $selectedOptions === $variant['selectedOptions'];
            $variants[] = new ProductVariant(
                $matchesFixture ? $variant['id'] : 'fallbackVariant' . $index,
                $selectedOptions,
                $matchesFixture && $variant['enabled'],
                new Price(Money::of('10.00', 'EUR')),
                false,
            );
        }

        return new ProductOptions(
            [
                new ProductOption('colourOption', 'Colour', [
                    new ProductOptionValue('redValue', 'Red'),
                    new ProductOptionValue('blueValue', 'Blue'),
                ]),
                new ProductOption('sizeOption', 'Size', [
                    new ProductOptionValue('smallValue', 'Small'),
                    new ProductOptionValue('largeValue', 'Large'),
                ]),
            ],
            $variants,
        );
    }

    /**
     * @return list<array{id: string, label: string, values: list<array{id: string, label: string}>}>
     */
    private static function fixtureOptions(): array
    {
        return [
            [
                'id' => 'colourOption',
                'label' => 'Colour',
                'values' => [
                    ['id' => 'redValue', 'label' => 'Red'],
                    ['id' => 'blueValue', 'label' => 'Blue'],
                ],
            ],
            [
                'id' => 'sizeOption',
                'label' => 'Size',
                'values' => [
                    ['id' => 'smallValue', 'label' => 'Small'],
                    ['id' => 'largeValue', 'label' => 'Large'],
                ],
            ],
        ];
    }
}
