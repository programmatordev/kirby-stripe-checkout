<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product;

/** Looks up a catalogue product independently of quantity and option selection. */
interface ProductResolverInterface
{
    public function resolve(
        string $reference,
        ProductResolutionContext $context,
    ): Product;
}
