<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Uuid\Uuid;
use Kirby\Uuid\Uuids;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutDestinationResolver;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\Exception\HousekeepingException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderHookDispatcher;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\WebhookRoutes;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderUuidValidator;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use Stripe\Stripe;

/**
 * Reports only local, non-sensitive integration facts without Stripe traffic.
 *
 * @internal
 */
final class LocalDiagnostics
{
    private readonly DateTimeImmutable $checkedAt;

    public function __construct(
        private readonly App $kirby,
        ?DateTimeImmutable $checkedAt = null,
    ) {
        $this->checkedAt = $checkedAt ?? new DateTimeImmutable();
    }

    public function report(): DiagnosticReport
    {
        $checks = [
            // Composer and Kirby enforce compatibility. Report the versions in use by this request.
            $this->dependency('php', PHP_VERSION),
            $this->dependency('kirby', App::version()),
            $this->dependency('stripePhp', defined(Stripe::class . '::VERSION') ? Stripe::VERSION : null),
            $this->dependency('intl', extension_loaded('intl') ? INTL_ICU_VERSION : null),
            $this->orderIdentity(),
            $this->webhookRoute(),
            $this->storageWriteAccess(),
        ];

        $checks = [...$checks, ...$this->configurationChecks(), ...$this->orderChecks()];

        if ((new OrderHookDispatcher($this->kirby))->hasFailedDeletionDelivery()) {
            $checks[] = $this->check('lifecycleDeletion', DiagnosticStatus::Warning, 'lifecycleDeletion.failed');
        }

        $checks[] = $this->housekeepingRun();

        return new DiagnosticReport($this->checkedAt, $checks);
    }

    /** @return list<DiagnosticCheck> */
    private function configurationChecks(): array
    {
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $configurationResolver = new ConfigurationResolver(languageCode: $this->kirby->languageCode());

        $options = $this->kirby->options();
        $errors = [];
        $settings = null;

        // Report the Page separately so an invalid PHP override cannot make a readable Page look corrupt.
        try {
            $pageSettings = (new StripeCheckoutPageStore($this->kirby))->settings();
            $hubPage = $pageSettings === null
                ? $this->check('hubPage', DiagnosticStatus::Warning, 'hubPage.missing', affectedOperations: [
                    AffectedOperation::PANEL,
                    AffectedOperation::CHECKOUT,
                    ...AffectedOperation::RETENTION_POLICY_OPERATIONS,
                ])
                : $this->check('hubPage', DiagnosticStatus::Pass, 'hubPage.ready');

            try {
                $settings = $configurationResolver->settings($options, $pageSettings);
            } catch (ConfigurationException $error) {
                $errors['settings'] = $error;
            }
        } catch (ConfigurationException $error) {
            $hubPage = $this->failure('hubPage', $error, 'hubPage.invalid', [
                AffectedOperation::PANEL,
                AffectedOperation::CART,
                AffectedOperation::CHECKOUT,
                ...AffectedOperation::RETENTION_POLICY_OPERATIONS,
            ]);
        }

        // A malformed browser or signing key must not hide a usable server key.
        $credentialResolvers = [
            'secretKey' => fn() => $runtimeFactory->stripeServerConfiguration()->secretKey(),
            'publishableKey' => fn() => $configurationResolver->stripePublishableKey($options),
            'webhookSecret' => fn() => $configurationResolver->stripeWebhookSecret($options),
        ];
        $credentials = [];

        foreach ($credentialResolvers as $key => $resolve) {
            try {
                $credentials[$key] = $resolve();
            } catch (ConfigurationException $error) {
                $errors[$key] = $error;
            }
        }

        $stripe = new StripeConfiguration(
            secretKey: $credentials['secretKey'] ?? null,
            publishableKey: $credentials['publishableKey'] ?? null,
            webhookSecret: $credentials['webhookSecret'] ?? null,
        );

        // Resolve the same options as their callers without executing store callbacks.
        $sections = [
            'cart' => $configurationResolver->cartEnabled(...),
            'cartRenderer' => $configurationResolver->cartRenderer(...),
            'products' => $configurationResolver->products(...),
            'shipping' => $configurationResolver->shippingResolver(...),
            'orders' => $configurationResolver->orderNumberFormatter(...),
            'housekeeping' => $configurationResolver->housekeepingBatchSize(...),
            'lifecycleDeliveryPayloadRetentionDays' => $configurationResolver->lifecycleDeliveryPayloadRetentionDays(...),
            'translations' => $configurationResolver->translations(...),
        ];

        foreach ($sections as $section => $resolve) {
            try {
                $resolve($options);
            } catch (ConfigurationException $error) {
                $errors[$section] = $error;
            }
        }

        $checks = $this->configurationFailures($errors, $settings);

        if ($checks === [] && $settings !== null) {
            $checks[] = $this->check('configuration', DiagnosticStatus::Pass, 'configuration.ready');
        }

        $checks = [...$checks, $hubPage, ...$this->credentialChecks($stripe, $settings, $errors)];
        $checks[] = match (true) {
            $settings === null => $this->check('currency', DiagnosticStatus::NotVerifiable, 'setting.unknown'),
            $settings->currency() === null => $this->check(
                'currency',
                DiagnosticStatus::Warning,
                'setting.missing',
                affectedOperations: [AffectedOperation::CART, AffectedOperation::CHECKOUT],
            ),
            default => $this->check('currency', DiagnosticStatus::Pass, 'setting.ready'),
        };

        if ($settings === null) {
            return $checks;
        }

        // Catalogue caches are scoped to the server key. Destinations can still be checked with an unknown mode.
        if (isset($errors['secretKey']) === false) {
            if ($settings->usesLocalTaxCodes()) {
                $checks[] = $this->taxCodes($runtimeFactory);
            }

            if ($settings->priceSource() === PriceSource::Stripe) {
                $checks[] = $this->prices($runtimeFactory, $settings->currency());
            }
        }

        return [...$checks, ...$this->destinationChecks($settings, $stripe->secretKeyMode())];
    }

    /**
     * @param array<string, ConfigurationException> $errors
     * @return list<DiagnosticCheck>
     */
    private function configurationFailures(array $errors, ?Settings $settings): array
    {
        $failures = [];

        foreach ($errors as $section => $error) {
            if ($error->errorCode() === ConfigurationErrorCode::ROOT_INVALID) {
                return [$this->failure('configuration', $error, affectedOperations: [
                    AffectedOperation::CART,
                    AffectedOperation::CHECKOUT,
                    AffectedOperation::WEBHOOK,
                    AffectedOperation::ORDER_SYNC,
                    AffectedOperation::HOUSEKEEPING,
                    AffectedOperation::REMOTE_DIAGNOSTICS,
                ])];
            }

            $affectedOperations = match ($section) {
                'settings' => [AffectedOperation::CART, AffectedOperation::CHECKOUT, ...AffectedOperation::RETENTION_POLICY_OPERATIONS],
                'secretKey' => $this->secretKeyOperations($settings),
                'publishableKey' => [AffectedOperation::CHECKOUT],
                'webhookSecret' => [AffectedOperation::CHECKOUT, AffectedOperation::WEBHOOK],
                'cart' => [AffectedOperation::CART],
                'cartRenderer' => [AffectedOperation::CART_HTML],
                'products', 'shipping' => [AffectedOperation::CART, AffectedOperation::CHECKOUT],
                'orders' => [AffectedOperation::CHECKOUT],
                'housekeeping' => $error->path() === 'housekeeping'
                    ? [AffectedOperation::CHECKOUT, AffectedOperation::WEBHOOK, AffectedOperation::ORDER_SYNC, AffectedOperation::HOUSEKEEPING]
                    : [AffectedOperation::HOUSEKEEPING],
                'lifecycleDeliveryPayloadRetentionDays' => [
                    AffectedOperation::CHECKOUT,
                    AffectedOperation::WEBHOOK,
                    AffectedOperation::ORDER_SYNC,
                    AffectedOperation::HOUSEKEEPING_RECOVERY,
                ],
                default => [],
            };

            // Several independent options can fail because of the same malformed group.
            $failures[$error->path()] ??= $this->failure('configuration.' . $section, $error, affectedOperations: $affectedOperations);
        }

        return array_values($failures);
    }

    /** @return list<string> */
    private function secretKeyOperations(?Settings $settings): array
    {
        return $settings?->priceSource() === PriceSource::Stripe
            ? [AffectedOperation::CART, ...AffectedOperation::STRIPE_SERVER_OPERATIONS]
            : AffectedOperation::STRIPE_SERVER_OPERATIONS;
    }

    /**
     * @param array<string, ConfigurationException> $errors
     * @return list<DiagnosticCheck>
     */
    private function credentialChecks(StripeConfiguration $stripe, ?Settings $settings, array $errors): array
    {
        // Invalid options are already reported by path. Do not also describe them as missing.
        return [
            isset($errors['secretKey'])
                ? $this->check('secretKey', DiagnosticStatus::NotVerifiable, 'credential.unknown')
                : $this->credential(
                    code: 'secretKey',
                    configured: $stripe->hasSecretKey(),
                    mode: $stripe->secretKeyMode(),
                    affectedOperations: $this->secretKeyOperations($settings),
                ),
            isset($errors['publishableKey'])
                ? $this->check('publishableKey', DiagnosticStatus::NotVerifiable, 'credential.unknown')
                : $this->publishableKey($stripe, $settings),
            match (true) {
                isset($errors['webhookSecret']) => $this->check('webhookSecret', DiagnosticStatus::NotVerifiable, 'credential.unknown'),
                $stripe->hasWebhookSecret() => $this->check('webhookSecret', DiagnosticStatus::Pass, 'webhookSecret.configured'),
                default => $this->check(
                    code: 'webhookSecret',
                    status: DiagnosticStatus::Warning,
                    messageKey: 'credential.missing',
                    affectedOperations: [AffectedOperation::CHECKOUT, AffectedOperation::WEBHOOK],
                ),
            },
        ];
    }

    private function publishableKey(StripeConfiguration $stripe, ?Settings $settings): DiagnosticCheck
    {
        try {
            $stripe->requireMatchingKeyModes();
        } catch (ConfigurationException $error) {
            return $this->failure('publishableKey', $error, affectedOperations: [AffectedOperation::CHECKOUT]);
        }

        $isEmbedded = $settings?->uiMode() === UiMode::Embedded;

        return match (true) {
            $stripe->hasUnrecognizedPublishableKey() => $this->check(
                code: 'publishableKey',
                status: $isEmbedded ? DiagnosticStatus::Fail : DiagnosticStatus::Warning,
                messageKey: 'credential.invalidPublishableKey',
                affectedOperations: $isEmbedded ? [AffectedOperation::CHECKOUT] : [],
            ),
            $isEmbedded || $stripe->hasPublishableKey() => $this->credential(
                code: 'publishableKey',
                configured: $stripe->hasPublishableKey(),
                mode: $stripe->publishableKeyMode(),
                affectedOperations: [AffectedOperation::CHECKOUT],
            ),
            $settings === null => $this->check('publishableKey', DiagnosticStatus::NotVerifiable, 'credential.unknown'),
            default => $this->check('publishableKey', DiagnosticStatus::Pass, 'credential.notRequired'),
        };
    }

    /** @return list<DiagnosticCheck> */
    private function destinationChecks(Settings $settings, CredentialMode $secretKeyMode): array
    {
        // Order identity already reports disabled UUIDs. Kirby cannot recognize saved Page references in that state.
        if (Uuids::enabled() === false) {
            return [];
        }

        try {
            $checkoutDestinationResolver = new CheckoutDestinationResolver(
                kirby: $this->kirby,
                settings: $settings,
                secretKeyMode: $secretKeyMode,
                languageCode: $this->kirby->languageCode(),
            );
        } catch (ConfigurationException) {
            return [$this->check('siteUrl', DiagnosticStatus::Fail, 'siteUrl.invalid', affectedOperations: [AffectedOperation::CHECKOUT])];
        }

        $checks = [];

        foreach ($checkoutDestinationResolver->activeNames() as $name) {
            $isLocked = $settings->setting($name)?->isLocked();

            try {
                $destination = $checkoutDestinationResolver->resolve($name);
            } catch (ConfigurationException $error) {
                $messageKey = match (true) {
                    $error->errorCode() === ConfigurationErrorCode::REQUIRED_MISSING => 'destination.missing',
                    $isLocked => 'destination.invalidPhp',
                    default => 'destination.invalid',
                };
                $checks[] = $this->check($name, DiagnosticStatus::Warning, $messageKey, affectedOperations: [AffectedOperation::CHECKOUT]);

                continue;
            }

            $checks[] = $destination === null
                ? $this->check($name, DiagnosticStatus::Warning, $isLocked ? 'destination.fallbackPhp' : 'destination.fallback')
                : $this->check($name, DiagnosticStatus::Pass, 'setting.ready');
        }

        return $checks;
    }

    /** @return list<DiagnosticCheck> */
    private function orderChecks(): array
    {
        try {
            $store = new OrderPageStore($this->kirby);
            $container = $store->container();
            $invalidCount = 0;
            $pendingCount = 0;
            $failedCount = 0;
            $pendingEventCount = 0;
            $failedEventCount = 0;

            foreach ($container?->childrenAndDrafts() ?? [] as $order) {
                try {
                    $data = $store->data($order);
                } catch (OrderStorageException) {
                    $invalidCount++;

                    continue;
                }

                foreach (OrderData::list($data['lifecycleDeliveries'] ?? []) as $entry) {
                    $entry = OrderData::map($entry);
                    $pendingCount += $entry['status'] === 'pending' ? 1 : 0;
                    $failedCount += $entry['status'] === 'failed' ? 1 : 0;
                }

                foreach (OrderData::list($data['events'] ?? []) as $entry) {
                    $entry = OrderData::map($entry);
                    $pendingEventCount += $entry['status'] === 'pending' ? 1 : 0;
                    $failedEventCount += $entry['status'] === 'failed' ? 1 : 0;
                }

            }

            $orderCheck = match (true) {
                $container === null => $this->check('orders', DiagnosticStatus::Warning, 'orders.missing'),
                $invalidCount > 0 => $this->check(
                    code: 'orders',
                    status: DiagnosticStatus::Fail,
                    messageKey: 'orders.invalidChildren',
                    context: ['count' => (string) $invalidCount],
                    affectedOperations: [
                        AffectedOperation::WEBHOOK,
                        AffectedOperation::ORDER_SYNC,
                        AffectedOperation::HOUSEKEEPING,
                    ],
                ),
                default => $this->check('orders', DiagnosticStatus::Pass, 'orders.ready'),
            };

            // Synchronous work can remain pending after an interrupted request, so both incomplete and failed outcomes require attention.
            // Failure-specific message keys identify when the failed-only Orders filters are relevant.
            $lifecycleStatus = $pendingCount + $failedCount > 0 ? DiagnosticStatus::Warning : DiagnosticStatus::Pass;
            $lifecycleMessageKey = $failedCount > 0 ? 'lifecycle.failed' : 'lifecycle.summary';
            $eventStatus = $pendingEventCount + $failedEventCount > 0 ? DiagnosticStatus::Warning : DiagnosticStatus::Pass;
            $eventMessageKey = $failedEventCount > 0 ? 'events.failed' : 'events.summary';
            $checks = [
                $orderCheck,
                $this->check(
                    code: 'lifecycle',
                    status: $lifecycleStatus,
                    messageKey: $lifecycleMessageKey,
                    context: [
                        'pending' => (string) $pendingCount,
                        'failed' => (string) $failedCount,
                    ],
                ),
                $this->check(
                    code: 'events',
                    status: $eventStatus,
                    messageKey: $eventMessageKey,
                    context: [
                        'pending' => (string) $pendingEventCount,
                        'failed' => (string) $failedEventCount,
                    ],
                ),
            ];
            return $checks;
        } catch (OrderStorageException $error) {
            return [$this->check(
                code: 'orders',
                status: DiagnosticStatus::Fail,
                messageKey: 'orders.invalid',
                context: ['code' => $error->errorCode()],
                affectedOperations: [
                    AffectedOperation::CHECKOUT,
                    AffectedOperation::WEBHOOK,
                    AffectedOperation::ORDER_SYNC,
                    AffectedOperation::HOUSEKEEPING,
                ],
            )];
        }
    }

    private function housekeepingRun(): DiagnosticCheck
    {
        try {
            $state = (new HousekeepingStateStore($this->kirby))->read();
        } catch (HousekeepingException $error) {
            return $this->check(
                code: 'housekeepingRun',
                status: DiagnosticStatus::Fail,
                messageKey: 'housekeepingRun.invalid',
                context: ['code' => $error->errorCode()],
                affectedOperations: [AffectedOperation::HOUSEKEEPING],
            );
        }

        $lastAttempt = $state->lastAttempt();

        if ($lastAttempt === null) {
            return $this->check('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.never');
        }

        $lastSuccess = $state->lastSuccess();
        $context = [
            'attemptedAt' => gmdate('Y-m-d H:i \U\T\C', $lastAttempt->attemptedAt()->getTimestamp()),
            'completedAt' => gmdate('Y-m-d H:i \U\T\C', $lastAttempt->completedAt()->getTimestamp()),
            'status' => $lastAttempt->status()->value,
            'code' => $lastAttempt->errorCode() ?? '—',
            'lastSuccessAt' => $lastSuccess === null
                ? '—'
                : gmdate('Y-m-d H:i \U\T\C', $lastSuccess->completedAt()->getTimestamp()),
        ];

        return match ($lastAttempt->status()) {
            HousekeepingRunStatus::Success => $this->check('housekeepingRun', DiagnosticStatus::Pass, 'housekeepingRun.ready', $context),
            HousekeepingRunStatus::PartialFailure => $this->check('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.partial', $context),
            HousekeepingRunStatus::Failed => $this->check('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.issue', $context),
        };
    }

    private function dependency(string $code, ?string $version): DiagnosticCheck
    {
        return $version !== null
            ? $this->check($code, DiagnosticStatus::Pass, 'dependency.ready', ['version' => $version])
            : $this->check($code, DiagnosticStatus::Fail, 'dependency.missing');
    }

    private function webhookRoute(): DiagnosticCheck
    {
        $registered = false;

        foreach ($this->kirby->routes() as $route) {
            if (is_array($route) === false) {
                continue;
            }

            if (($route['pattern'] ?? null) === WebhookRoutes::PATH && ($route['method'] ?? null) === 'POST') {
                $registered = true;

                break;
            }
        }

        $url = WebhookRoutes::url($this->kirby);
        $parts = parse_url($url);
        $validUrl = $parts !== false
            && isset($parts['scheme'], $parts['host'])
            && in_array(strtolower($parts['scheme']), ['http', 'https'], true);

        return $registered && $validUrl
            ? $this->check('webhookRoute', DiagnosticStatus::Pass, 'webhookRoute.ready', ['url' => $url])
            : $this->check(
                code: 'webhookRoute',
                status: DiagnosticStatus::Fail,
                messageKey: 'webhookRoute.invalid',
                context: ['url' => $url],
                affectedOperations: [AffectedOperation::WEBHOOK],
            );
    }

    private function storageWriteAccess(): DiagnosticCheck
    {
        $contentRoot = $this->kirby->root('content');
        $siteRoot = $this->kirby->root('site');
        $contentWritable = $contentRoot !== null && is_writable($contentRoot);

        if ($siteRoot === null) {
            $storageWritable = false;
        } else {
            $storageRoot = $siteRoot . '/storage';
            // The first operational write creates the storage directory, so its parent owns writability until then.
            $storageWritable = is_dir($storageRoot)
                ? is_writable($storageRoot)
                : is_writable($siteRoot);
        }

        $context = [
            'content' => $contentWritable ? 'writable' : 'not_writable',
            'storage' => $storageWritable ? 'writable' : 'not_writable',
        ];

        return $contentWritable && $storageWritable
            ? $this->check('storageWriteAccess', DiagnosticStatus::Pass, 'storageWriteAccess.ready', $context)
            : $this->check(
                code: 'storageWriteAccess',
                status: DiagnosticStatus::Fail,
                messageKey: 'storageWriteAccess.unavailable',
                context: $context,
                affectedOperations: [
                    AffectedOperation::CHECKOUT,
                    AffectedOperation::WEBHOOK,
                    AffectedOperation::ORDER_SYNC,
                    AffectedOperation::HOUSEKEEPING,
                ],
            );
    }

    private function taxCodes(RuntimeFactory $runtime): DiagnosticCheck
    {
        if (PluginPermissions::allows($this->kirby, 'taxCodes.read') === false) {
            return $this->check('taxCodes', DiagnosticStatus::NotVerifiable, 'taxCodes.denied');
        }

        // These are cache facts, not Stripe Tax/account readiness checks.
        $state = $runtime->taxCodeCatalogue()->cached();
        $values = [
            'count' => (string) count($state->items()),
            'refreshedAt' => $state->refreshedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $state->refreshedAt()),
            'failedAt' => $state->failedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $state->failedAt()),
        ];

        return match (true) {
            $state->error() !== null => $this->check('taxCodes', DiagnosticStatus::Warning, 'taxCodes.failed', $values),
            $state->refreshedAt() === null => $this->check('taxCodes', DiagnosticStatus::Pass, 'taxCodes.empty', $values),
            default => $this->check('taxCodes', DiagnosticStatus::Pass, 'taxCodes.ready', $values),
        };
    }

    private function prices(RuntimeFactory $runtime, ?string $currency): DiagnosticCheck
    {
        if (PluginPermissions::allows($this->kirby, 'prices.read') === false) {
            return $this->check('prices', DiagnosticStatus::NotVerifiable, 'prices.denied');
        }

        if ($currency === null) {
            return $this->check('prices', DiagnosticStatus::NotVerifiable, 'prices.currencyMissing');
        }

        // Read the existing catalogue snapshot without invoking its refresh policy.
        $state = $runtime->stripePriceCatalogue()->cached($currency);
        $context = [
            'count' => (string) count($state->items()),
            'refreshedAt' => $state->refreshedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $state->refreshedAt()),
            'failedAt' => $state->failedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $state->failedAt()),
        ];

        return match (true) {
            $state->error() !== null => $this->check('prices', DiagnosticStatus::Warning, 'prices.failed', $context),
            $state->refreshedAt() === null => $this->check('prices', DiagnosticStatus::Pass, 'prices.empty', $context),
            default => $this->check('prices', DiagnosticStatus::Pass, 'prices.ready', $context),
        };
    }

    /** @param list<string> $affectedOperations */
    private function credential(
        string $code,
        bool $configured,
        CredentialMode $mode,
        array $affectedOperations,
    ): DiagnosticCheck {
        if ($configured === false) {
            return $this->check(
                code: $code,
                status: DiagnosticStatus::Warning,
                messageKey: 'credential.missing',
                affectedOperations: $affectedOperations,
            );
        }

        return $this->check(
            $code,
            DiagnosticStatus::Pass,
            'credential.configured',
            ['mode' => $mode->value],
        );
    }

    private function orderIdentity(): DiagnosticCheck
    {
        if (Uuids::enabled() === false) {
            return $this->check(
                code: 'orderIdentity',
                status: DiagnosticStatus::Fail,
                messageKey: 'orderIdentity.disabled',
                affectedOperations: [AffectedOperation::CHECKOUT],
            );
        }

        // Calling a project-defined generator could consume a sequence number or trigger other project work merely by opening Diagnostics.
        // Its concrete output is therefore checked only when Checkout issues a real token.
        if (Uuid::$generator !== null) {
            return $this->check('orderIdentity', DiagnosticStatus::NotVerifiable, 'orderIdentity.custom');
        }

        $option = $this->kirby->option('content.uuid');

        if (is_array($option)) {
            $option = $option['format'] ?? null;
        }

        $sample = $option === 'uuid-v4'
            ? '00000000-0000-4000-8000-000000000000'
            : str_repeat('a', 16);

        try {
            OrderUuidValidator::validate($sample);
        } catch (OrderDataException) {
            return $this->check(
                code: 'orderIdentity',
                status: DiagnosticStatus::Fail,
                messageKey: 'orderIdentity.incompatible',
                affectedOperations: [AffectedOperation::CHECKOUT],
            );
        }

        return $this->check('orderIdentity', DiagnosticStatus::Pass, 'orderIdentity.ready');
    }

    /** @param list<string> $affectedOperations */
    private function failure(
        string $code,
        ConfigurationException $error,
        string $messageKey = 'configuration.invalid',
        array $affectedOperations = [],
    ): DiagnosticCheck {
        return $this->check($code, DiagnosticStatus::Fail, $messageKey, [
            'code' => $error->errorCode(),
            'path' => $error->path() ?? 'programmatordev.stripe-checkout',
        ], $affectedOperations);
    }

    /**
     * @param array<string, string> $context
     * @param list<string> $affectedOperations
     */
    private function check(
        string $code,
        DiagnosticStatus $status,
        string $messageKey,
        array $context = [],
        array $affectedOperations = [],
    ): DiagnosticCheck {
        return new DiagnosticCheck(
            code: $code,
            status: $status,
            messageKey: $messageKey,
            context: $context,
            affectedOperations: $affectedOperations,
        );
    }
}
