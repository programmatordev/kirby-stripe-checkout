<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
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
        return self::fingerprint(
            items: $checkoutContext->items(),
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
        return self::fingerprint(
            items: $orderCreationContext->lineItems(),
            languageCode: $orderCreationContext->languageCode(),
            userUuid: $orderCreationContext->userUuid(),
            checkoutSource: $orderCreationContext->checkoutSource()->value,
            uiMode: $orderCreationContext->uiMode()->value,
            currency: $orderCreationContext->currency(),
            subtotal: (string) $orderCreationContext->subtotal()->getAmount(),
        );
    }

    /**
     * Only include facts shared by Checkout and the frozen Order so the same shipping quote remains valid.
     *
     * @return array<string, mixed>
     */
    private static function lineItem(CheckoutLineItem|InitiatingLineItemSnapshot $lineItem): array
    {
        return [
            'reference' => $lineItem->productReference(),
            'variantId' => $lineItem->variantId(),
            'sku' => $lineItem->sku(),
            'quantity' => $lineItem->quantity(),
            'price' => (string) $lineItem->price()->getAmount(),
            'subtotal' => (string) $lineItem->subtotal()->getAmount(),
            'requiresShipping' => $lineItem->requiresShipping(),
            'options' => array_map(
                static fn(SelectedOption $selectedOption): array => [
                    'optionId' => $selectedOption->optionId(),
                    'optionName' => $selectedOption->optionName(),
                    'valueId' => $selectedOption->valueId(),
                    'valueName' => $selectedOption->valueName(),
                ],
                $lineItem->options(),
            ),
            'metadata' => $lineItem->metadata(),
            'name' => $lineItem->name(),
            'description' => $lineItem->description(),
            'images' => $lineItem->imageUrls(),
            'priceSource' => $lineItem->priceSource()->value,
            'stripePriceId' => $lineItem->stripePriceId(),
            'stripeProductId' => $lineItem->stripeProductId(),
            'taxCode' => $lineItem->taxCode()?->id(),
        ];
    }

    /**
     * @param list<CheckoutLineItem>|list<InitiatingLineItemSnapshot> $items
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
            'items' => array_map(self::lineItem(...), $items),
            'languageCode' => $languageCode,
            'userUuid' => $userUuid,
            'checkoutSource' => $checkoutSource,
            'uiMode' => $uiMode,
            'currency' => $currency,
            'subtotal' => $subtotal,
        ]));
    }
}
