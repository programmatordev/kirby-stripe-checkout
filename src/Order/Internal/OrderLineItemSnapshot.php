<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use Throwable;

/** @internal Frozen initiating order line item; never re-resolves a product or retains Kirby Files. */
final readonly class OrderLineItemSnapshot
{
    /**
     * @param list<string> $imageUrls
     * @param list<SelectedOption> $options
     * @param array<string, bool|int|string> $metadata
     */
    private function __construct(
        private ProductRequest $request,
        private ?string $variantId,
        private string $name,
        private ?string $description,
        private array $imageUrls,
        private ?string $sku,
        private bool $requiresShipping,
        private array $options,
        private array $metadata,
        private ?TaxCode $taxCode,
        private ?string $stripePriceId,
        private Money $price,
        private Money $subtotal,
        private ?string $stripeProductId,
        private int $providerPriceAmount,
        private int $providerSubtotalAmount,
    ) {}

    /** Snapshotting consumes the same completed resolution as shipping; no provider lookup. */
    public static function fromCheckoutLineItem(CheckoutLineItem $lineItem): self
    {
        $registry = new StripeCurrencyRegistry();
        $price = $lineItem->price();
        $subtotal = $lineItem->subtotal();

        return new self(
            request: $lineItem->productRequest(),
            variantId: $lineItem->variantId(),
            name: $lineItem->name(),
            description: $lineItem->description(),
            imageUrls: $lineItem->imageUrls(),
            sku: $lineItem->sku(),
            requiresShipping: $lineItem->requiresShipping(),
            options: $lineItem->options(),
            metadata: $lineItem->metadata(),
            taxCode: $lineItem->taxCode(),
            stripePriceId: $lineItem->stripePriceId(),
            price: $price,
            subtotal: $subtotal,
            stripeProductId: $lineItem->stripeProductId(),
            providerPriceAmount: $registry->fromMoney($price)->minorAmount(),
            providerSubtotalAmount: $registry->fromMoney($subtotal)->minorAmount(),
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        try {
            $data = OrderData::map($data);

            $keys = ['reference', 'quantity', 'variantId', 'name', 'description', 'images', 'sku', 'requiresShipping', 'options', 'metadata', 'priceSource', 'stripePriceId', 'stripeProductId', 'taxCode', 'currency', 'price', 'subtotal', 'providerAmounts'];
            // Omitted classification delegates to Stripe's product preset.
            $data['taxCode'] ??= null;
            OrderData::validateAllowedKeys($data, $keys);
            OrderData::validateRequiredKeys($data, $keys);

            if (is_array($data['options']) === false || array_is_list($data['options']) === false) {
                throw new OrderDataException();
            }

            $options = [];
            $selection = [];
            $optionKeys = ['optionId', 'optionName', 'valueId', 'valueName'];

            foreach ($data['options'] as $option) {
                if (is_array($option) === false) {
                    throw new OrderDataException();
                }

                OrderData::validateAllowedKeys($option, $optionKeys);
                OrderData::validateRequiredKeys($option, $optionKeys);
                $selectedOption = new SelectedOption(
                    OrderData::text($option['optionId']),
                    OrderData::text($option['optionName']),
                    OrderData::text($option['valueId']),
                    OrderData::text($option['valueName']),
                );
                $options[] = $selectedOption;
                $selection[$selectedOption->optionId()] = $selectedOption->valueId();
            }

            $registry = new StripeCurrencyRegistry();
            $currency = OrderData::text($data['currency']);
            $providerPrice = $registry->fromDecimal(OrderData::text($data['price']), $currency);
            $price = $registry->toMoney($providerPrice);
            $request = new ProductRequest(OrderData::text($data['reference']), OrderData::integer($data['quantity']), $selection);
            $variantId = $data['variantId'] === null ? null : ProductData::identifier($data['variantId']);
            $stripePriceId = match ($data['priceSource']) {
                PriceSource::Kirby->value => null,
                PriceSource::Stripe->value => OrderData::nonEmptyString($data['stripePriceId']),
                default => throw new OrderDataException(),
            };

            if ($stripePriceId === null && ($data['stripePriceId'] !== null || $data['stripeProductId'] !== null)) {
                throw new OrderDataException();
            }

            // Stripe owns classification on Stripe-priced lines. Stored local tax IDs need no live catalogue lookup.
            if ($stripePriceId !== null && $data['taxCode'] !== null) {
                throw new OrderDataException();
            }

            // Initiating subtotals exclude later provider discounts and taxes, so they must match the frozen unit price and quantity.
            $subtotal = $price->multipliedBy($request->quantity());
            $providerSubtotal = $registry->fromDecimal(OrderData::text($data['subtotal']), $currency);

            if ($subtotal->isEqualTo($registry->toMoney($providerSubtotal)) === false) {
                throw new OrderDataException();
            }

            if ($data['providerAmounts'] !== [
                'price' => $providerPrice->minorAmount(),
                'subtotal' => $providerSubtotal->minorAmount(),
            ]) {
                throw new OrderDataException();
            }

            return new self(
                request: $request,
                variantId: $variantId,
                name: ProductData::name($data['name']),
                description: ProductData::optionalString($data['description']),
                imageUrls: ProductData::imageUrls(OrderData::list($data['images'])),
                sku: ProductData::optionalString($data['sku'], 500),
                requiresShipping: OrderData::boolean($data['requiresShipping']),
                options: ProductData::selectedOptions($request, $variantId, $options),
                metadata: ProductData::metadata(OrderData::map($data['metadata'])),
                taxCode: $data['taxCode'] === null ? null : new TaxCode(OrderData::string($data['taxCode'])),
                stripePriceId: $stripePriceId,
                price: $price,
                subtotal: $subtotal,
                stripeProductId: $data['stripeProductId'] === null ? null : OrderData::nonEmptyString($data['stripeProductId']),
                providerPriceAmount: $providerPrice->minorAmount(),
                providerSubtotalAmount: $providerSubtotal->minorAmount(),
            );
        } catch (Throwable) {
            throw new OrderDataException();
        }
    }

    public function productReference(): string
    {
        return $this->request->reference();
    }

    public function quantity(): int
    {
        return $this->request->quantity();
    }

    public function variantId(): ?string
    {
        return $this->variantId;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /** @return list<string> */
    public function imageUrls(): array
    {
        return $this->imageUrls;
    }

    public function sku(): ?string
    {
        return $this->sku;
    }

    public function requiresShipping(): bool
    {
        return $this->requiresShipping;
    }

    /** @return list<SelectedOption> */
    public function options(): array
    {
        return $this->options;
    }

    /** @return array<string, bool|int|string> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    public function priceSource(): PriceSource
    {
        return $this->stripePriceId === null ? PriceSource::Kirby : PriceSource::Stripe;
    }

    public function stripePriceId(): ?string
    {
        return $this->stripePriceId;
    }

    public function stripeProductId(): ?string
    {
        return $this->stripeProductId;
    }

    public function taxCode(): ?TaxCode
    {
        return $this->taxCode;
    }

    public function currency(): string
    {
        return $this->price->getCurrency()->getCurrencyCode();
    }

    public function price(): Money
    {
        return $this->price;
    }

    public function subtotal(): Money
    {
        return $this->subtotal;
    }

    /** Stripe's units can differ from the currency's ISO minor-unit exponent. */
    public function providerPriceAmount(): int
    {
        return $this->providerPriceAmount;
    }

    public function providerSubtotalAmount(): int
    {
        return $this->providerSubtotalAmount;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        // Keep the canonical key order used by OrderData::map() and existing order fingerprints.
        return [
            'currency' => $this->currency(),
            'description' => $this->description,
            'images' => $this->imageUrls,
            'metadata' => $this->metadata,
            'name' => $this->name,
            'options' => array_map(static fn(SelectedOption $option): array => [
                'optionId' => $option->optionId(),
                'optionName' => $option->optionName(),
                'valueId' => $option->valueId(),
                'valueName' => $option->valueName(),
            ], $this->options),
            'price' => (string) $this->price->getAmount(),
            'priceSource' => $this->priceSource()->value,
            'providerAmounts' => [
                'price' => $this->providerPriceAmount,
                'subtotal' => $this->providerSubtotalAmount,
            ],
            'quantity' => $this->quantity(),
            'reference' => $this->productReference(),
            'requiresShipping' => $this->requiresShipping,
            'sku' => $this->sku,
            'stripePriceId' => $this->stripePriceId,
            'stripeProductId' => $this->stripeProductId,
            'subtotal' => (string) $this->subtotal->getAmount(),
            'taxCode' => $this->taxCode?->id(),
            'variantId' => $this->variantId,
        ];
    }
}
