<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Exception\Exception as KirbyException;
use Kirby\Exception\PermissionException;
use Kirby\Panel\Ui\Button\ViewButton;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use ProgrammatorDev\StripeCheckout\Translation\LocaleResolver;

/**
 * Exposes the protected Stripe Checkout Page through a permission-aware Panel area.
 *
 * @internal
 */
final class StripeCheckoutArea
{
    private const HTTP_BAD_REQUEST = 400;
    private const HTTP_CONFLICT = 409;

    /** @return array<string, mixed> */
    public static function definition(App $kirby): array
    {
        return [
            'label' => Catalogue::translatePanel('area.label'),
            'icon' => 'credit-card',
            // Kirby collects named buttons from every area, but renders this one only where a blueprint references it.
            'buttons' => [
                'page.stripeCheckoutOrderDelete' => static fn(?string $orderId = null, bool $isManuallyDeletable = false): ?ViewButton => self::deleteOrderButton(
                    kirby: $kirby,
                    orderId: $orderId,
                    isManuallyDeletable: $isManuallyDeletable,
                ),
                'page.stripeCheckoutOrderRetryLifecycleDelivery' => static fn(?string $orderId = null, bool $hasRetryableLifecycleDelivery = false): ?ViewButton => self::retryLifecycleDeliveryButton(
                    kirby: $kirby,
                    orderId: $orderId,
                    hasRetryableLifecycleDelivery: $hasRetryableLifecycleDelivery,
                ),
                'page.stripeCheckoutOrderSync' => static fn(?string $orderId = null, ?string $stripeCheckoutSessionId = null): ?ViewButton => self::syncOrderButton(
                    kirby: $kirby,
                    orderId: $orderId,
                    stripeCheckoutSessionId: $stripeCheckoutSessionId,
                ),
                'page.stripeCheckoutOrderOpenInStripe' => static fn(?string $stripeDashboardUrl = null): ?ViewButton => self::openInStripeButton($stripeDashboardUrl),
            ],
            'dialogs' => [
                'diagnostics.run' => [
                    'pattern' => 'stripe-checkout/diagnostics/run',
                    'load' => function () use ($kirby): array {
                        return StripeCheckoutArea::remoteDiagnosticsDialog($kirby);
                    },
                    'submit' => function () use ($kirby): array {
                        return StripeCheckoutArea::submitRemoteDiagnosticsDialog($kirby);
                    },
                ],
                'housekeeping.run' => [
                    'pattern' => 'stripe-checkout/housekeeping/run',
                    'load' => function () use ($kirby): array {
                        return StripeCheckoutArea::housekeepingDialog($kirby);
                    },
                    'submit' => function () use ($kirby): array {
                        return StripeCheckoutArea::submitHousekeepingDialog($kirby);
                    },
                ],
                'order.delete' => [
                    'pattern' => 'stripe-checkout/orders/(:any)/delete',
                    'load' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::deleteOrderDialog($kirby, $orderId);
                    },
                    'submit' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::submitOrderDeletionDialog($kirby, $orderId);
                    },
                ],
                'order.sync' => [
                    'pattern' => 'stripe-checkout/orders/(:any)/sync',
                    'load' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::syncOrderDialog($kirby, $orderId);
                    },
                    'submit' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::submitOrderSyncDialog($kirby, $orderId);
                    },
                ],
                'order.delivery.retry' => [
                    'pattern' => 'stripe-checkout/orders/(:any)/deliveries/retry',
                    'load' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::retryLifecycleDeliveryDialog($kirby, $orderId);
                    },
                    'submit' => function (string $orderId) use ($kirby): array {
                        return StripeCheckoutArea::submitLifecycleDeliveryRetryDialog($kirby, $orderId);
                    },
                ],
            ],
            'menu' => static fn(): bool => self::canRead($kirby),
            'requests' => OperationalRequests::definition($kirby),
            'views' => [
                [
                    'pattern' => 'stripe-checkout',
                    'action' => function () use ($kirby): array {
                        return StripeCheckoutArea::view($kirby);
                    },
                ],
                [
                    'pattern' => OrderViewController::PATH . '(:any)',
                    'action' => OrderViewController::class,
                ],
            ],
        ];
    }

    // Kirby rebinds area route closures to its Route object.
    // Public route handlers keep the actual work independent from that closure scope.
    /** @return array<string, mixed> */
    public static function view(App $kirby): array
    {
        // Kirby can show a custom panel.menu entry without calling the area's menu callback.
        self::requireRead($kirby);

        try {
            $stripeCheckoutPage = (new StripeCheckoutPageStore($kirby))->initialize();
        } catch (ConfigurationException $error) {
            return self::errorView($error);
        }

        /** @var array<string, mixed> $view */
        $view = (new StripeCheckoutViewController($stripeCheckoutPage))->load()->render();

        return $view;
    }

    /** @return array<string, mixed> */
    private static function errorView(ConfigurationException $error): array
    {
        return [
            'component' => 'k-error-view',
            'title' => Catalogue::translatePanel('area.label'),
            'props' => [
                'error' => self::failureMessage($error),
                'layout' => 'inside',
            ],
        ];
    }

    private static function canRead(App $kirby): bool
    {
        return PluginPermissions::allows($kirby, 'settings.read')
            || PluginPermissions::allows($kirby, 'orders.read')
            || PluginPermissions::allows($kirby, 'diagnostics.read');
    }

    private static function openInStripeButton(?string $stripeDashboardUrl): ?ViewButton
    {
        if ($stripeDashboardUrl === null) {
            return null;
        }

        return new ViewButton(
            icon: 'open',
            link: $stripeDashboardUrl,
            target: '_blank',
            text: 'programmatordev.stripe-checkout.orders.actions.openInStripe',
            rel: 'noopener noreferrer',
        );
    }

    private static function deleteOrderButton(App $kirby, ?string $orderId, bool $isManuallyDeletable): ?ViewButton
    {
        if ($orderId === null || $isManuallyDeletable === false) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'orders.read') === false) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'orders.delete') === false) {
            return null;
        }

        // This validated Order value controls presentation only.
        // The dialog reloads the Order and the operation rechecks eligibility under its write lock.
        return new ViewButton(
            dialog: 'stripe-checkout/orders/' . rawurlencode($orderId) . '/delete',
            icon: 'trash',
            text: 'programmatordev.stripe-checkout.orders.actions.delete',
            theme: 'negative',
        );
    }

    private static function syncOrderButton(App $kirby, ?string $orderId, ?string $stripeCheckoutSessionId): ?ViewButton
    {
        if ($orderId === null) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'orders.read') === false) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'orders.reconcile') === false) {
            return null;
        }

        // This validated Order value controls presentation only.
        // The operational request reloads the Order and rechecks eligibility on submit.
        $unavailableReason = self::syncUnavailableReason($kirby, $stripeCheckoutSessionId !== null);

        return new ViewButton(
            dialog: $unavailableReason === null ? 'stripe-checkout/orders/' . rawurlencode($orderId) . '/sync' : null,
            disabled: $unavailableReason !== null,
            icon: 'refresh',
            text: 'programmatordev.stripe-checkout.orders.actions.sync',
            title: $unavailableReason === null ? null : Catalogue::PREFIX . $unavailableReason,
        );
    }

    private static function syncUnavailableReason(App $kirby, bool $hasStripeCheckoutSession): ?string
    {
        return match (true) {
            $hasStripeCheckoutSession === false => 'orders.actions.syncUnavailable',
            (new RuntimeFactory($kirby))->hasStripeServerKey() === false => 'orders.actions.syncServerUnavailable',
            default => null,
        };
    }

    private static function retryLifecycleDeliveryButton(App $kirby, ?string $orderId, bool $hasRetryableLifecycleDelivery): ?ViewButton
    {
        if ($orderId === null || $hasRetryableLifecycleDelivery === false) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'orders.read') === false) {
            return null;
        }

        if (PluginPermissions::allows($kirby, 'lifecycle.retry') === false) {
            return null;
        }

        // This validated Order value controls presentation only.
        // The dialog reloads the Order and the operation rechecks eligibility under its write lock.
        return new ViewButton(
            dialog: 'stripe-checkout/orders/' . rawurlencode($orderId) . '/deliveries/retry',
            icon: 'refresh',
            text: 'programmatordev.stripe-checkout.orders.actions.retryLifecycleDelivery',
            theme: 'notice',
        );
    }

    /** @return array<string, mixed> */
    public static function remoteDiagnosticsDialog(App $kirby): array
    {
        PluginPermissions::require($kirby, 'diagnostics.read');

        if ((new RuntimeFactory($kirby))->hasStripeServerKey() === false) {
            throw new KirbyException(
                message: Catalogue::translatePanel('diagnostics.actions.runRemoteUnavailable'),
                httpCode: self::HTTP_CONFLICT,
            );
        }

        return [
            'component' => 'k-text-dialog',
            'props' => [
                'size' => 'medium',
                'text' => Catalogue::translatePanel('diagnostics.actions.runRemoteConfirm'),
                'submitButton' => [
                    'icon' => 'refresh',
                    'text' => Catalogue::translatePanel('diagnostics.actions.runRemote'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function submitRemoteDiagnosticsDialog(App $kirby): array
    {
        // The operational boundary owns permissions and the Stripe reads.
        $response = OperationalRequests::runDiagnostics($kirby);

        if ($response['status'] === 'success') {
            return [
                'message' => Catalogue::translatePanel('diagnostics.actions.runRemoteSucceeded'),
            ];
        }

        throw new KirbyException(
            message: Catalogue::translatePanel('diagnostics.actions.runRemoteFailed'),
            httpCode: $response['code'],
        );
    }

    /** @return array<string, mixed> */
    public static function housekeepingDialog(App $kirby): array
    {
        PluginPermissions::require($kirby, 'diagnostics.read');
        PluginPermissions::require($kirby, 'housekeeping.run');

        if ((new RuntimeFactory($kirby))->hasValidHousekeepingBatchSize() === false) {
            throw new KirbyException(
                message: Catalogue::translatePanel('housekeeping.actions.runUnavailable'),
                httpCode: self::HTTP_CONFLICT,
            );
        }

        return [
            'component' => 'k-text-dialog',
            'props' => [
                'size' => 'medium',
                'text' => Catalogue::translatePanel('housekeeping.actions.runConfirm'),
                'submitButton' => [
                    'icon' => 'refresh',
                    'text' => Catalogue::translatePanel('housekeeping.actions.run'),
                ],
                'theme' => 'notice',
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function submitHousekeepingDialog(App $kirby): array
    {
        // Kirby routes dialog submissions independently of the confirmation screen.
        PluginPermissions::require($kirby, 'diagnostics.read');
        $response = OperationalRequests::runHousekeeping($kirby);

        if ($response['status'] === 'success') {
            return [
                'message' => Catalogue::translatePanel('housekeeping.actions.runSucceeded'),
            ];
        }

        if ($response['status'] === 'partial_failure') {
            return [
                'message' => Catalogue::translatePanel(($response['error']['code'] ?? null) === HousekeepingErrorCode::SETTINGS_UNAVAILABLE
                    ? 'housekeeping.actions.settingsUnavailable'
                    : 'housekeeping.actions.runPartialFailure'),
            ];
        }

        $error = $response['error'];

        throw new KirbyException(
            message: Catalogue::translatePanel($error !== null && $error['code'] === HousekeepingErrorCode::LOCKED
                ? 'housekeeping.actions.runLocked'
                : 'housekeeping.actions.runFailed'),
            httpCode: $response['code'],
        );
    }

    /** @return array<string, mixed> */
    public static function syncOrderDialog(App $kirby, string $orderId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'orders.reconcile');

        $unavailableReason = self::syncUnavailableReason($kirby, self::hasStripeCheckoutSession($kirby, $orderId));

        if ($unavailableReason !== null) {
            throw new KirbyException(
                message: Catalogue::translatePanel($unavailableReason),
                httpCode: self::HTTP_CONFLICT,
            );
        }

        return [
            'component' => 'k-text-dialog',
            'props' => [
                'size' => 'medium',
                'text' => Catalogue::translatePanel('orders.actions.syncConfirm'),
                'submitButton' => [
                    'icon' => 'refresh',
                    'text' => Catalogue::translatePanel('orders.actions.sync'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function submitOrderSyncDialog(App $kirby, string $orderId): array
    {
        // Keep reconciliation in its existing operational owner.
        // This adapter only maps the shared response envelope to Kirby's native dialog result.
        $response = OperationalRequests::syncOrder($kirby, $orderId);

        if ($response['status'] === 'success') {
            $message = ($response['result']['outcome'] ?? null) === 'updated'
                ? Catalogue::translatePanel('orders.actions.syncUpdated')
                : Catalogue::translatePanel('orders.actions.syncUnchanged');

            return [
                'message' => $message,
            ];
        }

        $retryable = $response['error']['retryable'] ?? false;

        throw new KirbyException(
            message: Catalogue::translatePanel($retryable
                ? 'orders.actions.syncRetryableFailure'
                : 'orders.actions.syncFailure'),
            httpCode: $response['code'],
        );
    }

    /** @return array<string, mixed> */
    public static function deleteOrderDialog(App $kirby, string $orderId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'orders.delete');

        if (self::isOrderManuallyDeletable($kirby, $orderId) === false) {
            throw new KirbyException(
                message: Catalogue::translatePanel('orders.actions.deleteUnavailable'),
                httpCode: self::HTTP_CONFLICT,
            );
        }

        return [
            'component' => 'k-remove-dialog',
            'props' => [
                'text' => Catalogue::translatePanel('orders.actions.deleteConfirm'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function submitOrderDeletionDialog(App $kirby, string $orderId): array
    {
        // Keep eligibility and deletion in the existing locked operation.
        // This adapter only maps its shared response envelope to Kirby's native dialog result.
        $response = OperationalRequests::deleteOrder($kirby, $orderId);

        if ($response['status'] === 'success') {
            return [
                'event' => 'page.delete',
                'message' => Catalogue::translatePanel('orders.actions.deleteSucceeded'),
                'redirect' => StripeCheckoutViewController::url('orders'),
            ];
        }

        $retryable = $response['error']['retryable'] ?? false;

        throw new KirbyException(
            message: Catalogue::translatePanel($retryable
                ? 'orders.actions.deleteRetryableFailure'
                : 'orders.actions.deleteUnavailable'),
            httpCode: $response['code'],
        );
    }

    /** @return array<string, mixed> */
    public static function retryLifecycleDeliveryDialog(App $kirby, string $orderId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'lifecycle.retry');
        $items = self::retryableLifecycleDeliveryItems($kirby, $orderId);

        if ($items === []) {
            throw new KirbyException(
                message: Catalogue::translatePanel('orders.actions.retryLifecycleDeliveryUnavailable'),
                httpCode: self::HTTP_CONFLICT,
            );
        }

        return [
            'component' => 'k-model-picker-dialog',
            'props' => [
                'hasSearch' => false,
                'help' => Catalogue::translatePanel('orders.actions.retryLifecycleDeliveryConfirm'),
                'items' => $items,
                'multiple' => false,
                'size' => 'large',
                'submitButton' => [
                    'icon' => 'refresh',
                    'text' => Catalogue::translatePanel('orders.actions.retryLifecycleDelivery'),
                ],
                'theme' => 'notice',
                'value' => count($items) === 1 ? [$items[0]['id']] : [],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function submitLifecycleDeliveryRetryDialog(App $kirby, string $orderId): array
    {
        // Kirby submits an ID list even in single-selection mode and allows an empty selection.
        $ids = $kirby->request()->get('ids');

        if (is_array($ids) === false || count($ids) !== 1 || is_string($ids[0] ?? null) === false) {
            throw new KirbyException(
                message: Catalogue::translatePanel('orders.actions.retryLifecycleDeliverySelect'),
                httpCode: self::HTTP_BAD_REQUEST,
            );
        }

        $response = OperationalRequests::retryFailedDelivery($kirby, $orderId, $ids[0]);

        if ($response['status'] === 'success') {
            return [
                'message' => Catalogue::translatePanel('orders.actions.retryLifecycleDeliverySucceeded'),
            ];
        }

        $retryable = $response['error']['retryable'] ?? false;

        throw new KirbyException(
            message: Catalogue::translatePanel($retryable
                ? 'orders.actions.retryLifecycleDeliveryRetryableFailure'
                : 'orders.actions.retryLifecycleDeliveryFailure'),
            httpCode: $response['code'],
        );
    }

    /** @return list<array{id: string, text: string, info: string}> */
    private static function retryableLifecycleDeliveryItems(App $kirby, string $orderId): array
    {
        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
            $orderPageStore = new OrderPageStore($kirby);
            $data = $orderPageStore->orderData($orderPageUuid);

            if ($data === null) {
                return [];
            }
        } catch (OrderDataException|OrderQueryException) {
            return [];
        }

        /** @var list<array<string, mixed>> $lifecycleDeliveries */
        $lifecycleDeliveries = $data['lifecycleDeliveries'];
        $attemptedAt = new DateTimeImmutable();
        $panelLocale = (new LocaleResolver($kirby))->panel();
        $items = [];

        foreach ($lifecycleDeliveries as $lifecycleDelivery) {
            if (HookDeliveryLedger::isFailedRetryEligible($lifecycleDelivery, $attemptedAt) === false) {
                continue;
            }

            /** @var array{deliveryId: string, type: string} $event */
            $event = $lifecycleDelivery['event'];
            $lastAttemptAt = OrderData::date($lifecycleDelivery['lastAttemptAt']);
            $items[] = [
                'id' => $event['deliveryId'],
                'text' => $event['type'] . ' (' . PanelDateFormatter::format($lastAttemptAt, $panelLocale) . ')',
                'info' => $event['deliveryId'],
            ];
        }

        return $items;
    }

    private static function hasStripeCheckoutSession(App $kirby, string $orderId): bool
    {
        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
            $orderPageStore = new OrderPageStore($kirby);
            $data = $orderPageStore->orderData($orderPageUuid);

            return isset($data['stripeCheckoutSessionId']);
        } catch (OrderDataException|OrderQueryException) {
            return false;
        }
    }

    private static function isOrderManuallyDeletable(App $kirby, string $orderId): bool
    {
        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
            $orderPageStore = new OrderPageStore($kirby);
            $data = $orderPageStore->orderData($orderPageUuid);

            if ($data === null) {
                return false;
            }

            return RetentionPolicy::isManuallyEligible(
                data: $data,
                now: new DateTimeImmutable(),
            );
        } catch (OrderDataException|OrderQueryException) {
            // Never expose a destructive confirmation when the current Order cannot be safely revalidated.
            return false;
        }
    }

    private static function requireRead(App $kirby): void
    {
        if (self::canRead($kirby) === false) {
            throw new PermissionException('No access');
        }
    }

    private static function failureMessage(ConfigurationException $error): string
    {
        $message = Catalogue::translatePanel('error.' . $error->errorCode());

        return $error->path() === null ? $message : $message . ' (' . $error->path() . ')';
    }
}
