<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Order;

use Brick\Money\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\InitiatingShippingSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Shipping\DeliveryEstimate;
use ProgrammatorDev\StripeCheckout\Shipping\DeliveryEstimateUnit;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\StripeShippingCountryRegistry;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;

final class InitiatingShippingSnapshotTest extends TestCase
{
    public function testFreezesCountryPolicyLocalizedOptionsAndProviderAmounts(): void
    {
        $snapshot = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: $this->shippingQuote(),
        );
        $option = $snapshot->options()[0];

        $this->assertSame(['PT'], $snapshot->allowedCountries());
        $this->assertSame('EUR', $snapshot->currency());
        $this->assertCount(1, $snapshot->options());
        $this->assertSame('Expresso', $option->label());
        $this->assertSame('5.00', (string) $option->amount()->getAmount());
        $this->assertSame(500, (new StripeCurrencyRegistry())->fromMoney($option->amount())->minorAmount());
        $this->assertSame(TaxBehavior::Inclusive, $option->taxBehavior());
        $this->assertSame('txcd_92010001', $option->taxCode());
        $this->assertMatchesRegularExpression('/\A[a-f0-9]{64}\z/', $snapshot->quoteFingerprint());
    }

    public function testCountrylessAvailableQuoteFreezesAllCountriesPolicy(): void
    {
        $snapshot = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext(null),
            shippingQuote: $this->shippingQuote(),
        );

        $this->assertSame(
            (new StripeShippingCountryRegistry())->codes(),
            $snapshot->allowedCountries(),
        );
    }

    public function testQuoteFingerprintRetainsResolverLocaleCorrelation(): void
    {
        $portuguese = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: $this->shippingQuote(),
        );
        $english = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(locale: 'en_US'),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: $this->shippingQuote(),
        );

        $this->assertNotSame(
            $portuguese->quoteFingerprint(),
            $english->quoteFingerprint(),
        );
    }

    public function testRejectsNonAvailableQuoteAndDigitalContext(): void
    {
        $this->expectException(OrderDataException::class);
        InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext(null),
            shippingQuote: ShippingQuote::countryRequired(),
        );
    }

    public function testRejectsDigitalContextWithAvailableQuote(): void
    {
        $this->expectException(OrderDataException::class);
        InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(requiresShipping: false),
            shippingContext: new ShippingContext(null),
            shippingQuote: $this->shippingQuote(),
        );
    }

    public function testRejectsQuoteCurrencyThatDiffersFromCheckout(): void
    {
        $this->expectException(OrderDataException::class);
        InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: ShippingQuote::available([new ShippingOption(
                key: 'standard',
                label: 'Standard',
                amount: Money::of('5', 'USD'),
            )]),
        );
    }

    public function testMatchesOnlyOrderBuiltFromQuotedCheckoutFacts(): void
    {
        $shippingSnapshot = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: $this->shippingQuote(),
        );
        $physical = $this->orderLine(requiresShipping: true);
        $differentQuantity = $this->orderLine(
            requiresShipping: true,
            quantity: 2,
        );

        $this->assertTrue($shippingSnapshot->matches($this->order([$physical])));
        $this->assertFalse($shippingSnapshot->matches($this->order([$differentQuantity])));
    }

    /** @param array<string, mixed> $changes */
    #[DataProvider('changedInitiatingFacts')]
    public function testQuoteBindingIncludesTheCompleteResolvedLine(array $changes): void
    {
        $shippingSnapshot = InitiatingShippingSnapshot::fromQuote(
            checkoutContext: $this->checkoutContext(),
            shippingContext: new ShippingContext('PT'),
            shippingQuote: $this->shippingQuote(),
        );
        $data = array_replace($this->orderLine(requiresShipping: true)->toArray(), $changes);

        $this->assertFalse($shippingSnapshot->matches($this->order([
            InitiatingLineItemSnapshot::fromArray($data),
        ])));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function changedInitiatingFacts(): iterable
    {
        yield 'name' => [['name' => 'Different product name']];
        yield 'description' => [['description' => 'Different description']];
        yield 'same amounts in another currency' => [['currency' => 'USD']];
        yield 'images' => [['images' => ['https://example.test/different.jpg']]];
        yield 'classification' => [['taxCode' => 'txcd_99999999']];
        yield 'price source and provider references' => [[
            'priceSource' => 'stripe',
            'stripePriceId' => 'price_other',
            'stripeProductId' => 'prod_other',
        ]];
    }

    private function checkoutContext(
        bool $requiresShipping = true,
        string $locale = 'pt_PT',
    ): CheckoutContext {
        $price = Money::of('16', 'EUR');

        return new CheckoutContext(
            items: [ProductFixture::lineItem(new Product(
                reference: 'product',
                name: 'Product',
                requiresShipping: $requiresShipping,
                price: new Price($price),
            ))],
            languageCode: 'pt',
            locale: $locale,
            userUuid: null,
            checkoutSource: CheckoutSource::Direct,
            uiMode: UiMode::Hosted,
        );
    }

    private function shippingQuote(): ShippingQuote
    {
        return ShippingQuote::available([new ShippingOption(
            key: 'express',
            label: 'Expresso',
            amount: Money::of('5', 'EUR'),
            deliveryEstimate: new DeliveryEstimate(
                minimum: 1,
                maximum: 2,
                unit: DeliveryEstimateUnit::BusinessDay,
            ),
            taxBehavior: TaxBehavior::Inclusive,
            taxCode: 'txcd_92010001',
        )]);
    }

    private function orderLine(
        bool $requiresShipping,
        int $quantity = 1,
    ): InitiatingLineItemSnapshot {
        $price = Money::of('16', 'EUR');
        $product = new Product(
            reference: 'product',
            name: 'Product',
            requiresShipping: $requiresShipping,
            price: new Price($price),
        );

        return InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product, quantity: $quantity));
    }

    /**
     * @param non-empty-list<InitiatingLineItemSnapshot> $lineItems
     */
    private function order(
        array $lineItems,
    ): OrderCreationContext {
        return new OrderCreationContext(
            uuid: 'Abc123def456GHI7',
            orderNumber: 'ORD-ABC123DEF456GHI7',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: 'pt',
            uiMode: UiMode::Hosted,
            currency: $lineItems[0]->currency(),
            lineItems: $lineItems,
        );
    }
}
