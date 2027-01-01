<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Form\Field\DisplayField;
use ProgrammatorDev\StripeCheckout\Panel\OverviewPresenter;

/** @internal */
final class OverviewField extends DisplayField
{
    /** @return array<string, mixed> */
    public function props(): array
    {
        return [
            ...parent::props(),
            ...OverviewPresenter::present($this->kirby()),
        ];
    }
}
