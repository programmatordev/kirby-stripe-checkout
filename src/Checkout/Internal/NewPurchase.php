<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;

/** @internal Live purchase facts used only until an Order has been saved. */
final readonly class NewPurchase
{
    public function __construct(
        public CheckoutContext $checkoutContext,
        public ShippingContext $shipping,
        public AttemptBinding $binding,
    ) {}
}
