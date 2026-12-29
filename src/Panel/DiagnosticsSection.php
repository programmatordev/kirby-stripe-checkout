<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\App;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticCheck;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticReport;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticStatus;
use ProgrammatorDev\StripeCheckout\Diagnostics\LocalDiagnostics;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/**
 * @internal Presents diagnostic reports through Kirby's native section components.
 *
 * @phpstan-type DiagnosticAction array{dialog: ?string, disabled: bool, icon: string, text: string, theme?: string, title: ?string}
 * @phpstan-type DiagnosticItemButton array{dialog?: string, endpoint?: string, icon: string, link?: string, rel?: string, successMessage?: string, target?: string, title: string, variant: string}
 * @phpstan-type DiagnosticItem array{buttons: list<DiagnosticItemButton>, id: string, image: array{back: string, color: string, icon: string}, info: string, text: string, theme: string}
 * @phpstan-type DiagnosticSectionData array{action: ?DiagnosticAction, headline: string, items: list<DiagnosticItem>, name: string}
 * @phpstan-type DiagnosticSummaryReport array{label: string, value: string, info: ?string, icon: string, theme: string}
 * @phpstan-type DiagnosticResponse array{summary: array{headline: string, reports: list<DiagnosticSummaryReport>}, sections: list<DiagnosticSectionData>}
 */
final class DiagnosticsSection
{
    private const STRIPE_API_KEYS_URL = 'https://dashboard.stripe.com/apikeys';
    private const STRIPE_WEBHOOKS_URL = 'https://dashboard.stripe.com/webhooks';

    private const DESTINATION_CHECKS = ['successDestination', 'cancelDestination', 'returnDestination'];

    private const CHECKOUT_SETUP_CHECKS = [
        ...self::DESTINATION_CHECKS,
        'configuration',
        'currency',
        'hubPage',
        'intl',
        'kirby',
        'orderIdentity',
        'orders',
        'php',
        'prices',
        'publishableKey',
        'secretKey',
        'siteUrl',
        'storageWriteAccess',
        'stripePhp',
        'taxCodes',
    ];

    private const SYSTEM_CHECKS = [
        'hubPage',
        'orderIdentity',
        'orders',
        'prices',
        'storageWriteAccess',
        'taxCodes',
        'webhookRoute',
    ];

    private const ENVIRONMENT_CHECKS = [
        'intl',
        'kirby',
        'php',
        'stripePhp',
    ];

    private const OPERATION_CHECKS = [
        'events',
        'housekeepingRun',
        'lifecycle',
        'lifecycleDeletion',
    ];

    /** @return array<string, mixed> */
    public static function definition(): array
    {
        return [
            // Kirby rebinds section callbacks, so resolve the active App when the endpoint executes.
            'toArray' => fn(): array => DiagnosticsSection::response(App::instance()),
        ];
    }

    /** @return DiagnosticResponse */
    public static function response(App $kirby): array
    {
        $localReport = (new LocalDiagnostics($kirby))->report();
        $runtimeFactory = new RuntimeFactory($kirby);
        $remoteReport = $runtimeFactory->diagnosticReportStore()->read();
        $isStripeServerConfigured = $runtimeFactory->hasStripeServerKey();
        $housekeepingAction = self::housekeepingAction($kirby, $runtimeFactory);
        $attentionItems = [];
        $groups = [
            'operations' => [],
            'system' => [],
            'environment' => [],
        ];

        foreach ($localReport->checks() as $diagnosticCheck) {
            $needsAttention = self::needsAttention($diagnosticCheck);

            if ($needsAttention === false && self::displayHealthyCheck($diagnosticCheck) === false) {
                continue;
            }

            $item = self::checkItem(
                kirby: $kirby,
                diagnosticCheck: $diagnosticCheck,
                isStripeServerConfigured: $isStripeServerConfigured,
                housekeepingDialog: $housekeepingAction['dialog'] ?? null,
            );

            if ($needsAttention) {
                $attentionItems[] = $item;

                continue;
            }

            $group = self::localGroup($diagnosticCheck);

            if ($group === 'operations' && $diagnosticCheck->code() === 'housekeepingRun') {
                array_unshift($groups[$group], $item);

                continue;
            }

            $groups[$group][] = $item;
        }

        $stripeItems = [self::remoteSummaryItem($kirby, $remoteReport)];

        if ($remoteReport !== null) {
            foreach ($remoteReport->checks() as $diagnosticCheck) {
                $item = self::checkItem(
                    kirby: $kirby,
                    diagnosticCheck: $diagnosticCheck,
                    isStripeServerConfigured: $isStripeServerConfigured,
                    idPrefix: 'remote-',
                );

                if (self::needsAttention($diagnosticCheck)) {
                    $attentionItems[] = $item;

                    continue;
                }

                $stripeItems[] = $item;
            }
        }

        $sections = [];

        if ($attentionItems !== []) {
            $sections[] = self::section('attention', $attentionItems);
        }

        $sections[] = self::section(
            name: 'stripe',
            items: $stripeItems,
            action: self::remoteDiagnosticsAction($kirby, $isStripeServerConfigured),
        );
        $sections[] = self::section(
            name: 'operations',
            items: $groups['operations'],
            action: $housekeepingAction,
        );
        $sections[] = self::section('system', $groups['system']);
        $sections[] = self::section('environment', $groups['environment']);

        return [
            'summary' => [
                'headline' => self::translate('diagnostics.summary.label'),
                'reports' => self::summaryReports($localReport, $remoteReport),
            ],
            'sections' => $sections,
        ];
    }

    /** @return DiagnosticItem */
    private static function checkItem(
        App $kirby,
        DiagnosticCheck $diagnosticCheck,
        bool $isStripeServerConfigured,
        string $idPrefix = '',
        ?string $housekeepingDialog = null,
    ): array {
        $context = $diagnosticCheck->context();

        foreach (['mode', 'configuredMode', 'providerMode'] as $contextKey) {
            if (isset($context[$contextKey])) {
                $context[$contextKey] = self::translate('credentialMode.' . $context[$contextKey]);
            }
        }

        if (isset($context['code'])) {
            $translation = I18n::translate(Catalogue::PREFIX . 'error.' . $context['code']);

            if (is_string($translation)) {
                $context['code'] = $translation;
            }
        }

        $item = self::item(
            kirby: $kirby,
            id: $idPrefix . $diagnosticCheck->code(),
            label: in_array($diagnosticCheck->code(), self::DESTINATION_CHECKS, true)
                ? self::translate('settings.' . $diagnosticCheck->code() . '.label')
                : self::translate('diagnostics.' . self::baseCheckCode($diagnosticCheck)),
            message: self::template('diagnostics.' . $diagnosticCheck->messageKey(), $context),
            diagnosticStatus: $diagnosticCheck->status(),
            buttons: self::checkButtons($kirby, $diagnosticCheck, $isStripeServerConfigured, $housekeepingDialog),
        );

        if ($diagnosticCheck->code() === 'housekeepingRun' && $diagnosticCheck->status() === DiagnosticStatus::Pass) {
            // Successful run rows are metadata, matching the latest Stripe check.
            $item['image']['icon'] = 'clock';
            $item['theme'] = 'info';
        }

        return $item;
    }

    /** @return DiagnosticAction|null */
    private static function housekeepingAction(App $kirby, RuntimeFactory $runtimeFactory): ?array
    {
        if (PluginPermissions::allows($kirby, 'housekeeping.run') === false) {
            return null;
        }

        $disabled = $runtimeFactory->hasValidHousekeepingBatchSize() === false;

        return [
            'dialog' => $disabled ? null : 'stripe-checkout/housekeeping/run',
            'disabled' => $disabled,
            'icon' => 'refresh',
            'text' => self::translate('housekeeping.actions.run'),
            'title' => $disabled ? self::translate('housekeeping.actions.runUnavailable') : null,
        ];
    }

    /**
     * @param list<DiagnosticItemButton> $buttons
     * @return DiagnosticItem
     */
    private static function item(
        App $kirby,
        string $id,
        string $label,
        string $message,
        DiagnosticStatus $diagnosticStatus,
        array $buttons = [],
    ): array {
        return [
            'buttons' => $buttons,
            'id' => $id,
            'image' => [
                'back' => 'light-dark(var(--theme-color-200), var(--theme-color-900))',
                'color' => 'var(--theme-color-icon)',
                'icon' => self::statusIcon($diagnosticStatus),
            ],
            'info' => $kirby->kirbytext($message, ['markdown' => ['inline' => true]]),
            'text' => $label,
            'theme' => self::itemTheme($diagnosticStatus),
        ];
    }

    private static function itemTheme(DiagnosticStatus $diagnosticStatus): string
    {
        return match ($diagnosticStatus) {
            DiagnosticStatus::Pass => 'passive',
            DiagnosticStatus::Fail => 'negative',
            DiagnosticStatus::Warning => 'notice',
            default => 'info',
        };
    }

    private static function localGroup(DiagnosticCheck $diagnosticCheck): string
    {
        return match (true) {
            in_array($diagnosticCheck->code(), self::SYSTEM_CHECKS, true) => 'system',
            in_array($diagnosticCheck->code(), self::ENVIRONMENT_CHECKS, true) => 'environment',
            default => 'operations',
        };
    }

    private static function displayHealthyCheck(DiagnosticCheck $diagnosticCheck): bool
    {
        if (in_array($diagnosticCheck->messageKey(), ['prices.empty', 'taxCodes.empty'], true)) {
            return false;
        }

        return in_array($diagnosticCheck->code(), [
            ...self::SYSTEM_CHECKS,
            ...self::ENVIRONMENT_CHECKS,
            ...self::OPERATION_CHECKS,
        ], true);
    }

    private static function needsAttention(DiagnosticCheck $diagnosticCheck): bool
    {
        return $diagnosticCheck->status() === DiagnosticStatus::Fail
            || $diagnosticCheck->status() === DiagnosticStatus::Warning;
    }

    /** @return DiagnosticAction */
    private static function remoteDiagnosticsAction(App $kirby, bool $isStripeServerConfigured): array
    {
        $disabled = $isStripeServerConfigured === false;

        return [
            'dialog' => $disabled ? null : 'stripe-checkout/diagnostics/run',
            'disabled' => $disabled,
            'icon' => 'refresh',
            'text' => self::translate('diagnostics.actions.runRemote'),
            'title' => $disabled ? self::translate('diagnostics.actions.runRemoteUnavailable') : null,
        ];
    }

    /** @return DiagnosticItem */
    private static function remoteSummaryItem(App $kirby, ?DiagnosticReport $remoteReport): array
    {
        $message = $remoteReport === null
            ? self::translate('diagnostics.remoteReport.never')
            : self::template('diagnostics.remoteReport.ready', [
                'checkedAt' => gmdate('Y-m-d H:i \U\T\C', $remoteReport->checkedAt()->getTimestamp()),
            ]);

        $item = self::item(
            kirby: $kirby,
            id: 'remote-summary',
            label: self::translate('diagnostics.remoteSummary'),
            message: $message,
            diagnosticStatus: DiagnosticStatus::Pass,
        );
        // This row is run metadata; individual Stripe checks carry health status.
        $item['image']['icon'] = 'clock';
        $item['theme'] = 'info';

        return $item;
    }

    /**
     * @param list<DiagnosticItem> $items
     * @param DiagnosticAction|null $action
     * @return DiagnosticSectionData
     */
    private static function section(string $name, array $items, ?array $action = null): array
    {
        return [
            'action' => $action,
            'headline' => self::translate('diagnostics.groups.' . $name),
            'items' => $items,
            'name' => $name,
        ];
    }

    /** @return list<DiagnosticSummaryReport> */
    private static function summaryReports(DiagnosticReport $localReport, ?DiagnosticReport $remoteReport): array
    {
        $setupChecks = self::checks($localReport, self::CHECKOUT_SETUP_CHECKS);
        $stripeChecks = [$remoteReport?->check('stripeAccount')];
        $webhookChecks = [
            $localReport->check('webhookRoute'),
            $localReport->check('webhookSecret'),
            $remoteReport?->check('stripeWebhook'),
        ];
        $operationChecks = self::checks($localReport, self::OPERATION_CHECKS);

        return [
            self::summaryReport(
                label: self::translate('diagnostics.summary.setup'),
                diagnosticStatus: self::combinedStatus($setupChecks),
                issueCount: self::issueCount($setupChecks),
            ),
            self::summaryReport(
                label: self::translate('diagnostics.summary.stripeAccount'),
                diagnosticStatus: self::combinedStatus($stripeChecks),
            ),
            self::summaryReport(
                label: self::translate('diagnostics.summary.webhooks'),
                diagnosticStatus: self::combinedStatus($webhookChecks),
                issueCount: self::issueCount($webhookChecks),
            ),
            self::summaryReport(
                label: self::translate('diagnostics.summary.operations'),
                diagnosticStatus: self::combinedStatus($operationChecks),
                issueCount: self::issueCount($operationChecks),
            ),
        ];
    }

    // Independent configuration failures have distinct row IDs but share one label and summary category.
    private static function baseCheckCode(DiagnosticCheck $diagnosticCheck): string
    {
        return explode('.', $diagnosticCheck->code(), 2)[0];
    }

    /**
     * @param list<string> $codes
     * @return list<DiagnosticCheck>
     */
    private static function checks(DiagnosticReport $diagnosticReport, array $codes): array
    {
        return array_values(array_filter(
            $diagnosticReport->checks(),
            static fn(DiagnosticCheck $diagnosticCheck): bool => in_array(self::baseCheckCode($diagnosticCheck), $codes, true),
        ));
    }

    /** @param list<DiagnosticCheck|null> $checks */
    private static function combinedStatus(array $checks): DiagnosticStatus
    {
        $diagnosticStatuses = array_map(
            static fn(?DiagnosticCheck $diagnosticCheck): DiagnosticStatus => $diagnosticCheck?->status() ?? DiagnosticStatus::NotVerifiable,
            $checks,
        );

        return match (true) {
            in_array(DiagnosticStatus::Fail, $diagnosticStatuses, true) => DiagnosticStatus::Fail,
            in_array(DiagnosticStatus::Warning, $diagnosticStatuses, true) => DiagnosticStatus::Warning,
            in_array(DiagnosticStatus::NotVerifiable, $diagnosticStatuses, true) => DiagnosticStatus::NotVerifiable,
            default => DiagnosticStatus::Pass,
        };
    }

    private static function issueLabel(int $issueCount): string
    {
        return self::template(
            $issueCount === 1
                ? 'diagnostics.summary.issue.one'
                : 'diagnostics.summary.issue.many',
            ['count' => (string) $issueCount],
        );
    }

    /** @param list<DiagnosticCheck|null> $checks */
    private static function issueCount(array $checks): int
    {
        return count(array_filter(
            $checks,
            static fn(?DiagnosticCheck $diagnosticCheck): bool => $diagnosticCheck?->status() === DiagnosticStatus::Fail
                || $diagnosticCheck?->status() === DiagnosticStatus::Warning,
        ));
    }

    /** @return DiagnosticSummaryReport */
    private static function summaryReport(
        string $label,
        DiagnosticStatus $diagnosticStatus,
        int $issueCount = 0,
    ): array {
        $statusLabel = self::summaryValue($diagnosticStatus);

        if ($issueCount > 0) {
            $statusLabel .= ' (' . self::issueLabel($issueCount) . ')';
        }

        return [
            'label' => $statusLabel,
            'value' => $label,
            'info' => null,
            'icon' => self::statusIcon($diagnosticStatus),
            'theme' => self::statusTheme($diagnosticStatus),
        ];
    }

    private static function summaryValue(DiagnosticStatus $diagnosticStatus): string
    {
        return match ($diagnosticStatus) {
            DiagnosticStatus::Pass => self::translate('diagnostics.summary.ready'),
            DiagnosticStatus::Fail => self::translate('diagnostics.summary.failed'),
            DiagnosticStatus::Warning => self::translate('diagnostics.summary.needsAttention'),
            DiagnosticStatus::NotVerifiable => self::translate('diagnostics.summary.notChecked'),
        };
    }

    /** @param array<string, string> $values */
    private static function template(string $suffix, array $values): string
    {
        return I18n::template(Catalogue::PREFIX . $suffix, $values);
    }

    private static function translate(string $suffix): string
    {
        $translation = I18n::translate(Catalogue::PREFIX . $suffix);

        return is_string($translation) ? $translation : $suffix;
    }

    private static function statusIcon(DiagnosticStatus $diagnosticStatus): string
    {
        return match ($diagnosticStatus) {
            DiagnosticStatus::Pass => 'check',
            DiagnosticStatus::Fail => 'alert',
            DiagnosticStatus::Warning => 'alert',
            default => 'question',
        };
    }

    private static function statusTheme(DiagnosticStatus $diagnosticStatus): string
    {
        return match ($diagnosticStatus) {
            DiagnosticStatus::Pass => 'positive',
            DiagnosticStatus::Fail => 'negative',
            DiagnosticStatus::Warning => 'notice',
            default => 'info',
        };
    }

    /** @return list<DiagnosticItemButton> */
    private static function checkButtons(
        App $kirby,
        DiagnosticCheck $diagnosticCheck,
        bool $isStripeServerConfigured,
        ?string $housekeepingDialog,
    ): array {
        if (self::needsAttention($diagnosticCheck) === false) {
            return [];
        }

        return match (true) {
            $diagnosticCheck->code() === 'currency',
            in_array($diagnosticCheck->messageKey(), ['destination.missing', 'destination.invalid', 'destination.fallback'], true) => self::settingsButton($kirby),
            $diagnosticCheck->messageKey() === 'credential.invalidPublishableKey',
            in_array($diagnosticCheck->code(), ['publishableKey', 'secretKey'], true)
                && $diagnosticCheck->messageKey() === 'credential.missing' => self::stripeApiKeysButton(),
            $diagnosticCheck->code() === 'webhookSecret'
                && $diagnosticCheck->messageKey() === 'credential.missing' => self::stripeWebhooksButton(),
            $diagnosticCheck->code() === 'stripeAccount'
                && in_array($diagnosticCheck->messageKey(), ['stripeAccount.modeMismatch', 'remote.authenticationFailed'], true) => self::stripeApiKeysButton(),
            $diagnosticCheck->code() === 'stripeWebhook'
                && in_array($diagnosticCheck->messageKey(), ['stripeWebhook.missing', 'stripeWebhook.incomplete', 'stripeWebhook.duplicate'], true) => self::stripeWebhooksButton(),
            $diagnosticCheck->code() === 'events'
                && $diagnosticCheck->messageKey() === 'events.failed' => self::ordersButton($kirby, OrderAttentionFilter::FailedEvents),
            $diagnosticCheck->code() === 'housekeepingRun' && $housekeepingDialog !== null => [[
                'dialog' => $housekeepingDialog,
                'icon' => 'refresh',
                'title' => self::translate('housekeeping.actions.run'),
                'variant' => 'filled',
            ]],
            $diagnosticCheck->code() === 'lifecycle'
                && $diagnosticCheck->messageKey() === 'lifecycle.failed' => self::ordersButton($kirby, OrderAttentionFilter::FailedHooks),
            $diagnosticCheck->code() === 'prices' => self::catalogueRefreshButton(
                kirby: $kirby,
                isStripeServerConfigured: $isStripeServerConfigured,
                permission: 'prices.read',
                endpoint: 'stripe-checkout/diagnostics/prices/refresh',
                label: 'prices.refresh',
                successMessage: 'prices.refreshSuccess',
            ),
            $diagnosticCheck->code() === 'taxCodes' => self::catalogueRefreshButton(
                kirby: $kirby,
                isStripeServerConfigured: $isStripeServerConfigured,
                permission: 'taxCodes.read',
                endpoint: 'stripe-checkout/diagnostics/tax-codes/refresh',
                label: 'taxCodes.refresh',
                successMessage: 'taxCodes.refreshSuccess',
            ),
            default => [],
        };
    }

    /** @return list<DiagnosticItemButton> */
    private static function catalogueRefreshButton(
        App $kirby,
        bool $isStripeServerConfigured,
        string $permission,
        string $endpoint,
        string $label,
        string $successMessage,
    ): array {
        if (
            PluginPermissions::allows($kirby, $permission) === false
            || $isStripeServerConfigured === false
        ) {
            return [];
        }

        return [[
            'endpoint' => $endpoint,
            'icon' => 'refresh',
            'successMessage' => self::translate($successMessage),
            'title' => self::translate($label),
            'variant' => 'filled',
        ]];
    }

    /** @return list<DiagnosticItemButton> */
    private static function ordersButton(App $kirby, OrderAttentionFilter $attentionFilter): array
    {
        if (PluginPermissions::allows($kirby, 'orders.read') === false) {
            return [];
        }

        return [[
            'icon' => 'cart',
            'link' => $kirby->panel()->url('stripe-checkout', ['query' => [
                'tab' => 'orders',
                'attention' => $attentionFilter->value,
            ]]),
            'title' => self::translate('diagnostics.actions.viewAffectedOrders'),
            'variant' => 'filled',
        ]];
    }

    /** @return list<DiagnosticItemButton> */
    private static function stripeApiKeysButton(): array
    {
        return self::stripeDashboardButton(
            link: self::STRIPE_API_KEYS_URL,
            title: self::translate('diagnostics.actions.openStripeApiKeys'),
        );
    }

    /** @return list<DiagnosticItemButton> */
    private static function stripeWebhooksButton(): array
    {
        return self::stripeDashboardButton(
            link: self::STRIPE_WEBHOOKS_URL,
            title: self::translate('diagnostics.actions.openStripeWebhooks'),
        );
    }

    /** @return list<DiagnosticItemButton> */
    private static function stripeDashboardButton(string $link, string $title): array
    {
        return [[
            'icon' => 'open',
            'link' => $link,
            'rel' => 'noopener noreferrer',
            'target' => '_blank',
            'title' => $title,
            'variant' => 'filled',
        ]];
    }

    /** @return list<DiagnosticItemButton> */
    private static function settingsButton(App $kirby): array
    {
        if (PluginPermissions::allows($kirby, 'settings.read') === false) {
            return [];
        }

        return [[
            'icon' => 'settings',
            'link' => $kirby->panel()->url('stripe-checkout', ['query' => ['tab' => 'settings']]),
            'title' => self::translate('diagnostics.actions.openSettings'),
            'variant' => 'filled',
        ]];
    }
}
