<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\Language;
use Kirby\Content\Content;
use Kirby\Content\Version;

/** @internal Keeps the lifecycle delivery ledger available to storage reads and out of Kirby's content views. */
class OrderVersion extends Version
{
    public function content(Language|string $language = 'default'): Content
    {
        $content = parent::content($language);
        $fields = $content->toArray();

        // The native Page API and Panel editor pass through content even without a matching blueprint field.
        // Filter after language fallback so translated views cannot inherit the raw ledger.
        unset($fields['lifecycledeliveries']);

        return $content->update($fields, overwrite: true);
    }
}
