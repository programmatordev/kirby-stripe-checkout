<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Brick\Money\Currency;
use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Cart\CartError;
use ProgrammatorDev\StripeCheckout\Cart\CartItem;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;

/** @internal Calculated for display from a CartSnapshot and the current catalogue and customer context. */
final readonly class CartView
{
    /**
     * @param list<CartItem> $items
     * @param array<string, string> $shippingCountryOptions
     * @param list<CartError> $errors
     */
    public function __construct(
        public ?string $userId,
        public ?string $languageCode,
        public bool $available,
        public array $items,
        public ?Currency $currency,
        public ?Money $subtotal,
        public ?ShippingQuote $shippingQuote,
        public array $shippingCountryOptions,
        public array $errors,
    ) {}
}
