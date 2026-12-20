<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;

/**
 * Keep the effective decimal until display or purchase so an unused price cannot block another variant.
 *
 * @internal
 */
final class KirbyPriceInput
{
    private ?Price $price = null;

    public function __construct(
        private readonly string $amount,
        private readonly string $currency,
    ) {}

    public function currency(): string
    {
        return $this->currency;
    }

    public function resolve(): Price
    {
        if ($this->price !== null) {
            return $this->price;
        }

        $currencies = new StripeCurrencyRegistry();

        try {
            $snapshot = $currencies->fromDecimal($this->amount, $this->currency);
            $this->price = new Price($currencies->toMoney($snapshot));
        } catch (MoneyException $error) {
            throw new InvalidProductException(ProductErrorCode::PRICE_INVALID, $error);
        }

        return $this->price;
    }
}
