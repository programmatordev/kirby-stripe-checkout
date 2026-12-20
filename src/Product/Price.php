<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

use Brick\Money\Context\DefaultContext;
use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use Throwable;

/** Contains an exact Kirby-owned unit price. */
final readonly class Price
{
    private Money $price;

    public function __construct(Money $price)
    {
        try {
            // Brick requires matching contexts to add line amounts. Conversion must be exact.
            $this->price = $price->getContext() instanceof DefaultContext
                ? $price
                : $price->toContext(new DefaultContext());
            (new StripeCurrencyRegistry())->fromMoney($this->price);
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::PRICE_INVALID, $error);
        }
    }

    public function price(): Money
    {
        return $this->price;
    }
}
