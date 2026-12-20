<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Closure;
use Kirby\Content\Version;
use Kirby\Content\VersionId;
use Kirby\Data\Yaml;
use Kirby\Exception\PermissionException;
use Kirby\Form\Form;
use Kirby\Panel\Page as PanelPage;
use Kirby\Toolkit\BlockCollectionAccess;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleErrorCode;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderCustomFieldsValidator;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use Throwable;

/** @internal Ordinary Kirby fields with guarded custom-field edits and canonical storage. */
final class OrderPage extends ProtectedOrderPage
{
    private bool $deletingStoredOrder = false;

    public function panel(): PanelPage
    {
        return new OrderPagePanel($this);
    }

    /** @internal Used only by the store after reloading and checking eligibility. */
    #[BlockCollectionAccess]
    public function deleteStoredOrder(): bool
    {
        $this->deletingStoredOrder = true;

        try {
            return parent::delete();
        } finally {
            $this->deletingStoredOrder = false;
        }
    }

    /** @internal Opens only the native deletion permission for this operation. */
    public function isDeletingStoredOrder(): bool
    {
        return $this->deletingStoredOrder;
    }

    public function version(VersionId|string|null $versionId = null): Version
    {
        $id = VersionId::from($versionId ?? 'latest');

        return $id->is('changes')
            ? new OrderChangesVersion($this, $id)
            : new OrderVersion($this, $id);
    }

    /**
     * @param array<string, mixed>|null $input
     * @throws OrderStorageException
     */
    #[BlockCollectionAccess]
    public function update(?array $input = null, ?string $languageCode = null, bool $validate = false): static
    {
        // Kirby's commit guard runs too late to prevent a denied edit from revealing a storage error.
        $this->guards()->ensureAvailable('update');

        $store = new OrderPageStore($this->kirby());
        $page = $store->requirePage($this->id());

        return $page->updateCustomFields($input ?? [], $languageCode, $validate);
    }

    /** @param array<string, mixed> $input */
    private function updateCustomFields(array $input, ?string $languageCode, bool $validate): static
    {
        return parent::update($this->extractCustomFields($input), $languageCode, $validate);
    }

    /** @param array<string, mixed> $arguments */
    protected function commit(string $action, array $arguments, Closure $callback): mixed
    {
        if ($action === 'create') {
            return $this->commitCreation($arguments, $callback);
        }

        if ($action !== 'update') {
            return parent::commit($action, $arguments, $callback);
        }

        // Keep native before/after hooks and Form conversion, but never write a stale full form over canonical data or another custom-field edit.
        $languageCode = OrderData::string($arguments['languageCode'] ?? $this->kirby()->languageCode() ?? 'default');
        $baseline = $this->version('latest')->read($languageCode) ?? [];

        return parent::commit($action, $arguments, function (OrderPage $page, array $values, array $strings, ?string $languageCode) use ($baseline): OrderPage {
            // Read-only Object/Structure fields may have a display-only subset of the snapshot schema.
            // Never persist their Form re-encoding.
            $customFields = OrderData::map(array_filter(
                $strings,
                static fn(string $field): bool => $field !== 'lock' && OrderSchema::isReserved($field) === false,
                ARRAY_FILTER_USE_KEY,
            ));
            $changes = [];

            foreach ($customFields as $field => $value) {
                if (array_key_exists($field, $baseline) === false || $baseline[$field] !== $value) {
                    $changes[$field] = $value;
                }
            }

            return (new OrderPageStore($this->kirby()))->updateCustomFields($page->id(), $changes, $languageCode);
        });
    }

    /**
     * @param array<string, mixed> $arguments
     * @param Closure(OrderPage): OrderPage $callback Native creation writes and returns the same Page.
     */
    private function commitCreation(array $arguments, Closure $callback): OrderPage
    {
        $created = null;
        $initialData = OrderSerializer::decode($this->version('latest')->read('default') ?? [], $this->intendedTemplate()->name(), $this->slug());
        $creationData = $initialData;

        try {
            parent::commit('create', $arguments, static function (OrderPage $page) use ($callback, $initialData, &$creationData, &$created): OrderPage {
                // Kirby has applied defaults and all native before hooks, but this Page still uses memory storage: no order file exists yet.
                $content = $page->version('latest')->read('default') ?? [];
                $data = OrderSerializer::decode($content, $page->intendedTemplate()->name(), $page->slug());

                // Valid data is not necessarily unchanged data: native hooks may edit custom fields, but cannot replace the purchase facts.
                if (OrderSerializer::hash($data) !== OrderSerializer::hash($initialData)) {
                    throw new OrderStorageException(PersistenceErrorCode::VERIFY_FAILED);
                }

                $customFields = OrderCustomFieldsValidator::validate(array_filter(
                    $content,
                    static fn(string $field): bool => OrderSchema::isReserved($field) === false,
                    ARRAY_FILTER_USE_KEY,
                ));
                $event = HookDeliveryLedger::event($data, $customFields, LifecycleEventType::OrderCreated, 1);
                /** @var array<string, mixed> $options */
                $options = $page->kirby()->options();
                // Resolve only PHP housekeeping policy: historical order work must not depend on today's storefront Settings.
                $housekeeping = (new ConfigurationResolver())->housekeeping($options);
                $creationData = [
                    ...$data,
                    'lifecycleDeliveries' => [HookDeliveryLedger::pending($event, $housekeeping->lifecycleDeliveryPayloadRetentionDays())],
                ];
                // Add intent in memory so the native callback persists the order and its final creation snapshot together, not in two writes.
                $page->version('latest')->update(['lifecycleDeliveries' => Yaml::encode($creationData['lifecycleDeliveries'])], 'default');

                return $created = $callback($page);
            });
        } catch (Throwable $error) {
            // Only recover after this invocation's native write completed.
            // Collisions and failed writes do not produce a completed callback result.
            // Verification below still precedes lifecycle dispatch.
            if ($created instanceof self === false) {
                throw $error;
            }

            // ModelCommit normally flushes after its hook; an exception skips it.
            $this->kirby()->cache('pages')->flush();
            error_log('Stripe Checkout: ' . LifecycleErrorCode::CREATION_HOOK_FAILED);
        }

        $store = new OrderPageStore($this->kirby());
        $page = $store->requirePage($this->id());

        // Include the frozen delivery record in verification.
        // Later custom-field edits are allowed, but must not rewrite the initial event's snapshot.
        if (OrderSerializer::hash($store->data($page)) !== OrderSerializer::hash($creationData)) {
            throw new OrderStorageException(PersistenceErrorCode::VERIFY_FAILED);
        }

        return $page;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function extractCustomFields(array $input): array
    {
        $stored = $this->version('latest')->read('default') ?? [];
        $form = null;
        $formValues = null;
        $storedValues = null;
        $snapshotFields = array_map(strtolower(...), OrderSchema::SNAPSHOTS);
        $customFields = [];

        foreach ($input as $field => $value) {
            $field = strtolower($field);

            // Kirby's changes-version lock is transport metadata, not content.
            if ($field === 'lock') {
                continue;
            }

            if (OrderSchema::isReserved($field) === false) {
                $customFields[$field] = $value;
                continue;
            }

            $current = $stored[$field] ?? '';

            if ($value === $current || $value === null && $current === '') {
                continue;
            }

            // The Panel submits native form values, not raw text content.
            // Accept unchanged display projections, then discard them: only the store may write the complete canonical snapshots.
            $form ??= Form::for($this, language: 'default');
            $formValues ??= $form->toFormValues();

            if (array_key_exists($field, $formValues) && $value === $formValues[$field]) {
                continue;
            }

            if (in_array($field, $snapshotFields, true)) {
                try {
                    $submitted = is_string($value) ? Yaml::decode($value) : $value;
                    $storedValues ??= $form->toStoredValues();

                    if (
                        OrderData::normalize($submitted) === OrderData::normalize(Yaml::decode($current))
                        || OrderData::normalize($submitted) === OrderData::normalize($storedValues[$field] ?? null)
                    ) {
                        continue;
                    }
                } catch (Throwable) {
                }
            }

            throw new PermissionException(message: I18n::template('programmatordev.stripe-checkout.orders.errors.protectedFields'));
        }

        return $customFields;
    }
}
