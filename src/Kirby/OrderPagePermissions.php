<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Guards\PagePermissions;

/** @internal Blueprint customization must not remove commerce permissions. */
final class OrderPagePermissions extends PagePermissions
{
    public function setting(string $action, ?bool $default = null): ?bool
    {
        // Use the Guard's user so plugin and native permissions agree during impersonation.
        $permissions = $this->user->role()->permissions();

        // Kirby maps publishing to changeStatus. Resolve protected actions before its blanket grant to the internal user.
        return match ($action) {
            'create' => $this->user->isKirby(),
            'read', 'access', 'list' => $permissions->for(PluginPermissions::CATEGORY, 'orders.read'),
            'update' => $this->model instanceof OrderPage
                && $permissions->for(PluginPermissions::CATEGORY, 'orders.read')
                && $permissions->for(PluginPermissions::CATEGORY, 'orders.update')
                && parent::setting($action, $default),
            'delete' => $this->model instanceof OrderPage
                && $this->model->isDeletingStoredOrder()
                && $this->user->isKirby(),
            'changeSlug', 'changeStatus', 'changeTemplate', 'changeTitle', 'duplicate', 'move', 'sort', 'preview' => false,
            default => parent::setting($action, $default),
        };
    }
}
