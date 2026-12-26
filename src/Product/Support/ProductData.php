<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Support;

use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;

/**
 * Validates product facts shared by the live catalogue and frozen order lines.
 *
 * @internal
 */
final class ProductData
{
    // Stripe accepts up to eight images per inline product. Keep the same limit on stored lines.
    // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-images
    public const MAX_CHECKOUT_IMAGES = 8;

    public static function identifier(mixed $value): string
    {
        return self::requiredString($value, 128);
    }

    public static function name(mixed $value): string
    {
        return self::requiredString($value, 500);
    }

    public static function reference(mixed $value): string
    {
        return self::requiredString($value, 2048);
    }

    public static function optionalString(mixed $value, int $maximum = 5000): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return self::requiredString($value, $maximum);
    }

    public static function requiredString(mixed $value, int $maximum): string
    {
        // Reject unsafe Unicode at resolution, not only when the product is later frozen into an order.
        // Keep the existing byte-based product limits.
        if (
            is_string($value) === false
            || $value === ''
            || trim($value) !== $value
            || strlen($value) > $maximum
            || TextValidator::isSingleLine($value) === false
        ) {
            throw new InvalidProductException();
        }

        return $value;
    }

    /**
     * @param array<mixed> $selectedOptions
     * @return list<SelectedOption>
     */
    public static function selectedOptions(ProductRequest $request, ?string $variantId, array $selectedOptions): array
    {
        $requestedOptions = $request->selectedOptions();
        $optionValues = [];

        foreach ($selectedOptions as $selectedOption) {
            if (
                $selectedOption instanceof SelectedOption === false
                || isset($optionValues[$selectedOption->optionId()])
            ) {
                throw new InvalidProductException(ProductErrorCode::SELECTED_OPTIONS_INVALID);
            }

            $optionValues[$selectedOption->optionId()] = $selectedOption->valueId();
        }

        ksort($optionValues, SORT_STRING);

        if ($optionValues !== $requestedOptions) {
            throw new InvalidProductException(ProductErrorCode::SELECTED_OPTIONS_INVALID);
        }

        if (($requestedOptions === []) !== ($variantId === null)) {
            throw new InvalidProductException(ProductErrorCode::VARIANT_INVALID);
        }

        return array_values($selectedOptions);
    }

    /**
     * @param array<mixed> $imageUrls
     * @return list<string>
     */
    public static function imageUrls(array $imageUrls): array
    {
        if (count($imageUrls) > self::MAX_CHECKOUT_IMAGES || array_is_list($imageUrls) === false) {
            throw new InvalidProductException(ProductErrorCode::IMAGES_INVALID);
        }

        $normalized = [];

        foreach ($imageUrls as $url) {
            $url = self::requiredString($url, 2048);
            $scheme = parse_url($url, PHP_URL_SCHEME);

            if (in_array($scheme, ['http', 'https'], true) === false || isset($normalized[$url])) {
                throw new InvalidProductException(ProductErrorCode::IMAGES_INVALID);
            }

            $normalized[$url] = true;
        }

        return array_keys($normalized);
    }

    /**
     * @param array<mixed, mixed> $metadata
     * @return array<string, bool|int|string>
     */
    public static function metadata(array $metadata): array
    {
        $normalized = [];

        foreach ($metadata as $key => $value) {
            if (is_string($key) === false || is_bool($value) === false && is_int($value) === false && is_string($value) === false) {
                throw new InvalidProductException(ProductErrorCode::METADATA_INVALID);
            }

            $normalized[self::identifier($key)] = is_string($value)
                ? self::requiredString($value, 500)
                : $value;
        }

        ksort($normalized);

        return $normalized;
    }
}
