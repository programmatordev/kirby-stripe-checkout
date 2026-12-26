<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

use Closure;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Internal\HasProductPrice;
use ProgrammatorDev\StripeCheckout\Product\Internal\TaxCodeValidator;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;

/** Exposes one variant with its effective commerce values. */
final class ProductVariant
{
    use HasProductPrice;

    private ?TaxCodeValidator $taxCodeValidator = null;

    private string $id;

    /** @var array<string, string> */
    private array $selectedOptions;

    private ?string $sku;

    /**
     * @param array<mixed, mixed> $selectedOptions
     * @param ?TaxCode $taxCode The effective classification after inheritance. Null leaves the choice to Stripe.
     */
    public function __construct(
        string $id,
        array $selectedOptions,
        private bool $enabled,
        Price|StripePriceReference|null $price,
        private ?bool $requiresShipping,
        ?string $sku = null,
        private ?TaxCode $taxCode = null,
    ) {
        $this->sourcePrice = $price;
        $this->id = ProductData::identifier($id);
        $normalized = [];

        foreach ($selectedOptions as $optionId => $valueId) {
            if (is_string($optionId) === false) {
                throw new InvalidProductException(ProductErrorCode::OPTIONS_INVALID);
            }

            $normalized[ProductData::identifier($optionId)] = ProductData::identifier($valueId);
        }

        if ($normalized === []) {
            throw new InvalidProductException(ProductErrorCode::OPTIONS_INVALID);
        }

        ksort($normalized, SORT_STRING);
        $this->selectedOptions = $normalized;
        $this->sku = ProductData::optionalString($sku, 500);
    }

    public function id(): string
    {
        return $this->id;
    }

    /** @return array<string, string> */
    public function selectedOptions(): array
    {
        return $this->selectedOptions;
    }

    public function enabled(): bool
    {
        return $this->enabled;
    }

    public function sku(): ?string
    {
        return $this->sku;
    }

    /**
     * @internal
     * @param Closure(StripePriceReference): StripePrice $resolver
     */
    public function withStripePriceResolver(Closure $resolver): self
    {
        $variant = clone $this;
        $variant->stripePriceResolver = $resolver;

        return $variant;
    }

    public function requiresShipping(): bool
    {
        return $this->requiresShipping ?? throw new InvalidProductException(ProductErrorCode::SHIPPING_MISSING);
    }

    public function taxCode(): ?TaxCode
    {
        $this->taxCodeValidator?->validate($this->taxCode);

        return $this->taxCode;
    }

    /** @internal */
    public function withTaxCodeValidator(TaxCodeValidator $validator): self
    {
        $variant = clone $this;
        $variant->taxCodeValidator = $validator;

        return $variant;
    }

    /**
     * @return array{
     *   id: string,
     *   selectedOptions: array<string, string>,
     *   enabled: bool,
     *   sku: ?string,
     *   price: ?array{amount: string, currency: string},
     *   stripePrice: ?array{priceId: string, productId: string, name: string, price: array{amount: string, currency: string}, taxBehavior: string, description: ?string, images: list<string>, nickname: ?string, taxCode: ?string},
     *   requiresShipping: bool,
     *   taxCode: ?string
     * }
     */
    public function toArray(): array
    {
        $price = $this->price();
        $stripePrice = $this->stripePrice();

        return [
            'id' => $this->id,
            'selectedOptions' => $this->selectedOptions,
            'enabled' => $this->enabled,
            'sku' => $this->sku,
            'price' => $price === null ? null : [
                'amount' => $price->getAmount()->toString(),
                'currency' => $price->getCurrency()->getCurrencyCode(),
            ],
            'stripePrice' => $stripePrice === null ? null : [
                'priceId' => $stripePrice->priceId(),
                'productId' => $stripePrice->productId(),
                'name' => $stripePrice->name(),
                'price' => [
                    'amount' => $stripePrice->price()->getAmount()->toString(),
                    'currency' => $stripePrice->price()->getCurrency()->getCurrencyCode(),
                ],
                'taxBehavior' => $stripePrice->taxBehavior(),
                'description' => $stripePrice->description(),
                'images' => $stripePrice->images(),
                'nickname' => $stripePrice->nickname(),
                'taxCode' => $stripePrice->taxCode(),
            ],
            'requiresShipping' => $this->requiresShipping(),
            'taxCode' => $this->taxCode()?->id(),
        ];
    }
}
