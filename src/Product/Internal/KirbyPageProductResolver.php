<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Kirby\Cms\File;
use Kirby\Cms\Files;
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
        private readonly ProductConfiguration $productConfiguration,
        private readonly KirbyPageLocator $kirbyPageLocator = new KirbyPageLocator(),
        private readonly ProductFieldResolver $productFieldResolver = new ProductFieldResolver(),
    ) {}

    public function resolve(
        string $reference,
        ProductResolutionContext $context,
    ): Product {
        $page = $this->kirbyPageLocator->find($context->site(), $reference);
        $productFields = $this->productConfiguration->fields();
        $language = Language::ensure($context->languageCode());
        $technicalContent = $page->content('default');
        $displayContent = $language->isDefault() ? $technicalContent : $page->content($language->code());
        $productOptionsFactory = new ProductOptionsFactory(
            productConfiguration: $this->productConfiguration,
            productResolutionContext: $context,
            productFieldResolver: $this->productFieldResolver,
        );
        $productOptions = $productOptionsFactory->fromField(
            $technicalContent,
            $displayContent->get($productFields->options()),
        );
        $description = $productFields->description() === null
            ? null
            : $this->localizedString($displayContent, $technicalContent, $productFields->description());
        $name = $this->localizedString($displayContent, $technicalContent, $productFields->name());

        if ($name === null) {
            throw new InvalidProductException(ProductErrorCode::NAME_MISSING);
        }

        $product = new Product(
            reference: $this->kirbyPageLocator->canonicalReference($page),
            name: $name,
            requiresShipping: $this->productFieldResolver->requiresShipping($technicalContent, $productFields, $context),
            productOptions: $productOptions,
            description: $description,
            sku: $this->optionalString($technicalContent->get($productFields->sku())->value()),
            taxCode: $this->productFieldResolver->taxCode($technicalContent, $productFields, $context),
        );

        return $product
            ->withPagePrice($this->productFieldResolver->price($technicalContent, $productFields, $context))
            ->withPageImages(fn(): Files => $this->images($displayContent, $technicalContent, $productFields->images()));
    }

    /**
     * @param list<string> $fields
     * @return Files<File>
     */
    private function images(Content $displayContent, Content $technicalContent, array $fields): Files
    {
        $images = new Files();

        foreach ($fields as $field) {
            // A translation containing only documents should still use the default language's images.
            $files = $displayContent->get($field)->toFiles()->filter('type', 'image');

            if ($files->isEmpty() && $displayContent !== $technicalContent) {
                $files = $technicalContent->get($field)->toFiles()->filter('type', 'image');
            }

            // Kirby merges by file ID, so repeated selections keep their position without resolving URLs.
            $images->add($files);
        }

        return $images;
    }

    private function localizedString(Content $displayContent, Content $technicalContent, string $field): ?string
    {
        return $this->optionalString($displayContent->get($field)->value())
            ?? $this->optionalString($technicalContent->get($field)->value());
    }

    private function optionalString(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
