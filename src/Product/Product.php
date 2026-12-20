<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

use Closure;
use Kirby\Cms\File;
use Kirby\Cms\Files;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\Internal\HasProductPrice;
use ProgrammatorDev\StripeCheckout\Product\Internal\TaxCodeValidator;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;
use Throwable;

/**
 * Contains trusted product facts and optional request-scoped Kirby image access.
 * Native File objects are presentation handles, never persisted commerce data.
 */
final class Product
{
    use HasProductPrice;

    private ?TaxCodeValidator $taxCodeValidator = null;

    private string $reference;

    private string $name;

    private ?string $description;

    /** @var Files<File>|(Closure(): Files<File>) */
    private Files|Closure $images;

    private ?string $sku;

    /** @var array<string, bool|int|string> */
    private array $metadata;

    /**
     * @param Files<File>|null $images
     * @param array<mixed, mixed> $metadata
     */
    public function __construct(
        string $reference,
        string $name,
        private ?bool $requiresShipping = null,
        Price|StripePriceReference|null $price = null,
        private ProductOptions $productOptions = new ProductOptions([], []),
        ?string $description = null,
        ?Files $images = null,
        ?string $sku = null,
        array $metadata = [],
        private ?TaxCode $taxCode = null,
    ) {
        $this->reference = ProductData::reference($reference);
        $this->sourcePrice = $price;
        $this->name = ProductData::name($name);
        $this->description = ProductData::optionalString($description, 5000);
        $this->sku = $productOptions->options() === [] ? ProductData::optionalString($sku, 500) : null;

        $this->images = $images?->filter('type', 'image') ?? new Files();
        $this->metadata = ProductData::metadata($metadata);
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function requiresShipping(): ?bool
    {
        return $this->requiresShipping;
    }

    public function taxCode(): ?TaxCode
    {
        $this->taxCodeValidator?->validate($this->taxCode);

        return $this->taxCode;
    }

    /** @internal */
    public function withTaxCodeValidator(TaxCodeValidator $validator): self
    {
        // A custom resolver can reuse a Product. Keep the catalogue snapshot local to this operation.
        $product = clone $this;
        $product->taxCodeValidator = $validator;
        $product->productOptions = $this->productOptions->withTaxCodeValidator($validator);

        return $product;
    }

    /** @return list<ProductOption> */
    public function options(): array
    {
        return $this->productOptions->options();
    }

    /** @return list<ProductVariant> */
    public function variants(): array
    {
        return $this->productOptions->variants();
    }

    /** @param array<string, string> $selectedOptions */
    public function matchVariant(array $selectedOptions): ?ProductVariant
    {
        return $this->productOptions->matchVariant($selectedOptions);
    }

    /**
     * @internal
     * @param array<string, string> $selectedOptions
     */
    public function variantForPurchase(array $selectedOptions): ?ProductVariant
    {
        return $this->productOptions->variantForPurchase($selectedOptions);
    }

    /**
     * @internal
     * @param Closure(StripePriceReference): StripePrice $resolver
     */
    public function withStripePriceResolver(Closure $resolver): self
    {
        // A custom resolver may reuse the same Product across requests. Keep the display price cache local to this lookup.
        $product = clone $this;
        $product->stripePriceResolver = $resolver;
        $product->productOptions = $this->productOptions->withStripePriceResolver($resolver);

        return $product;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /**
     * @internal
     * @param Closure(): Files<File> $images
     */
    public function withPageImages(Closure $images): self
    {
        $product = clone $this;
        $product->images = $images;

        return $product;
    }

    public function image(): ?File
    {
        return $this->resolveImages()->first();
    }

    /** @return Files<File> */
    public function images(): Files
    {
        // Kirby collections are mutable. A template may reorder or remove images without changing the product.
        return clone $this->resolveImages();
    }

    /** @return Files<File> */
    private function resolveImages(): Files
    {
        if ($this->images instanceof Files) {
            return $this->images;
        }

        // Lazy file lookups run after the guarded product resolver has returned.
        try {
            $this->images = ($this->images)();
        } catch (ProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::RESOLVER_FAILED, $error);
        }

        return $this->images;
    }

    public function sku(): ?string
    {
        return $this->sku;
    }

    /** @return array<string, bool|int|string> */
    public function metadata(): array
    {
        return $this->metadata;
    }
}
