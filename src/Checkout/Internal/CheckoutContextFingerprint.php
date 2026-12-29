<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;

/**
 * @internal Canonical purchase fingerprint shared by quote and order preparation.
 *
 * Includes the complete initiating line facts exposed to shipping resolution,
 * not later provider-authoritative reconciliation data.
 */
final class CheckoutContextFingerprint
{
    public static function fromCheckout(CheckoutContext $checkoutContext): string
    {
        $items = array_map(
            static fn(CheckoutLineItem $item): array => [
                'reference' => $item->productReference(),
                'variantId' => $item->variantId(),
                'sku' => $item->sku(),
                'quantity' => $item->quantity(),
                'price' => (string) $item->price()->getAmount(),
                'subtotal' => (string) $item->subtotal()->getAmount(),
                'requiresShipping' => $item->requiresShipping(),
                'options' => array_map(
                    static fn(SelectedOption $option): array => [
                        'optionId' => $option->optionId(),
                        'optionName' => $option->optionName(),
                        'valueId' => $option->valueId(),
                        'valueName' => $option->valueName(),
                    ],
                    $item->options(),
                ),
                'metadata' => $item->metadata(),
                'name' => $item->name(),
                'description' => $item->description(),
                'images' => $item->imageUrls(),
                'priceSource' => $item->priceSource()->value,
                'stripePriceId' => $item->stripePriceId(),
                'stripeProductId' => $item->stripeProductId(),
                'taxCode' => $item->taxCode()?->id(),
            ],
            $checkoutContext->items(),
        );

        return self::fingerprint(
            items: $items,
            languageCode: $checkoutContext->languageCode(),
            userUuid: $checkoutContext->userUuid(),
            checkoutSource: $checkoutContext->checkoutSource()->value,
            uiMode: $checkoutContext->uiMode()->value,
            currency: $checkoutContext->currency()->getCurrencyCode(),
            subtotal: (string) $checkoutContext->subtotal()->getAmount(),
        );
    }

    public static function fromOrder(OrderCreationContext $orderCreationContext): string
    {
        // Match fromCheckout's purchase projection.
        // Including persistence-only fields would invalidate the same shipping quote after snapshotting.
        $items = array_map(
            static fn(OrderLineItemSnapshot $item): array => [
                'reference' => $item->productReference(),
                'variantId' => $item->variantId(),
                'sku' => $item->sku(),
                'quantity' => $item->quantity(),
                'price' => (string) $item->price()->getAmount(),
                'subtotal' => (string) $item->subtotal()->getAmount(),
                'requiresShipping' => $item->requiresShipping(),
                'options' => array_map(
                    static fn(SelectedOption $option): array => [
                        'optionId' => $option->optionId(),
                        'optionName' => $option->optionName(),
                        'valueId' => $option->valueId(),
                        'valueName' => $option->valueName(),
                    ],
                    $item->options(),
                ),
                'metadata' => $item->metadata(),
                'name' => $item->name(),
                'description' => $item->description(),
                'images' => $item->imageUrls(),
                'priceSource' => $item->priceSource()->value,
                'stripePriceId' => $item->stripePriceId(),
                'stripeProductId' => $item->stripeProductId(),
                'taxCode' => $item->taxCode()?->id(),
            ],
            $orderCreationContext->lineItems(),
        );

        return self::fingerprint(
            items: $items,
            languageCode: $orderCreationContext->languageCode(),
            userUuid: $orderCreationContext->userUuid(),
            checkoutSource: $orderCreationContext->checkoutSource()->value,
            uiMode: $orderCreationContext->uiMode()->value,
            currency: $orderCreationContext->currency(),
            subtotal: (string) $orderCreationContext->subtotal()->getAmount(),
        );
    }

    /**
     * @param list<array<string, mixed>> $items
     */
    private static function fingerprint(
        array $items,
        ?string $languageCode,
        ?string $userUuid,
        string $checkoutSource,
        string $uiMode,
        string $currency,
        string $subtotal,
    ): string {
        return hash('sha256', OrderData::json([
            'items' => $items,
            'languageCode' => $languageCode,
            'userUuid' => $userUuid,
            'checkoutSource' => $checkoutSource,
            'uiMode' => $uiMode,
            'currency' => $currency,
            'subtotal' => $subtotal,
        ]));
    }
}
