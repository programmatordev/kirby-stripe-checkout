<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Support;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\PurchaseItem;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;

final class ProductFixture
{
    /** @param array<string, string> $selectedOptions */
    public static function lineItem(
        Product $product,
        int $quantity = 1,
        array $selectedOptions = [],
        ?StripePrice $stripePrice = null,
    ): CheckoutLineItem {
        $productRequest = new ProductRequest($product->reference(), $quantity, $selectedOptions);

        return new CheckoutLineItem(PurchaseItem::select($product, $productRequest), $stripePrice);
    }

    /** @param list<SelectedOption> $options */
    public static function singleVariant(
        array $options,
        Price|StripePriceReference $price,
        bool $requiresShipping,
        string $id,
        ?string $sku = null,
        ?TaxCode $taxCode = null,
    ): ProductOptions {
        $productOptions = [];
        $selectedOptions = [];

        foreach ($options as $option) {
            $productOptions[] = new ProductOption($option->optionId(), $option->optionName(), [
                new ProductOptionValue($option->valueId(), $option->valueName()),
            ]);
            $selectedOptions[$option->optionId()] = $option->valueId();
        }

        return new ProductOptions($productOptions, [
            new ProductVariant($id, $selectedOptions, true, $price, $requiresShipping, $sku, $taxCode),
        ]);
    }
}
