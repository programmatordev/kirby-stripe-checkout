<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use Throwable;

/** @internal Purchase details frozen before Session creation. Images are stored as URLs. */
final readonly class InitiatingLineItemSnapshot
{
    private const MAX_OPTIONS = 32;

    /**
     * @param list<string> $imageUrls
     * @param list<SelectedOption> $options
     * @param array<string, bool|int|string> $metadata
     */
    private function __construct(
        private string $productReference,
        private int $quantity,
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
    public static function fromCheckoutLineItem(CheckoutLineItem $checkoutLineItem): self
    {
        $registry = new StripeCurrencyRegistry();
        $price = $checkoutLineItem->price();
        $subtotal = $checkoutLineItem->subtotal();

        return new self(
            productReference: $checkoutLineItem->productReference(),
            quantity: $checkoutLineItem->quantity(),
            variantId: $checkoutLineItem->variantId(),
            name: $checkoutLineItem->name(),
            description: $checkoutLineItem->description(),
            imageUrls: $checkoutLineItem->imageUrls(),
            sku: $checkoutLineItem->sku(),
            requiresShipping: $checkoutLineItem->requiresShipping(),
            options: $checkoutLineItem->options(),
            metadata: $checkoutLineItem->metadata(),
            taxCode: $checkoutLineItem->taxCode(),
            stripePriceId: $checkoutLineItem->stripePriceId(),
            price: $price,
            subtotal: $subtotal,
            stripeProductId: $checkoutLineItem->stripeProductId(),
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

            $quantity = OrderData::integer($data['quantity']);

            if ($quantity < 1) {
                throw new OrderDataException();
            }

            $variantId = $data['variantId'] === null ? null : ProductData::identifier($data['variantId']);
            $storedOptions = OrderData::list($data['options']);

            if (count($storedOptions) > self::MAX_OPTIONS || ($storedOptions === []) !== ($variantId === null)) {
                throw new OrderDataException();
            }

            $options = [];
            $optionKeys = ['optionId', 'optionName', 'valueId', 'valueName'];

            foreach ($storedOptions as $option) {
                $option = OrderData::map($option);
                OrderData::validateAllowedKeys($option, $optionKeys);
                OrderData::validateRequiredKeys($option, $optionKeys);
                // SelectedOption enforces the Product rules for IDs and labels. OrderData::text() would also cap label length.
                $selectedOption = new SelectedOption(
                    OrderData::string($option['optionId']),
                    OrderData::string($option['optionName']),
                    OrderData::string($option['valueId']),
                    OrderData::string($option['valueName']),
                );
                $optionId = $selectedOption->optionId();

                if (isset($options[$optionId])) {
                    throw new OrderDataException();
                }

                $options[$optionId] = $selectedOption;

                // The original selection is a string-keyed map. PHP converts integer strings to integer keys.
                if (array_key_last($options) !== $optionId) {
                    throw new OrderDataException();
                }
            }

            $registry = new StripeCurrencyRegistry();
            $currency = OrderData::text($data['currency']);
            $providerPrice = $registry->fromDecimal(OrderData::text($data['price']), $currency);
            $price = $registry->toMoney($providerPrice);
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
            $subtotal = $price->multipliedBy($quantity);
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
                productReference: ProductData::reference($data['reference']),
                quantity: $quantity,
                variantId: $variantId,
                name: ProductData::requiredString($data['name']),
                description: ProductData::description($data['description']),
                imageUrls: ProductData::imageUrls(OrderData::list($data['images'])),
                sku: ProductData::optionalString($data['sku']),
                requiresShipping: OrderData::boolean($data['requiresShipping']),
                options: array_values($options),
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
        return $this->productReference;
    }

    public function quantity(): int
    {
        return $this->quantity;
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
