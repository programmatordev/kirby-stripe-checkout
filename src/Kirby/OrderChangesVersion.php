<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\Language;
use Kirby\Content\Lock;
use Kirby\Toolkit\BlockCollectionAccess;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;

/** @internal Native editing version with live, read-only order facts. */
final class OrderChangesVersion extends OrderVersion
{
    /** @return array<string, string>|null */
    #[BlockCollectionAccess]
    public function read(Language|string $language = 'default'): ?array
    {
        $fields = parent::read($language);

        if ($fields === null) {
            return null;
        }

        // Kirby publishes the complete changes version, including disabled fields.
        // Its saved copy must not roll back or conflict with newer facts.
        $customFields = array_filter(
            $fields,
            static fn(string $field): bool => OrderSchema::isReserved($field) === false,
            ARRAY_FILTER_USE_KEY,
        );
        // VersionCache belongs to the model instance.
        // A canonical write through another Page cannot refresh this retained model's cached latest values.
        /** @var OrderPage $model */
        $model = $this->model;
        $page = (new OrderPageStore($model->kirby()))->requireQueryableOrderPage($model->id());
        $latest = $page->version('latest')->read($language) ?? [];
        $protectedFields = array_filter(
            $latest,
            OrderSchema::isReserved(...),
            ARRAY_FILTER_USE_KEY,
        );

        // Read the same language; Kirby's content() supplies default-language fallback without copying canonical fields into a translation.
        return [...$customFields, ...$protectedFields];
    }

    #[BlockCollectionAccess]
    public function lock(Language|string $language = 'default'): Lock
    {
        // Passing the same ID to sibling() lets Kirby read the stored lock without our read() override.
        return $this->sibling($this->id)->lock($language);
    }

    #[BlockCollectionAccess]
    public function unlock(Language|string $language = 'default', bool $force = false): void
    {
        // parent::unlock() would write the live ledger from our read() directly to storage,
        // bypassing prepareFieldsBeforeWrite(). A native Version reads only the stored pending fields.
        $this->sibling($this->id)->unlock($language, $force);
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    protected function prepareFieldsBeforeWrite(array $fields, Language $language): array
    {
        /** @var array<string, mixed> $fields */
        $fields = parent::prepareFieldsBeforeWrite($fields, $language);

        // Kirby merges read() into subsequent saves. A pending copy of the ledger would survive housekeeping.
        unset($fields['lifecycledeliveries']);

        return $fields;
    }
}
