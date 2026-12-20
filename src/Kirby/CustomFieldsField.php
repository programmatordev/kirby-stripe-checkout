<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

/** Adapts the synchronized custom-field editor to Kirby's field API. */
final class CustomFieldsField extends SynchronizedStructureField
{
    protected function adapter(): SynchronizedStructureAdapterInterface
    {
        return new CustomFieldStructureAdapter();
    }
}
