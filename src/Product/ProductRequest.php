<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;

/**
 * Carries an untrusted product reference and the customer's selected options.
 */
final readonly class ProductRequest
{
    private string $reference;

    /** @var array<string, string> */
    private array $selectedOptions;

    /** @param array<mixed, mixed> $selectedOptions */
    public function __construct(
        string $reference,
        private int $quantity = 1,
        array $selectedOptions = [],
    ) {
        $this->reference = ProductData::reference($reference);

        if ($this->quantity < 1 || count($selectedOptions) > 32) {
            throw new InvalidProductException(ProductErrorCode::REQUEST_INVALID);
        }

        $normalized = [];

        foreach ($selectedOptions as $optionId => $valueId) {
            if (is_string($optionId) === false) {
                throw new InvalidProductException(ProductErrorCode::REQUEST_INVALID);
            }

            $normalized[ProductData::identifier($optionId)] = ProductData::identifier($valueId);
        }

        // Distinct IDs such as "01" and "001" must sort identically regardless of submission order.
        ksort($normalized, SORT_STRING);
        $this->selectedOptions = $normalized;
    }

    public function reference(): string
    {
        return $this->reference;
    }

    public function quantity(): int
    {
        return $this->quantity;
    }

    /** @return array<string, string> */
    public function selectedOptions(): array
    {
        return $this->selectedOptions;
    }
}
