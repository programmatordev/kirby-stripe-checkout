<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Cart\CartError;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;

/** @internal Explicit public JSON allowlist; never serialize domain objects wholesale. */
final class CartResponseMapper
{
    /** @return array<string, mixed> */
    public static function cart(Cart $cart): array
    {
        $items = [];

        foreach ($cart->items() as $cartItem) {
            $product = $cartItem->product();
            $options = [];

            foreach ($cartItem->options() as $selectedOption) {
                $options[] = [
                    'optionId' => $selectedOption->optionId(),
                    'optionName' => $selectedOption->optionName(),
                    'valueId' => $selectedOption->valueId(),
                    'valueName' => $selectedOption->valueName(),
                ];
            }

            $request = [
                'reference' => $cartItem->request()->reference(),
                'quantity' => $cartItem->quantity(),
                // Empty option maps remain JSON objects, not arrays.
                'options' => (object) $cartItem->request()->selectedOptions(),
            ];
            $items[] = [
                'id' => $cartItem->id(),
                'request' => $request,
                'product' => $product === null ? null : [
                    'name' => $product->name(),
                    'description' => $product->description(),
                    'images' => $cartItem->imageUrls(),
                    'sku' => $cartItem->sku(),
                    'requiresShipping' => $cartItem->requiresShipping(),
                    'options' => $options,
                ],
                'price' => self::money($cartItem->price()),
                'subtotal' => self::money($cartItem->subtotal()),
                'hasErrors' => $cartItem->hasErrors(),
                'errors' => array_map(self::error(...), $cartItem->errors()),
            ];
        }

        return [
            'revision' => $cart->revision(),
            'items' => $items,
            'count' => $cart->count(),
            'totalQuantity' => $cart->totalQuantity(),
            'currency' => $cart->currency()?->getCurrencyCode(),
            'subtotal' => self::money($cart->subtotal()),
            'shippingCountry' => $cart->shippingCountry(),
            'shippingCountryOptions' => (object) $cart->shippingCountryOptions(),
            'shippingQuote' => self::shippingQuote($cart->shippingQuote()),
            'empty' => $cart->isEmpty(),
            'available' => $cart->isAvailable(),
            'hasErrors' => $cart->hasErrors(),
            'errors' => array_map(self::error(...), $cart->errors()),
        ];
    }

    /** @return array<string, mixed> */
    public static function error(CartError $error): array
    {
        return array_filter([
            'code' => $error->code(),
            'message' => $error->message(),
            'itemId' => $error->itemId(),
            'field' => $error->field(),
            'details' => $error->context() === [] ? null : $error->context(),
        ], static fn(mixed $value): bool => $value !== null);
    }

    /** @return array{amount: string, currency: string}|null */
    private static function money(?Money $money): ?array
    {
        // Decimal strings preserve exact amounts and trailing currency decimals without forcing clients to parse them as floating-point numbers.
        return $money === null ? null : [
            'amount' => (string) $money->getAmount(),
            'currency' => $money->getCurrency()->getCurrencyCode(),
        ];
    }

    /**
     * @return array{
     *     status: string,
     *     options: list<array<string, mixed>>,
     *     reasonCode: ?string
     * }|null
     */
    private static function shippingQuote(?ShippingQuote $shippingQuote): ?array
    {
        if ($shippingQuote === null) {
            return null;
        }

        return [
            'status' => $shippingQuote->status()->value,
            'options' => array_map(static fn(ShippingOption $shippingOption): array => [
                'key' => $shippingOption->key(),
                'label' => $shippingOption->label(),
                'amount' => self::money($shippingOption->amount()),
                'deliveryEstimate' => $shippingOption->deliveryEstimate()?->toArray(),
                'taxBehavior' => $shippingOption->taxBehavior()->value,
                'taxCode' => $shippingOption->taxCode(),
            ], $shippingQuote->options()),
            'reasonCode' => $shippingQuote->reasonCode(),
        ];
    }
}
