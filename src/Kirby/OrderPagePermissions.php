<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Guards\PagePermissions;

/** @internal Blueprint customization must not remove Order permissions. */
final class OrderPagePermissions extends PagePermissions
{
    public function setting(string $action, ?bool $default = null): ?bool
    {
        // Native Page URLs and the Page API bypass the Stripe Checkout Area router.
        // Use the Guard's user so both paths respect the same role during impersonation.
        $permissions = $this->user->role()->permissions();
        $canRead = $permissions->for('access', StripeCheckoutPage::ID)
            && $permissions->for(PluginPermissions::CATEGORY, 'orders.read');

        // Kirby maps publishing to changeStatus. Resolve protected actions before its blanket grant to the internal user.
        return match ($action) {
            'create' => $this->user->isKirby(),
            'read', 'access', 'list' => $canRead,
            'update' => $this->model instanceof OrderPage
                && $canRead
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
