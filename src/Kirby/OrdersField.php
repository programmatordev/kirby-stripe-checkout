<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Form\Field\DisplayField;
use ProgrammatorDev\StripeCheckout\Panel\OrdersPresenter;

/** @internal */
final class OrdersField extends DisplayField
{
    /** @return array<string, mixed> */
    public function props(): array
    {
        // Only the active tab resolves field props. OrderListing checks access before reading Orders.
        return [
            ...parent::props(),
            ...OrdersPresenter::present($this->kirby()),
        ];
    }
}
