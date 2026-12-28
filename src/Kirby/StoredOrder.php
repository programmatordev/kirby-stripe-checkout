<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

/** @internal The native Order Page and its validated data from a single read. */
final readonly class StoredOrder
{
    /** @param array<string, mixed> $data */
    public function __construct(
        public OrderPage $orderPage,
        public array $data,
    ) {}
}
