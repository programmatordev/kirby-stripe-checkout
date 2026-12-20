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
            sku: $this->optionalString($technicalContent->get($fields->sku())->value()),
            taxCode: $this->commerce->taxCode($technicalContent, $fields, $context),
        );

        return $product
            ->withPagePrice($this->commerce->price($technicalContent, $fields, $context))
            ->withPageImages(fn(): Files => $this->images($displayContent, $technicalContent, $fields->images()));
    }

    /**
     * @param list<string> $fields
     * @return Files<File>
     */
    private function images(Content $display, Content $technical, array $fields): Files
    {
        $images = new Files();

        foreach ($fields as $field) {
            // A translation containing only documents should still use the default language's images.
            $files = $display->get($field)->toFiles()->filter('type', 'image');

            if ($files->isEmpty() && $display !== $technical) {
                $files = $technical->get($field)->toFiles()->filter('type', 'image');
            }

            // Kirby merges by file ID, so repeated selections keep their position without resolving URLs.
            $images->add($files);
        }

        return $images;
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
