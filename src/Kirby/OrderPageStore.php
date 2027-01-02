<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Cms\User;
use Kirby\Data\Yaml;
use Kirby\Toolkit\A;
use Kirby\Uuid\Uri;
use Kirby\Uuid\Uuids;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SavedPurchase;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\LifecycleNotification;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderCustomFieldsValidator;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\Internal\StripeEventLedger;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use Throwable;

/** @internal Native Page persistence; no provider requests, sessions or public mutation API. */
final class OrderPageStore
{
    public function __construct(private readonly App $kirby) {}

    public function initialize(): OrdersPage
    {
        $this->requireUuids();

        if (($container = $this->container()) !== null) {
            return $container;
        }

        try {
            $this->kirby->impersonate('kirby', fn(): Page => Page::create([
                'slug' => OrderSchema::ORDERS_PAGE_ID,
                'template' => OrderSchema::ORDERS_PAGE_TEMPLATE,
                'isDraft' => true,
                'site' => $this->kirby->site()->clone(),
                'content' => [
                    'title' => 'Stripe Checkout Orders',
                    // Keep the field a YAML string even in creation hooks, before Kirby writes the file.
                    'stripeCheckout' => Yaml::encode(OrderSchema::METADATA),
                ],
            ]));
        } catch (Throwable) {
            // Accept only a fully persisted, owned winner of concurrent setup.
            if (($container = $this->container()) !== null) {
                return $container;
            }

            throw new OrderStorageException(PersistenceErrorCode::WRITE_FAILED);
        }

        return $this->container() ?? throw new OrderStorageException(PersistenceErrorCode::VERIFY_FAILED);
    }

    private function findContainer(): ?Page
    {
        // A fresh native inventory must not reuse an earlier request-scoped collection or the temporary model left by a failed Page creation.
        return $this->kirby->site()->clone()->findPageOrDraft(OrderSchema::ORDERS_PAGE_ID);
    }

    public function hasContainer(): bool
    {
        return $this->findContainer() !== null;
    }

    /** @phpstan-impure Reads the current filesystem inventory. */
    public function container(): ?OrdersPage
    {
        $page = $this->findContainer();

        if ($page === null) {
            return null;
        }

        // Kirby can also find a Page by its translated slug.
        if (
            $page instanceof OrdersPage === false
            || $page->id() !== OrderSchema::ORDERS_PAGE_ID
            || $page->isDraft() === false
            || $page->intendedTemplate()->name() !== OrderSchema::ORDERS_PAGE_TEMPLATE
        ) {
            throw new OrderStorageException(PersistenceErrorCode::MODEL_MISMATCH);
        }

        try {
            $content = $page->version('latest')->read('default');
            $metadata = OrderData::map(Yaml::decode($content['stripecheckout'] ?? ''));

            if ($metadata !== OrderSchema::METADATA) {
                throw new OrderDataException();
            }
        } catch (Throwable) {
            throw new OrderStorageException(PersistenceErrorCode::CONTENT_INVALID);
        }

        return $page;
    }

    public function create(
        OrderCreationContext $orderCreationContext,
        CheckoutAttempt $checkoutAttempt,
        DateTimeImmutable $createdAt,
    ): OrderPage {
        $orderPage = $this->persistCreation($orderCreationContext, $checkoutAttempt, $createdAt);
        $this->dispatchCreated($orderPage);

        // Listeners may update custom fields before delivery finishes.
        return $this->requirePage($orderPage->id());
    }

    private function persistCreation(
        OrderCreationContext $orderCreationContext,
        CheckoutAttempt $checkoutAttempt,
        DateTimeImmutable $createdAt,
    ): OrderPage {
        $this->requireUuids();
        $orderUuid = $orderCreationContext->uuid();
        $data = OrderSerializer::creation(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: $checkoutAttempt,
            createdAt: $createdAt,
        );

        try {
            // Custom-field filters run before content creation and outside impersonation.
            // Kirby binds the Order creation context to the filter's $context parameter by name.
            $fields = OrderCustomFieldsValidator::validate($this->kirby->apply('programmatordev.stripe-checkout.order.fields', [
                'fields' => [],
                'context' => $orderCreationContext,
            ], 'fields'));
        } catch (Throwable) {
            throw new OrderDataException(OrderErrorCode::CUSTOM_FIELDS_INVALID);
        }

        $container = $this->initialize();

        try {
            $orderPage = $this->kirby->impersonate('kirby', fn(): Page => Page::create([
                'parent' => $container,
                'site' => $this->kirby->site(),
                'slug' => $orderUuid,
                'template' => OrderSchema::ORDER_PAGE_TEMPLATE,
                'isDraft' => true,
                'content' => [...$fields, ...OrderSerializer::encodeNormalized($data)],
            ]));
        } catch (ConfigurationException|OrderStorageException $error) {
            throw $error;
        } catch (Throwable) {
            // Never adopt a colliding order, including a valid-looking record.
            throw new OrderStorageException(PersistenceErrorCode::WRITE_FAILED);
        }

        // OrderPage::commitCreation() returns the draft it reloaded and verified after Kirby's hooks.
        if ($orderPage instanceof OrderPage === false || $orderPage->id() !== OrderSchema::ORDERS_PAGE_ID . '/' . $orderUuid) {
            throw new OrderStorageException(PersistenceErrorCode::VERIFY_FAILED);
        }

        return $orderPage;
    }

    private function dispatchCreated(OrderPage $orderPage): void
    {
        // The verified creation ledger contains one event. Ordinary Page content hides this field.
        $fields = $orderPage->version('latest')->read('default');
        $deliveries = Yaml::decode($fields['lifecycledeliveries'] ?? '');
        (new OrderHookDispatcher($this->kirby))->dispatch(
            orderPageUuid: OrderData::string(A::get($deliveries, '0.event.pageUuid')),
            deliveryId: OrderData::string(A::get($deliveries, '0.event.deliveryId')),
        );
    }

    /**
     * Serializes the identity lookup with local creation, then releases the lock.
     *
     * The structured attempt token reserves this Kirby UUID before submission.
     * Because Order slugs equal their UUID IDs, the persisted Page is also the durable lookup for retries of that attempt.
     * Product/shipping resolution finishes before this call.
     * Request customization stays in the callback so only the winning creator runs it;
     * post-commit lifecycle delivery and provider Session calls run after the lock is released.
     *
     * @param Closure(): CheckoutAttempt $prepare
     */
    public function createAttemptOnce(string $orderUuid, Closure $prepare): CheckoutAttempt|SavedPurchase
    {
        $orderPageUuid = OrderData::pageUuid($orderUuid);

        $createdPage = null;
        $attempt = OrderWriteLock::run(
            $this->kirby,
            'checkout-attempt:' . $orderUuid,
            function () use ($orderUuid, $orderPageUuid, $prepare, &$createdPage): CheckoutAttempt|SavedPurchase {
                $data = $this->orderData($orderPageUuid);

                if ($data !== null) {
                    return new SavedPurchase($data);
                }

                $checkoutAttempt = $prepare();
                $orderCreationContext = $checkoutAttempt->order();

                if ($orderCreationContext->uuid() !== $orderUuid) {
                    throw new OrderDataException();
                }

                $createdPage = $this->persistCreation(
                    orderCreationContext: $orderCreationContext,
                    checkoutAttempt: $checkoutAttempt,
                    createdAt: $checkoutAttempt->createdAt(),
                );

                return $checkoutAttempt;
            },
        );

        if ($createdPage === null) {
            return $attempt;
        }

        // A duplicate can reach Stripe while the creator delivers the hook outside the creation lock.
        $this->dispatchCreated($createdPage);
        $data = $this->requireStoredOrder($createdPage->id())->data;
        $checkoutAttemptData = OrderData::map($data['checkoutAttempt']);

        if ($data['checkoutStatus'] !== CheckoutStatus::Creating->value || $checkoutAttemptData['providerFailure'] !== null) {
            return new SavedPurchase($data);
        }

        return $attempt;
    }

    /** @return Pages<Page> */
    public function orders(?string $userUuid = null): Pages
    {
        try {
            $this->requireUuids();
            $pages = [];

            foreach ($this->container()?->drafts() ?? [] as $page) {
                if ($this->queryableOrderPage($page, $userUuid) !== null) {
                    $pages[] = $page;
                }
            }

            // Kirby's filter() retains the parent, which would allow lookups by relative slug.
            return new Pages($pages);
        } catch (OrderStorageException) {
            throw new OrderQueryException();
        }
    }

    /** @phpstan-impure Reads the current order inventory, which concurrent writers can change. */
    public function order(string $orderPageUuid): ?OrderPage
    {
        return $this->queryableOrderPage($this->findOrderPage($orderPageUuid));
    }

    /**
     * @return array<string, mixed>|null
     * @phpstan-impure Reads the current order inventory, which concurrent writers can change.
     */
    public function orderData(string $orderPageUuid): ?array
    {
        return $this->readOrder($orderPageUuid)?->data;
    }

    /**
     * Returns null for a missing or invalid order. Inventory failures still throw.
     *
     * @phpstan-impure Reads the current order inventory, which concurrent writers can change.
     */
    public function readOrder(string $orderPageUuid): ?StoredOrder
    {
        $orderPage = $this->findOrderPage($orderPageUuid);

        if ($orderPage === null) {
            return null;
        }

        try {
            return new StoredOrder($orderPage, $this->data($orderPage));
        } catch (OrderStorageException) {
            return null;
        }
    }

    private function findOrderPage(string $orderPageUuid): ?OrderPage
    {
        try {
            OrderData::uuid($orderPageUuid);
            $orderUuid = OrderData::text((new Uri($orderPageUuid))->host());
        } catch (Throwable) {
            return null;
        }

        try {
            $this->requireUuids();
            $page = $this->findDraft(OrderSchema::ORDERS_PAGE_ID . '/' . $orderUuid);

            return $page instanceof OrderPage ? $page : null;
        } catch (OrderStorageException) {
            throw new OrderQueryException();
        }
    }

    /** @return Pages<Page> */
    public function ordersFor(User $user): Pages
    {
        return $this->orders(userUuid: $this->userUuid($user));
    }

    public function orderFor(User $user, string $orderPageUuid): ?OrderPage
    {
        $userUuid = $this->userUuid($user);

        return $this->queryableOrderPage($this->findOrderPage($orderPageUuid), $userUuid);
    }

    /** Pending edits need the current draft by exact Page ID, even when the editor holds an older Page. */
    public function requireQueryableOrderPage(string $pageId): OrderPage
    {
        $this->requireUuids();

        return $this->queryableOrderPage($this->findDraft($pageId))
            ?? throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
    }

    /** Presentation needs draft identity. Operations use readOrder() for verified purchase data. */
    private function queryableOrderPage(?Page $page, ?string $userUuid = null): ?OrderPage
    {
        if ($page instanceof OrderPage === false || $page->intendedTemplate()->name() !== OrderSchema::ORDER_PAGE_TEMPLATE) {
            return null;
        }

        try {
            // Skip translations for other customers. Kirby reuses the cached default-language fields for matches.
            if ($userUuid !== null && $this->matchesStoredOwner($page, $userUuid) === false) {
                return null;
            }

            $fields = $this->canonicalFields($page);

            if (($fields['uuid'] ?? null) !== $page->uid()) {
                return null;
            }

            OrderData::pageUuid($fields['uuid']);

            $metadata = OrderData::map(Yaml::decode($fields['stripecheckout'] ?? ''));

            return $metadata === OrderSchema::METADATA ? $page : null;
        } catch (Throwable) {
            return null;
        }
    }

    private function matchesStoredOwner(OrderPage $orderPage, string $userUuid): bool
    {
        $fields = $orderPage->version('latest')->read('default');

        if (($fields['useruuid'] ?? null) !== $userUuid) {
            return false;
        }

        // Member attempts explicitly store a null guest reference. A missing key leaves ownership ambiguous.
        $checkoutAttempt = Yaml::decode($fields['checkoutattempt'] ?? '');

        return array_key_exists('guestReference', $checkoutAttempt) && $checkoutAttempt['guestReference'] === null;
    }

    private function userUuid(User $user): string
    {
        $userUuid = $user->uuid() ?? throw new OrderQueryException(PersistenceErrorCode::USER_UUID_UNAVAILABLE);

        return OrderData::uuid($userUuid->toString(), 'user');
    }

    public function requirePage(string $pageId): OrderPage
    {
        return $this->requireStoredOrder($pageId)->orderPage;
    }

    private function findDraft(string $pageId): ?Page
    {
        $drafts = $this->container()?->drafts();

        // Kirby's find() strips extensions and get() can fall back to lowercase.
        // The draft key must match the exact Page ID used by the write lock.
        return $drafts?->has($pageId) ? $drafts->get($pageId) : null;
    }

    public function requireStoredOrder(string $pageId): StoredOrder
    {
        $this->requireUuids();
        $page = $this->findDraft($pageId);

        if ($page instanceof OrderPage === false) {
            throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
        }

        return new StoredOrder($page, $this->data($page));
    }

    /** @return array<string, mixed> */
    public function data(Page $page): array
    {
        if ($page instanceof OrderPage === false || $page->isDraft() === false || $page->parent()?->id() !== OrderSchema::ORDERS_PAGE_ID) {
            throw new OrderStorageException(PersistenceErrorCode::MODEL_MISMATCH);
        }

        try {
            $fields = OrderData::map($this->canonicalFields($page));

            return OrderSerializer::decode($fields, $page->intendedTemplate()->name(), $page->slug());
        } catch (Throwable) {
            throw new OrderStorageException(PersistenceErrorCode::CONTENT_INVALID);
        }
    }

    /** @return array<string, string> */
    private function canonicalFields(OrderPage $orderPage): array
    {
        $latest = $orderPage->version('latest');

        // Kirby merges translated content into ordinary Page reads. It must not shadow protected Order facts.
        foreach ($this->kirby->languages() as $language) {
            if ($language->isDefault()) {
                continue;
            }

            foreach (array_keys($latest->read($language) ?? []) as $field) {
                if (OrderSchema::isReserved($field)) {
                    throw new OrderDataException();
                }
            }
        }

        return $latest->read('default') ?? throw new OrderDataException();
    }

    /**
     * @param Closure(array<string, mixed>): array<string, mixed> $reduce
     * @param list<LifecycleNotification>|Closure(array<string, mixed>, array<string, mixed>): list<LifecycleNotification> $notifications
     */
    public function update(string $orderPageUuid, Closure $reduce, array|Closure $notifications = [], ?string $triggerType = null, ?string $triggerId = null): OrderPage
    {
        return $this->updateStoredOrder($orderPageUuid, $reduce, $notifications, $triggerType, $triggerId)->orderPage;
    }

    /**
     * Even a no-op returns the Order read under lock, which may be newer than the caller's snapshot.
     * Notification callbacks receive the before and after states under the same lock.
     *
     * @param Closure(array<string, mixed>): array<string, mixed> $reduce
     * @param list<LifecycleNotification>|Closure(array<string, mixed>, array<string, mixed>): list<LifecycleNotification> $notifications
     */
    public function updateStoredOrder(string $orderPageUuid, Closure $reduce, array|Closure $notifications = [], ?string $triggerType = null, ?string $triggerId = null): StoredOrder
    {
        OrderData::uuid($orderPageUuid);
        $pageId = OrderSchema::ORDERS_PAGE_ID . '/' . (new Uri($orderPageUuid))->host();

        $deliveryIds = [];
        $updated = OrderWriteLock::run($this->kirby, $pageId, function () use ($pageId, $reduce, $notifications, $triggerType, $triggerId, &$deliveryIds): StoredOrder {
            // Reload after acquiring the lock: a writer may have committed while this request waited, changing which transitions are valid.
            $storedOrder = $this->requireStoredOrder($pageId);
            $before = $storedOrder->data;
            $candidate = $reduce($before);

            $updatedAt = OrderData::string($candidate['updatedAt'] ?? null);

            if ($updatedAt < $before['updatedAt']) {
                throw new OrderDataException();
            }

            // New observation timestamps need the write time during validation.
            // Compare canonical values afterward so absent fields and equivalent money representations remain no-ops.
            $writeTimestamp = max(OrderData::timestamp(new DateTimeImmutable()), $updatedAt);
            $candidate['updatedAt'] = $writeTimestamp;
            $after = OrderSerializer::normalize($candidate);
            // Exclude the provisional validation time from change detection while preserving the caller's explicit timestamp.
            $after['updatedAt'] = $updatedAt;

            $orderChanged = OrderData::sameOrderFacts($before, $after) === false;

            // Stripe Event and lifecycle delivery attempts have their own timestamps.
            // Recording them alone leaves the Order timestamp and page cache intact.
            if ($orderChanged) {
                $after['updatedAt'] = $writeTimestamp;
            }

            $this->validateTransition($before, $after);
            $transitionNotifications = $notifications instanceof Closure ? $notifications($before, $after) : $notifications;

            // An action-only notification still needs a delivery, even if no canonical payment fact changed.
            if ($transitionNotifications === [] && OrderData::normalize($before) === OrderData::normalize($after)) {
                return $storedOrder;
            }

            $orderPage = $storedOrder->orderPage;
            $content = $orderPage->version('latest')->read('default') ?? [];

            // Replace the whole canonical projection, including removed fields,
            // while preserving unrelated custom content from the latest record.
            foreach (array_keys($content) as $field) {
                if (OrderSchema::isReserved($field)) {
                    unset($content[$field]);
                }
            }

            if ($transitionNotifications !== []) {
                /** @var list<array<string, mixed>> $entries */
                $entries = $after['lifecycleDeliveries'] ?? [];
                $revision = HookDeliveryLedger::nextRevision($entries);
                $types = [];
                // Retries and pruning use the saved deadline. Only new deliveries need the current setting.
                $lifecycleDeliveryPayloadRetentionDays = (new ConfigurationResolver())->lifecycleDeliveryPayloadRetentionDays(
                    $this->kirby->options(),
                );

                foreach ($transitionNotifications as $lifecycleNotification) {
                    $type = $lifecycleNotification->type();

                    if (in_array($type, [LifecycleEventType::OrderCreated, LifecycleEventType::OrderDeleted], true) || isset($types[$type->value])) {
                        throw new OrderDataException();
                    }

                    $types[$type->value] = true;
                    $lifecycleEvent = HookDeliveryLedger::event(
                        data: $after,
                        customFields: $content,
                        type: $type,
                        revision: $revision,
                        triggerType: $triggerType,
                        triggerId: $triggerId,
                        nextAction: $lifecycleNotification->nextAction(),
                    );
                    $entries[] = HookDeliveryLedger::pending($lifecycleEvent, $lifecycleDeliveryPayloadRetentionDays);
                    $deliveryIds[] = $lifecycleEvent->deliveryId();
                }

                $after['lifecycleDeliveries'] = $entries;
                $after = OrderSerializer::normalize($after);
            }

            $this->persist($orderPage, [...$content, ...OrderSerializer::encodeNormalized($after)], 'default');

            // Kirby keeps the original model at its pre-write state.
            // Reload the draft to verify the persisted content.
            $updated = $this->requireStoredOrder($pageId);

            if (OrderData::normalize($updated->data) !== OrderData::normalize($after)) {
                throw new OrderStorageException(PersistenceErrorCode::VERIFY_FAILED);
            }

            // Canonical writes bypass ModelCommit and its cache invalidation.
            if ($orderChanged) {
                $this->kirby->cache('pages')->flush();
            }

            return $updated;
        });

        foreach ($deliveryIds as $deliveryId) {
            (new OrderHookDispatcher($this->kirby))->dispatch($orderPageUuid, $deliveryId);
        }

        // A listener can commit another transition after the lock is released.
        return $deliveryIds === [] ? $updated : $this->requireStoredOrder($pageId);
    }

    /** Counts expired payloads removed under the Order lock. Delivery records remain in the ledger. */
    public function pruneLifecycleDeliveryPayloads(string $orderPageUuid, DateTimeImmutable $now): int
    {
        $prunedDeliveryPayloads = 0;
        $this->update($orderPageUuid, static function (array $data) use ($now, &$prunedDeliveryPayloads): array {
            /** @var list<array<string, mixed>> $entries */
            $entries = $data['lifecycleDeliveries'] ?? [];

            if ($entries !== []) {
                $prunedEntries = HookDeliveryLedger::prunePayloads($entries, $now);

                // Count the protected transition itself; separate reads before and after this lock could observe concurrent ledger changes.
                foreach ($entries as $index => $entry) {
                    if ($entry['payloadPrunedAt'] === null && $prunedEntries[$index]['payloadPrunedAt'] !== null) {
                        $prunedDeliveryPayloads++;
                    }
                }

                $data['lifecycleDeliveries'] = $prunedEntries;
            }

            return $data;
        });

        return $prunedDeliveryPayloads;
    }

    /** Internal single-order primitive; no scan, route or automatic execution. */
    public function deleteEligible(string $orderPageUuid, RetentionPolicy $policy, DateTimeImmutable $now): bool
    {
        return $this->deleteWhenEligible(
            orderPageUuid: $orderPageUuid,
            isEligible: static fn(array $data): bool => $policy->isEligible($data, $now),
        );
    }

    /**
     * Explicit terminal unpaid deletion; ignores configured cleanup enablement and retention periods.
     * Returns false for an ineligible order; true means deletion committed even if its optional notification failed.
     */
    public function deleteManually(string $orderPageUuid, ?DateTimeImmutable $checkedAt = null): bool
    {
        $checkedAt ??= new DateTimeImmutable();

        return $this->deleteWhenEligible(
            orderPageUuid: $orderPageUuid,
            isEligible: static fn(array $data): bool => RetentionPolicy::isManuallyEligible($data, $checkedAt),
        );
    }

    /** @param Closure(array<string, mixed>): bool $isEligible Checked against current persisted facts under the lock. */
    private function deleteWhenEligible(string $orderPageUuid, Closure $isEligible): bool
    {
        OrderData::uuid($orderPageUuid);
        $pageId = OrderSchema::ORDERS_PAGE_ID . '/' . (new Uri($orderPageUuid))->host();
        $orderDeletion = OrderWriteLock::run($this->kirby, $pageId, function () use ($pageId, $isEligible): ?OrderDeletion {
            // An earlier cleanup candidate may since have been paid.
            // Eligibility must be checked again against the record protected by this lock.
            $storedOrder = $this->requireStoredOrder($pageId);
            $orderPage = $storedOrder->orderPage;
            $data = $storedOrder->data;

            if ($isEligible($data) === false) {
                return null;
            }

            $customFields = array_filter($orderPage->version('latest')->read('default') ?? [], static fn(string $field): bool => OrderSchema::isReserved($field) === false, ARRAY_FILTER_USE_KEY);
            /** @var list<array<string, mixed>> $entries */
            $entries = $data['lifecycleDeliveries'] ?? [];
            // The retention cutoff can predate an expiry observed during this same batch.
            $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp(new DateTimeImmutable()));
            $lifecycleEvent = HookDeliveryLedger::event($data, $customFields, LifecycleEventType::OrderDeleted, HookDeliveryLedger::nextRevision($entries));

            try {
                $this->kirby->impersonate('kirby', fn(): bool => $orderPage->deleteStoredOrder());
                $errorCode = PersistenceErrorCode::VERIFY_FAILED;
            } catch (Throwable) {
                // A native after-hook can throw even when the draft was successfully deleted.
                $errorCode = PersistenceErrorCode::WRITE_FAILED;
            }

            if ($this->findDraft($pageId) !== null) {
                throw new OrderStorageException($errorCode);
            }

            $this->kirby->cache('pages')->flush();

            return new OrderDeletion($orderPage, $lifecycleEvent);
        });

        if ($orderDeletion === null) {
            return false;
        }

        (new OrderHookDispatcher($this->kirby))->dispatchDeletion($orderDeletion);

        return true;
    }

    /** @param array<string, mixed> $fields */
    public function updateCustomFields(string $pageId, array $fields, ?string $languageCode): OrderPage
    {
        $fields = OrderCustomFieldsValidator::validate($fields);

        return OrderWriteLock::run($this->kirby, $pageId, function () use ($pageId, $fields, $languageCode): OrderPage {
            $orderPage = $this->requirePage($pageId);
            $languageCode ??= $this->kirby->languageCode() ?? 'default';
            $content = $orderPage->version('latest')->read($languageCode) ?? [];
            $this->persist($orderPage, [...$content, ...$fields], $languageCode);

            return $this->requirePage($pageId);
        });
    }

    /** @param array<string, mixed> $content */
    private function persist(OrderPage $orderPage, array $content, string $languageCode): void
    {
        try {
            $this->kirby->impersonate('kirby', fn(): OrderPage => $orderPage->persistOrderContent($content, $languageCode));
        } catch (Throwable) {
            throw new OrderStorageException(PersistenceErrorCode::WRITE_FAILED);
        }
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function validateTransition(array $before, array $after): void
    {
        /** @var list<array<string, mixed>> $previousDeliveries */
        $previousDeliveries = $before['lifecycleDeliveries'] ?? [];
        /** @var list<array<string, mixed>> $deliveries */
        $deliveries = $after['lifecycleDeliveries'] ?? [];
        HookDeliveryLedger::validateTransition($previousDeliveries, $deliveries);

        /** @var list<array<string, mixed>> $previousStripeEvents */
        $previousStripeEvents = $before['events'] ?? [];
        /** @var list<array<string, mixed>> $stripeEvents */
        $stripeEvents = $after['events'] ?? [];
        StripeEventLedger::validateTransition($previousStripeEvents, $stripeEvents);

        $immutableFields = ['uuid', 'title', 'orderNumber', 'stripeCheckout', 'userUuid', 'languageCode', 'currency', 'createdAt', 'checkoutExpiresAt', 'initiatingLineItems'];

        foreach ($immutableFields as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                throw new OrderDataException();
            }
        }

        $beforeAttempt = OrderData::map($before['checkoutAttempt']);
        $afterAttempt = OrderData::map($after['checkoutAttempt']);
        // Retry failure observations may change while the exact request, identity and deadlines remain fixed.
        unset($beforeAttempt['providerFailure'], $afterAttempt['providerFailure']);

        if ($beforeAttempt !== $afterAttempt) {
            throw new OrderDataException();
        }

        $writeOnceFields = ['stripeCheckoutSessionId', 'stripeShippingRateIds'];

        foreach ($writeOnceFields as $field) {
            if (
                array_key_exists($field, $before)
                && (
                    array_key_exists($field, $after) === false
                    || $after[$field] !== $before[$field]
                )
            ) {
                throw new OrderDataException();
            }
        }

        // These record the first observation; repeated evidence must not move their timestamps or erase the history of an earlier state.
        $observationFields = ['checkoutOpenedAt', 'creationUncertainAt', 'creationFailedAt', 'checkoutCompletedAt', 'checkoutExpiredAt', 'paidAt', 'paymentFailedAt'];

        foreach ($observationFields as $field) {
            if (isset($before[$field]) && ($after[$field] ?? null) !== $before[$field]) {
                throw new OrderDataException();
            }
        }

        $allowedCheckoutStatuses = match (CheckoutStatus::from(OrderData::string($before['checkoutStatus']))) {
            CheckoutStatus::Creating => ['creating', 'creation_uncertain', 'creation_failed', 'open', 'complete', 'expired'],
            CheckoutStatus::CreationUncertain => ['creation_uncertain', 'open', 'complete', 'expired'],
            CheckoutStatus::Open => ['open', 'complete', 'expired'],
            // A correlated provider Session can repair a locally closed creation attempt without replaying its POST.
            CheckoutStatus::CreationFailed => ['creation_failed', 'open', 'complete', 'expired'],
            default => [$before['checkoutStatus']],
        };

        if (in_array($after['checkoutStatus'], $allowedCheckoutStatuses, true) === false) {
            throw new OrderDataException();
        }

        if (in_array($before['paymentStatus'], ['paid', 'no_payment_required'], true) && $after['paymentStatus'] !== $before['paymentStatus']) {
            throw new OrderDataException();
        }

        // An authoritative paid observation can repair failure while the first failure timestamp remains immutable above.
        if ($before['paymentStatus'] === 'failed' && in_array($after['paymentStatus'], ['failed', 'paid'], true) === false) {
            throw new OrderDataException();
        }
    }

    private function requireUuids(): void
    {
        if (Uuids::enabled() === false) {
            throw new OrderStorageException(PersistenceErrorCode::UUID_UNAVAILABLE);
        }
    }
}
