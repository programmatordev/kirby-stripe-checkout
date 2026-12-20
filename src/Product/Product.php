<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

use Kirby\Cms\File;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;

/**
 * Contains trusted product facts and optional request-scoped Kirby image access.
 * Native File objects are presentation handles, never persisted commerce data.
 */
final readonly class Product
{
    private string $name;

    /** @var list<SelectedOption> */
    private array $selectedOptions;

    private ?string $description;

    /** @var list<string> */
    private array $imageUrls;

    private ?string $sku;

    /** @var array<string, bool|int|string> */
    private array $metadata;

    private ?string $variantId;

    /**
     * @param array<mixed> $selectedOptions
     * @param array<mixed> $imageUrls
     * @param array<mixed, mixed> $metadata
     */
    public function __construct(
        private ProductRequest $request,
        string $name,
        private bool $requiresShipping,
        private Price|StripePriceReference $price,
        array $selectedOptions = [],
        ?string $description = null,
        array $imageUrls = [],
        ?string $sku = null,
        array $metadata = [],
        ?string $variantId = null,
        private ?File $image = null,
        private ?TaxCode $taxCode = null,
    ) {
        $this->name = ProductData::name($name);
        $this->description = ProductData::optionalString($description, 5000);
        $this->sku = ProductData::optionalString($sku, 500);
        $this->variantId = $variantId === null ? null : ProductData::identifier($variantId);
        $this->selectedOptions = ProductData::selectedOptions($this->request, $this->variantId, $selectedOptions);
        $this->imageUrls = ProductData::imageUrls($imageUrls);

        // Native presentation and URL-only consumers must agree on the first image.
        if ($this->image !== null && $this->image->url() !== ($this->imageUrls[0] ?? null)) {
            throw new InvalidProductException(ProductErrorCode::IMAGES_INVALID);
        }

        $this->metadata = ProductData::metadata($metadata);
    }

    public function request(): ProductRequest
    {
        return $this->request;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function requiresShipping(): bool
    {
        return $this->requiresShipping;
    }

    public function price(): Price|StripePriceReference
    {
        return $this->price;
    }

    public function priceSource(): PriceSource
    {
        return $this->price instanceof Price ? PriceSource::Kirby : PriceSource::Stripe;
    }

    public function taxCode(): ?TaxCode
    {
        return $this->taxCode;
    }

    /** @return list<SelectedOption> */
    public function selectedOptions(): array
    {
        return $this->selectedOptions;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    /** The original first image for Kirby transforms; external URLs have no File. */
    public function image(): ?File
    {
        return $this->image;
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

    /** @return array<string, bool|int|string> */
    public function metadata(): array
    {
        return $this->metadata;
    }

    public function variantId(): ?string
    {
        return $this->variantId;
    }
}
