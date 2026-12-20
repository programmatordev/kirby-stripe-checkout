<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\Page;
use Kirby\Cms\User;
use Kirby\Guards\PageGuards;

/** @internal Keep Kirby's Page abilities, action checks and validators for both Order models. */
final class OrderPageGuards extends PageGuards
{
    public function __construct(Page $model, User $user)
    {
        parent::__construct($model, $user);
        $this->permissions = new OrderPagePermissions($model, $user);
    }
}
