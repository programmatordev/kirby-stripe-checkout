<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Order;

use Brick\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use stdClass;

final class InitiatingLineItemSnapshotTest extends TestCase
{
    public function testRestoresOpaqueProviderIdentitiesWithoutCatalogueReads(): void
    {
        $data = OrderFixture::lineItemData();
        $data['priceSource'] = 'stripe';
        $data['stripePriceId'] = 'price.reference-' . str_repeat('p', 3000);
        $data['stripeProductId'] = 'product.reference-' . str_repeat('r', 3000);
        $snapshot = InitiatingLineItemSnapshot::fromArray($data)->toArray();

        $this->assertSame($data['stripePriceId'], $snapshot['stripePriceId']);
        $this->assertSame($data['stripeProductId'], $snapshot['stripeProductId']);
    }

    #[DataProvider('currencies')]
    public function testExactPriceAndProviderUnits(string $currency, string $amount, int $providerPrice): void
    {
        $price = Money::of($amount, $currency);
        $product = new Product(
            reference: 'product',
            name: 'Product',
            requiresShipping: false,
            price: new Price($price),
        );
        $lineItem = InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product, quantity: 2));
        $this->assertTrue($price->isEqualTo($lineItem->price()));
        $this->assertSame($currency, $lineItem->currency());
        $this->assertSame($providerPrice, $lineItem->providerPriceAmount());
        $this->assertSame($providerPrice * 2, $lineItem->providerSubtotalAmount());
        $data = $lineItem->toArray();
        $this->assertSame([
            'price' => $providerPrice,
            'subtotal' => $providerPrice * 2,
        ], $data['providerAmounts']);
        $this->assertSame((string) $price->getAmount(), $data['price']);
        $this->assertSame($data, InitiatingLineItemSnapshot::fromArray($data)->toArray());
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function currencies(): iterable
    {
        yield 'zero price' => ['EUR', '0', 0];
        yield 'two decimals' => ['EUR', '16.00', 1600];
        yield 'zero decimals' => ['JPY', '16', 16];
        yield 'three ISO decimals' => ['BHD', '16.12', 1612];
        yield 'ISK whole two decimals' => ['ISK', '16', 1600];
        yield 'UGX whole two decimals' => ['UGX', '16', 1600];
        yield 'MGA zero provider decimals' => ['MGA', '16', 16];
    }

    public function testStripeLineItemsRetainResolvedMoneyAndPriceProductReferences(): void
    {
        $product = new Product(
            reference: 'product',
            name: 'Stripe product',
            requiresShipping: false,
            price: new StripePriceReference('price_test'),
        );
        $stripePrice = new StripePrice(
            priceId: 'price_test',
            productId: 'prod_test',
            name: 'Provider product',
            unitPrice: (new StripeCurrencyRegistry())->fromMoney(Money::of('25', 'EUR')),
            taxBehavior: \Stripe\Price::TAX_BEHAVIOR_UNSPECIFIED,
        );
        $lineItem = InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product, stripePrice: $stripePrice));
        $data = $lineItem->toArray();
        $this->assertSame('stripe', $data['priceSource']);
        $this->assertSame('price_test', $data['stripePriceId']);
        $this->assertSame('prod_test', $data['stripeProductId']);
        $this->assertSame('25.00', $data['price']);
    }

    #[DataProvider('invalidLineItems')]
    public function testRejectsCorruptOrUnknownInitiatingLineItemFacts(string $field, mixed $value): void
    {
        $data = OrderFixture::lineItemData();
        $data[$field] = $value;
        $this->expectException(OrderDataException::class);
        InitiatingLineItemSnapshot::fromArray($data);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidLineItems(): iterable
    {
        yield 'float' => ['price', 16.0];
        yield 'negative' => ['price', '-16'];
        yield 'inexact' => ['price', '16.001'];
        yield 'overflow' => ['price', '99999999999999999999999999999'];
        yield 'wrong total' => ['subtotal', '33.00'];
        yield 'provider units' => ['providerAmounts', [
            'price' => 16,
            'subtotal' => 32,
        ]];
        yield 'string provider units' => ['providerAmounts', [
            'price' => '1600',
            'subtotal' => 3200,
        ]];
        yield 'quantity' => ['quantity', 0];
        yield 'fraction quantity' => ['quantity', 1.5];
        yield 'source mix' => ['stripePriceId', 'price_test'];
        yield 'Kirby source with Stripe Product reference' => ['stripeProductId', 'prod_test'];
        yield 'missing options' => ['options', []];
        $option = [
            'optionId' => 'size',
            'optionName' => 'Size',
            'valueId' => 'large',
            'valueName' => 'Large',
        ];
        yield 'duplicate options' => ['options', [$option, $option]];
        yield 'oversized option ID' => ['options', [[...$option, 'optionId' => str_repeat('a', 129)]]];
        yield 'multiline value name' => ['options', [[...$option, 'valueName' => "Extra\nLarge"]]];
        yield 'integer selection key' => ['options', [[...$option, 'optionId' => '1']]];
        yield 'too many options' => ['options', array_map(static fn(int $id): array => [...$option, 'optionId' => 'option-' . $id], range(1, 33))];
        yield 'unknown fact' => ['cardNumber', 'private'];
        yield 'unknown option' => ['options', [[
            'optionId' => 'size',
            'optionName' => 'Size',
            'valueId' => 'large',
            'valueName' => 'Large',
            'extra' => true,
        ]]];
        yield 'SDK object' => ['metadata', new stdClass()];
        yield 'duplicate image URLs' => ['images', ['https://example.com/shirt.jpg', 'https://example.com/shirt.jpg']];
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('invalidStripePricingFacts')]
    public function testRejectsInconsistentStoredStripePricingFacts(array $changes): void
    {
        $data = array_replace(OrderFixture::lineItemData(), [
            'priceSource' => 'stripe',
            'stripePriceId' => 'price_test',
            'stripeProductId' => 'prod_test',
        ], $changes);

        $this->expectException(OrderDataException::class);
        InitiatingLineItemSnapshot::fromArray($data);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidStripePricingFacts(): iterable
    {
        yield 'non-string Product reference' => [['stripeProductId' => 123]];
        yield 'empty Product reference' => [['stripeProductId' => '']];
        yield 'local tax override' => [['taxCode' => 'txcd_33020002']];
    }

    public function testProductSkuAndLocalMetadataSurviveTheOrderRoundTrip(): void
    {
        $sku = str_repeat('A', 501);
        $metadata = ['details' => str_repeat('é', 251)];

        for ($index = 1; $index <= 21; $index++) {
            $metadata['field' . $index] = $index;
        }

        $product = new Product(
            reference: 'page://shirt',
            name: 'T-shirt',
            requiresShipping: true,
            price: new Price(Money::of('16', 'EUR')),
            sku: $sku,
            metadata: $metadata,
        );
        $snapshot = InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product));
        $restored = InitiatingLineItemSnapshot::fromArray($snapshot->toArray());

        $this->assertSame($sku, $restored->sku());
        $this->assertEquals($metadata, $restored->metadata());
    }

    public function testFreezesProductDetailsAndSelectedOptions(): void
    {
        $product = new Product(
            reference: 'page://shirt',
            name: 'T-shirt',
            requiresShipping: true,
            price: new Price(Money::of('16', 'EUR')),
            productOptions: ProductFixture::singleVariant(
                options: [new SelectedOption('size', 'Size', 'large', 'Large')],
                price: new Price(Money::of('16', 'EUR')),
                requiresShipping: true,
                id: 'large-variant',
                sku: 'SHIRT-L',
                taxCode: new TaxCode('txcd_33020002'),
            ),
        );

        $snapshot = InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product, quantity: 2, selectedOptions: ['size' => 'large']));
        $expected = OrderFixture::lineItemData();
        $expected['images'] = [];
        $expected['taxCode'] = 'txcd_33020002';
        ksort($expected);

        $this->assertSame($expected, $snapshot->toArray());
    }

    #[DataProvider('requiredSnapshotKeys')]
    public function testSnapshotKeysCannotBeOmittedOrReplaced(string $scope, string $key, bool $replace): void
    {
        $lineItem = OrderFixture::lineItemData();
        $option = OrderData::map(OrderData::list($lineItem['options'])[0]);
        $snapshot = $scope === 'option' ? $option : $lineItem;
        unset($snapshot[$key]);

        if ($replace) {
            $snapshot['unexpected'] = null;
        }

        if ($scope === 'option') {
            $lineItem['options'] = [$snapshot];
        } else {
            $lineItem = $snapshot;
        }

        $this->expectException(OrderDataException::class);
        InitiatingLineItemSnapshot::fromArray($lineItem);
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function requiredSnapshotKeys(): iterable
    {
        $fields = [
            'line' => ['description', 'sku', 'variantId', 'stripePriceId', 'stripeProductId'],
            'option' => ['optionId', 'optionName', 'valueId', 'valueName'],
        ];

        foreach ($fields as $scope => $keys) {
            foreach ($keys as $key) {
                yield $scope . '.' . $key . ' missing' => [$scope, $key, false];
            }

            yield $scope . ' unknown replacement' => [$scope, $keys[0], true];
        }
    }
}
