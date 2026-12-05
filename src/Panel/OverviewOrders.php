<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

/** @internal The bounded order lists shown together on the Overview. */
final readonly class OverviewOrders
{
    /**
     * @param list<OrderSummary> $recentSuccessful
     * @param list<OrderSummary> $requiringDisputeResponse
     */
    public function __construct(
        private array $recentSuccessful,
        private array $requiringDisputeResponse,
    ) {}

    /** @return list<OrderSummary> */
    public function recentSuccessful(): array
    {
        return $this->recentSuccessful;
    }

    /** @return list<OrderSummary> */
    public function requiringDisputeResponse(): array
    {
        return $this->requiringDisputeResponse;
    }
}
