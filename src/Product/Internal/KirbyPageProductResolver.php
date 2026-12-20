<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Kirby\Cms\File;
use Kirby\Cms\Language;
use Kirby\Content\Content;
use ProgrammatorDev\StripeCheckout\Configuration\ProductConfiguration;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductResolverInterface;

/**
 * Resolves published Kirby Pages through the configured content-field map.
 *
 * @internal
 */
final class KirbyPageProductResolver implements ProductResolverInterface
{
    public function __construct(
        private readonly ProductConfiguration $configuration,
        private readonly KirbyPageLocator $locator = new KirbyPageLocator(),
        private readonly ProductCommerceResolver $commerce = new ProductCommerceResolver(),
    ) {}

    public function resolve(
        string $reference,
        ProductResolutionContext $context,
    ): Product {
        $page = $this->locator->find($context->site(), $reference);
        $fields = $this->configuration->fields();
        $language = Language::ensure($context->languageCode());
        $technicalContent = $page->content('default');
        $displayContent = $language->isDefault() ? $technicalContent : $page->content($language->code());
        $productOptions = (new ProductOptionsFactory($this->configuration, $context, commerce: $this->commerce))->fromField(
            $technicalContent,
            $displayContent->get($fields->options()),
        );
        $imageFiles = $this->imageFiles(
            $displayContent,
            $technicalContent,
            $fields->images(),
        );
        $imageUrls = array_map(
            static fn(File $imageFile): string => $imageFile->url(),
            array_slice($imageFiles, 0, 8),
        );
        $description = $fields->description() === null
            ? null
            : $this->localizedString($displayContent, $technicalContent, $fields->description());
        $name = $this->localizedString($displayContent, $technicalContent, $fields->name());

        if ($name === null) {
            throw new InvalidProductException(ProductErrorCode::NAME_MISSING);
        }

        $product = new Product(
            reference: $this->locator->canonicalReference($page),
            name: $name,
            requiresShipping: $this->commerce->requiresShipping($technicalContent, $fields, $context),
            productOptions: $productOptions,
            description: $description,
            imageUrls: $imageUrls,
            sku: $this->optionalString($technicalContent->get($fields->sku())->value()),
            metadata: count($imageFiles) > 8 ? ['imagesTruncated' => true] : [],
            image: $imageFiles[0] ?? null,
            taxCode: $this->commerce->taxCode($technicalContent, $fields, $context),
        );

        return $product->withPagePrice($this->commerce->price($technicalContent, $fields, $context));
    }

    /**
     * @param list<string> $fields
     * @return list<File>
     */
    private function imageFiles(Content $display, Content $technical, array $fields): array
    {
        $imagesByUrl = [];

        foreach ($fields as $field) {
            $files = $display->get($field)->toFiles();

            if ($files->isEmpty() && $display !== $technical) {
                $files = $technical->get($field)->toFiles();
            }

            foreach ($files as $file) {
                $url = $file->url();

                if (preg_match('#^https?://#', $url) === 1) {
                    // Preserve the Kirby File so templates retain operations such as crop(); URLs are projected only by the caller.
                    $imagesByUrl[$url] ??= $file;
                }
            }
        }

        return array_values($imagesByUrl);
    }

    private function localizedString(Content $display, Content $technical, string $field): ?string
    {
        return $this->optionalString($display->get($field)->value())
            ?? $this->optionalString($technical->get($field)->value());
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
