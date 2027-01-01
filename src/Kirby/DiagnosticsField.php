<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Form\Field\DisplayField;
use ProgrammatorDev\StripeCheckout\Panel\DiagnosticsPresenter;

/** @internal */
final class DiagnosticsField extends DisplayField
{
    /** @return array<string, mixed> */
    public function props(): array
    {
        $kirby = $this->kirby();
        PluginPermissions::require($kirby, 'diagnostics.read');

        // Kirby resolves field props only for the active tab. Other tabs skip the local Order checks.
        return [
            ...parent::props(),
            ...DiagnosticsPresenter::present($kirby),
        ];
    }
}
