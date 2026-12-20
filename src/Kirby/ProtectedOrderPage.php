<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\Page;
use Kirby\Content\VersionId;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Guards\PageGuards;
use Kirby\Toolkit\BlockCollectionAccess;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;

/**
 * @internal Shared storage behavior and guards outside Kirby's normal action checks.
 * Standard Page actions use Kirby's rules with OrderPagePermissions.
 *
 * Kirby checks the concrete method for BlockCollectionAccess.
 * Overrides must repeat the attribute to keep collection reads from calling these actions.
 */
abstract class ProtectedOrderPage extends Page
{
    /**
     * @param array<string, mixed> $content
     * @return array<string, mixed>
     */
    public function createContent(array $content = []): array
    {
        // Keep native defaults and save handlers for custom fields, but do not manufacture final payment facts from canonical blueprint defaults.
        /** @var array<string, mixed> $created */
        $created = array_filter(
            parent::createContent($content),
            static fn(string $field): bool => OrderSchema::isReserved($field) === false,
            ARRAY_FILTER_USE_KEY,
        );

        foreach ($content as $field => $value) {
            if (OrderSchema::isReserved($field)) {
                // Canonical values have already passed OrderSerializer and must not be re-shaped by display-only Object/Structure fields.
                $created[strtolower($field)] = $value;
            }
        }

        return $created;
    }

    public function guards(): PageGuards
    {
        return OrderPageGuards::for($this);
    }

    #[BlockCollectionAccess]
    public function publish(): static
    {
        // Direct publish() moves the draft on disk without running changeStatus()'s guards.
        $this->guards()->ensureExecutable('publish');

        return parent::publish();
    }

    /** @param array<string, mixed> $props */
    #[BlockCollectionAccess]
    public function createChild(array $props): Page
    {
        // Kirby checks the new child's permissions, not this parent's.
        // A child with a different template must not bypass the controlled order creator.
        throw new PermissionException(message: I18n::template('programmatordev.stripe-checkout.orders.errors.manualCreation'));
    }

    /** @param array<string, mixed> $options */
    #[BlockCollectionAccess]
    public function copy(array $options = []): static
    {
        // Low-level copy() does not run duplicate()'s permission checks.
        throw new PermissionException(message: I18n::template('programmatordev.stripe-checkout.orders.errors.protectedStructure'));
    }

    /** @param array<string, mixed>|null $data */
    #[BlockCollectionAccess]
    public function save(?array $data = null, ?string $languageCode = null, bool $overwrite = false): static
    {
        // Low-level save() bypasses update() and its protected-field checks.
        throw new PermissionException(message: I18n::template('programmatordev.stripe-checkout.orders.errors.directSave'));
    }

    /** @param array<string, mixed> $data */
    #[BlockCollectionAccess]
    public function render(array $data = [], $contentType = 'html', VersionId|string|null $versionId = null): string
    {
        throw new NotFoundException();
    }

    /**
     * @internal Called only after storage validation, never through ordinary save().
     * @param array<string, mixed> $data
     */
    #[BlockCollectionAccess]
    final public function persistOrderContent(array $data, string $languageCode = 'default'): static
    {
        return parent::save($data, $languageCode, true);
    }
}
