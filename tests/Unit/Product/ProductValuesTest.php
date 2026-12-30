<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Product;

use Brick\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;

final class ProductValuesTest extends TestCase
{
    public function testEmptyDescriptionIsTreatedAsOmitted(): void
    {
        $product = new Product('product', 'Shirt', description: '');

        $this->assertNull($product->description());
    }

    public function testLongUtf8DescriptionPreservesFormatting(): void
    {
        $description = str_repeat("Café\tMenu\n", 600);
        $product = new Product('product', 'Shirt', description: $description);

        $this->assertSame($description, $product->description());
    }

    public function testDescriptionRejectsInvalidUtf8(): void
    {
        $this->expectException(InvalidProductException::class);
        new Product('product', 'Shirt', description: "Invalid\xff");
    }

    #[DataProvider('invalidSnapshotText')]
    public function testProductNamesRejectTextThatCannotEnterAnOrderSnapshot(string $text): void
    {
        $this->expectException(InvalidProductException::class);
        new Product('product', $text, false, new Price(Money::of('16', 'EUR')));
    }

    #[DataProvider('invalidSnapshotText')]
    public function testOptionLabelsRejectTextThatCannotEnterAnOrderSnapshot(string $text): void
    {
        $this->expectException(InvalidProductException::class);
        new SelectedOption('size', 'Size', 'large', $text);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidSnapshotText(): iterable
    {
        yield 'invalid UTF-8' => ["Invalid\xff"];
        yield 'Unicode control' => ["First\u{0085}Second"];
        yield 'line separator' => ["First\u{2028}Second"];
        yield 'paragraph separator' => ["First\u{2029}Second"];
    }

    public function testRequestNormalizesSelectedOptionOrderWithoutChangingTheInput(): void
    {
        $request = new ProductRequest(
            'products/shirt',
            2,
            ['sizeOption' => 'largeValue', 'colourOption' => 'blueValue'],
        );

        $this->assertSame('products/shirt', $request->reference());
        $this->assertSame(2, $request->quantity());
        $this->assertSame([
            'colourOption' => 'blueValue',
            'sizeOption' => 'largeValue',
        ], $request->selectedOptions());
    }

    public function testRequestRejectsInvalidQuantity(): void
    {
        try {
            new ProductRequest('products/shirt', 0);
            $this->fail('Expected an invalid quantity to be rejected.');
        } catch (InvalidProductException $error) {
            $this->assertSame('product.request_invalid', $error->errorCode());
        }
    }

    public function testProductOptionsExposeLocalizedNamesAndEffectiveVariantFacts(): void
    {
        $view = new ProductOptions(
            [new ProductOption('sizeOption', 'Tamanho', [
                new ProductOptionValue('smallValue', 'Pequeno'),
                new ProductOptionValue('largeValue', 'Grande'),
            ])],
            [
                new ProductVariant(
                    'smallVariant001',
                    ['sizeOption' => 'smallValue'],
                    true,
                    new Price(Money::of('19.95', 'EUR')),
                    true,
                    sku: 'SHIRT-S',
                ),
                new ProductVariant(
                    'largeVariant001',
                    ['sizeOption' => 'largeValue'],
                    false,
                    new Price(Money::of('20.00', 'EUR')),
                    false,
                ),
            ],
        );

        $this->assertSame(
            'smallVariant001',
            $view->matchVariant(['sizeOption' => 'smallValue'])?->id(),
        );
        $this->assertNull($view->matchVariant(['sizeOption' => 'largeValue']));
        $this->assertSame('Tamanho', $view->toArray()['options'][0]['name']);
        $variant = $view->variants()[0];
        $variantPrice = $variant->price();

        $this->assertSame('SHIRT-S', $variant->sku());
        $this->assertInstanceOf(Money::class, $variantPrice);
        $this->assertSame('19.95', $variantPrice->getAmount()->toString());
        $this->assertNull($variant->stripePrice());
        $this->assertTrue($variant->requiresShipping());
        $this->assertSame([
            'amount' => '19.95',
            'currency' => 'EUR',
        ], $view->toArray()['variants'][0]['price']);
        $this->assertNull($view->toArray()['variants'][0]['stripePrice']);
    }

    public function testProductOptionsRejectVariantsOutsideTheirOptions(): void
    {
        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.options_invalid');

        new ProductOptions(
            [new ProductOption('sizeOption', 'Size', [
                new ProductOptionValue('smallValue', 'Small'),
            ])],
            [new ProductVariant(
                'colourVariant01',
                ['colourOption' => 'redValue'],
                true,
                new Price(Money::of('10.00', 'EUR')),
                false,
            )],
        );
    }

    public function testProductOptionsRejectDuplicateVariantCombinations(): void
    {
        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.options_invalid');

        new ProductOptions(
            [new ProductOption('sizeOption', 'Size', [
                new ProductOptionValue('smallValue', 'Small'),
                new ProductOptionValue('largeValue', 'Large'),
            ])],
            [
                new ProductVariant(
                    'firstVariant001',
                    ['sizeOption' => 'smallValue'],
                    true,
                    new Price(Money::of('10.00', 'EUR')),
                    false,
                ),
                new ProductVariant(
                    'secondVariant01',
                    ['sizeOption' => 'smallValue'],
                    true,
                    new Price(Money::of('10.00', 'EUR')),
                    false,
                ),
            ],
        );
    }

    public function testProductOptionsRequireTheCompleteVariantMatrix(): void
    {
        $this->expectException(InvalidProductException::class);
        $this->expectExceptionMessage('product.options_invalid');

        new ProductOptions(
            [new ProductOption('sizeOption', 'Size', [
                new ProductOptionValue('smallValue', 'Small'),
                new ProductOptionValue('largeValue', 'Large'),
            ])],
            [new ProductVariant(
                'smallVariant001',
                ['sizeOption' => 'smallValue'],
                true,
                new Price(Money::of('10.00', 'EUR')),
                false,
            )],
        );
    }
}
