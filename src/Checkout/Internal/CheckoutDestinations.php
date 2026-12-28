<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

/** @internal Resolved URLs for a new purchase. The destination unused by its Checkout mode is null. */
final readonly class CheckoutDestinations
{
    public function __construct(
        public string $successDestination,
        public ?string $cancelDestination,
        public ?string $returnDestination,
    ) {}
}
