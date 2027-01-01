<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Filesystem\Dir;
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
            $checks[] = new DiagnosticCheck('lifecycleDeletion', DiagnosticStatus::Warning, 'lifecycleDeletion.failed');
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
                ? new DiagnosticCheck('hubPage', DiagnosticStatus::Warning, 'hubPage.missing', affectedOperations: [
                    AffectedOperation::PANEL,
                    AffectedOperation::CHECKOUT,
                    ...AffectedOperation::RETENTION_POLICY_OPERATIONS,
                ])
                : new DiagnosticCheck('hubPage', DiagnosticStatus::Pass, 'hubPage.ready');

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

        $stripeConfiguration = new StripeConfiguration(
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
            $checks[] = new DiagnosticCheck('configuration', DiagnosticStatus::Pass, 'configuration.ready');
        }

        $checks = [...$checks, $hubPage, ...$this->credentialChecks($stripeConfiguration, $settings, $errors)];
        $checks[] = match (true) {
            $settings === null => new DiagnosticCheck('currency', DiagnosticStatus::NotVerifiable, 'setting.unknown'),
            $settings->currency() === null => new DiagnosticCheck(
                'currency',
                DiagnosticStatus::Warning,
                'setting.missing',
                affectedOperations: [AffectedOperation::CART, AffectedOperation::CHECKOUT],
            ),
            default => new DiagnosticCheck('currency', DiagnosticStatus::Pass, 'setting.ready'),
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

        return [...$checks, ...$this->destinationChecks($settings, $stripeConfiguration->secretKeyMode())];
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
    private function credentialChecks(StripeConfiguration $stripeConfiguration, ?Settings $settings, array $errors): array
    {
        // Invalid options are already reported by path. Do not also describe them as missing.
        return [
            isset($errors['secretKey'])
                ? new DiagnosticCheck('secretKey', DiagnosticStatus::NotVerifiable, 'credential.unknown')
                : $this->credential(
                    code: 'secretKey',
                    configured: $stripeConfiguration->hasSecretKey(),
                    credentialMode: $stripeConfiguration->secretKeyMode(),
                    affectedOperations: $this->secretKeyOperations($settings),
                ),
            isset($errors['publishableKey'])
                ? new DiagnosticCheck('publishableKey', DiagnosticStatus::NotVerifiable, 'credential.unknown')
                : $this->publishableKey($stripeConfiguration, $settings),
            match (true) {
                isset($errors['webhookSecret']) => new DiagnosticCheck('webhookSecret', DiagnosticStatus::NotVerifiable, 'credential.unknown'),
                $stripeConfiguration->hasWebhookSecret() => new DiagnosticCheck('webhookSecret', DiagnosticStatus::Pass, 'webhookSecret.configured'),
                default => new DiagnosticCheck(
                    code: 'webhookSecret',
                    status: DiagnosticStatus::Warning,
                    messageKey: 'credential.missing',
                    affectedOperations: [AffectedOperation::CHECKOUT, AffectedOperation::WEBHOOK],
                ),
            },
        ];
    }

    private function publishableKey(StripeConfiguration $stripeConfiguration, ?Settings $settings): DiagnosticCheck
    {
        try {
            $stripeConfiguration->requireMatchingKeyModes();
        } catch (ConfigurationException $error) {
            return $this->failure('publishableKey', $error, affectedOperations: [AffectedOperation::CHECKOUT]);
        }

        $isEmbedded = $settings?->uiMode() === UiMode::Embedded;

        return match (true) {
            $stripeConfiguration->hasUnrecognizedPublishableKey() => new DiagnosticCheck(
                code: 'publishableKey',
                status: $isEmbedded ? DiagnosticStatus::Fail : DiagnosticStatus::Warning,
                messageKey: 'credential.invalidPublishableKey',
                affectedOperations: $isEmbedded ? [AffectedOperation::CHECKOUT] : [],
            ),
            $isEmbedded || $stripeConfiguration->hasPublishableKey() => $this->credential(
                code: 'publishableKey',
                configured: $stripeConfiguration->hasPublishableKey(),
                credentialMode: $stripeConfiguration->publishableKeyMode(),
                affectedOperations: [AffectedOperation::CHECKOUT],
            ),
            $settings === null => new DiagnosticCheck('publishableKey', DiagnosticStatus::NotVerifiable, 'credential.unknown'),
            default => new DiagnosticCheck('publishableKey', DiagnosticStatus::Pass, 'credential.notRequired'),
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
            return [new DiagnosticCheck('siteUrl', DiagnosticStatus::Fail, 'siteUrl.invalid', affectedOperations: [AffectedOperation::CHECKOUT])];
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
                $checks[] = new DiagnosticCheck($name, DiagnosticStatus::Warning, $messageKey, affectedOperations: [AffectedOperation::CHECKOUT]);

                continue;
            }

            $checks[] = $destination === null
                ? new DiagnosticCheck($name, DiagnosticStatus::Warning, $isLocked ? 'destination.fallbackPhp' : 'destination.fallback')
                : new DiagnosticCheck($name, DiagnosticStatus::Pass, 'setting.ready');
        }

        return $checks;
    }

    /** @return list<DiagnosticCheck> */
    private function orderChecks(): array
    {
        try {
            $orderPageStore = new OrderPageStore($this->kirby);
            $container = $orderPageStore->container();
            $invalidOrderCount = 0;
            $pendingDeliveryCount = 0;
            $unconfirmedDeliveryCount = 0;
            $failedDeliveryCount = 0;
            $pendingStripeEventCount = 0;
            $failedStripeEventCount = 0;

            foreach ($container?->childrenAndDrafts() ?? [] as $orderPage) {
                try {
                    $data = $orderPageStore->data($orderPage);
                } catch (OrderStorageException) {
                    $invalidOrderCount++;

                    continue;
                }

                foreach (OrderData::list($data['lifecycleDeliveries'] ?? []) as $lifecycleDelivery) {
                    $lifecycleDelivery = OrderData::map($lifecycleDelivery);

                    if ($lifecycleDelivery['status'] === 'pending') {
                        $pendingDeliveryCount++;

                        // An attempt is saved before listeners run, so its effects may already have occurred.
                        $unconfirmedDeliveryCount += $lifecycleDelivery['lastAttemptAt'] !== null ? 1 : 0;
                    } elseif ($lifecycleDelivery['status'] === 'failed') {
                        $failedDeliveryCount++;
                    }
                }

                foreach (OrderData::list($data['events'] ?? []) as $stripeEvent) {
                    $stripeEvent = OrderData::map($stripeEvent);
                    $pendingStripeEventCount += $stripeEvent['status'] === 'pending' ? 1 : 0;
                    $failedStripeEventCount += $stripeEvent['status'] === 'failed' ? 1 : 0;
                }

            }

            $orderCheck = match (true) {
                $container === null => new DiagnosticCheck('orders', DiagnosticStatus::Warning, 'orders.missing'),
                $invalidOrderCount > 0 => new DiagnosticCheck(
                    code: 'orders',
                    status: DiagnosticStatus::Fail,
                    messageKey: 'orders.invalidChildren',
                    context: ['count' => (string) $invalidOrderCount],
                    affectedOperations: [
                        AffectedOperation::WEBHOOK,
                        AffectedOperation::ORDER_SYNC,
                        AffectedOperation::HOUSEKEEPING,
                    ],
                ),
                default => new DiagnosticCheck('orders', DiagnosticStatus::Pass, 'orders.ready'),
            };

            // Synchronous work can remain pending after an interrupted request, so both incomplete and failed outcomes require attention.
            // Failure-specific message keys identify when the failed-only Orders filters are relevant.
            $deliveryCheckStatus = $pendingDeliveryCount + $failedDeliveryCount > 0 ? DiagnosticStatus::Warning : DiagnosticStatus::Pass;
            $deliveryMessageKey = $failedDeliveryCount > 0 ? 'lifecycle.failed' : 'lifecycle.summary';
            $stripeEventCheckStatus = $pendingStripeEventCount + $failedStripeEventCount > 0 ? DiagnosticStatus::Warning : DiagnosticStatus::Pass;
            $stripeEventMessageKey = $failedStripeEventCount > 0 ? 'events.failed' : 'events.summary';
            $checks = [
                $orderCheck,
                new DiagnosticCheck(
                    code: 'lifecycle',
                    status: $deliveryCheckStatus,
                    messageKey: $deliveryMessageKey,
                    context: [
                        'pending' => (string) $pendingDeliveryCount,
                        'notStarted' => (string) ($pendingDeliveryCount - $unconfirmedDeliveryCount),
                        'unconfirmed' => (string) $unconfirmedDeliveryCount,
                        'failed' => (string) $failedDeliveryCount,
                    ],
                ),
                new DiagnosticCheck(
                    code: 'events',
                    status: $stripeEventCheckStatus,
                    messageKey: $stripeEventMessageKey,
                    context: [
                        'pending' => (string) $pendingStripeEventCount,
                        'failed' => (string) $failedStripeEventCount,
                    ],
                ),
            ];
            return $checks;
        } catch (OrderStorageException $error) {
            return [new DiagnosticCheck(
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
            $housekeepingState = (new HousekeepingStateStore($this->kirby))->read();
        } catch (HousekeepingException $error) {
            return new DiagnosticCheck(
                code: 'housekeepingRun',
                status: DiagnosticStatus::Fail,
                messageKey: 'housekeepingRun.invalid',
                context: ['code' => $error->errorCode()],
                affectedOperations: [AffectedOperation::HOUSEKEEPING],
            );
        }

        $lastAttempt = $housekeepingState->lastAttempt();

        if ($lastAttempt === null) {
            return new DiagnosticCheck('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.never');
        }

        $lastSuccess = $housekeepingState->lastSuccess();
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
            HousekeepingRunStatus::Success => new DiagnosticCheck('housekeepingRun', DiagnosticStatus::Pass, 'housekeepingRun.ready', $context),
            HousekeepingRunStatus::PartialFailure => new DiagnosticCheck('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.partial', $context),
            HousekeepingRunStatus::Failed => new DiagnosticCheck('housekeepingRun', DiagnosticStatus::Warning, 'housekeepingRun.issue', $context),
        };
    }

    private function dependency(string $code, ?string $version): DiagnosticCheck
    {
        return $version !== null
            ? new DiagnosticCheck($code, DiagnosticStatus::Pass, 'dependency.ready', ['version' => $version])
            : new DiagnosticCheck($code, DiagnosticStatus::Fail, 'dependency.missing');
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
            ? new DiagnosticCheck('webhookRoute', DiagnosticStatus::Pass, 'webhookRoute.ready', ['url' => $url])
            : new DiagnosticCheck(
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
        $storageRoot = $siteRoot . '/storage/stripe-checkout';
        $contentWritable = $contentRoot !== null && Dir::isWritable($contentRoot);
        $storageWritable = $siteRoot !== null
            && self::canWriteDirectory($storageRoot)
            && self::canWriteDirectory($storageRoot . '/order-locks');

        $context = [
            'content' => $contentWritable ? 'writable' : 'not_writable',
            'storage' => $storageWritable ? 'writable' : 'not_writable',
        ];

        return $contentWritable && $storageWritable
            ? new DiagnosticCheck('storageWriteAccess', DiagnosticStatus::Pass, 'storageWriteAccess.ready', $context)
            : new DiagnosticCheck(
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

    private static function canWriteDirectory(string $directory): bool
    {
        // The first write calls Dir::make(). Check its nearest existing parent without creating anything.
        while (file_exists($directory) === false) {
            $parent = dirname($directory);

            if ($parent === $directory) {
                return false;
            }

            $directory = $parent;
        }

        return is_dir($directory) && Dir::isWritable($directory);
    }

    private function taxCodes(RuntimeFactory $runtimeFactory): DiagnosticCheck
    {
        if (PluginPermissions::allows($this->kirby, 'taxCodes.read') === false) {
            return new DiagnosticCheck('taxCodes', DiagnosticStatus::NotVerifiable, 'taxCodes.denied');
        }

        // These are cache facts, not Stripe Tax/account readiness checks.
        $catalogueState = $runtimeFactory->taxCodeCatalogue()->cached();
        $context = [
            'count' => (string) count($catalogueState->items()),
            'refreshedAt' => $catalogueState->refreshedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $catalogueState->refreshedAt()),
            'failedAt' => $catalogueState->failedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $catalogueState->failedAt()),
        ];

        return match (true) {
            $catalogueState->error() !== null => new DiagnosticCheck('taxCodes', DiagnosticStatus::Warning, 'taxCodes.failed', $context),
            $catalogueState->refreshedAt() === null => new DiagnosticCheck('taxCodes', DiagnosticStatus::Pass, 'taxCodes.empty', $context),
            default => new DiagnosticCheck('taxCodes', DiagnosticStatus::Pass, 'taxCodes.ready', $context),
        };
    }

    private function prices(RuntimeFactory $runtimeFactory, ?string $currency): DiagnosticCheck
    {
        if (PluginPermissions::allows($this->kirby, 'prices.read') === false) {
            return new DiagnosticCheck('prices', DiagnosticStatus::NotVerifiable, 'prices.denied');
        }

        if ($currency === null) {
            return new DiagnosticCheck('prices', DiagnosticStatus::NotVerifiable, 'prices.currencyMissing');
        }

        // Read the existing catalogue snapshot without invoking its refresh policy.
        $catalogueState = $runtimeFactory->stripePriceCatalogue()->cached($currency);
        $context = [
            'count' => (string) count($catalogueState->items()),
            'refreshedAt' => $catalogueState->refreshedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $catalogueState->refreshedAt()),
            'failedAt' => $catalogueState->failedAt() === null ? '—' : gmdate('Y-m-d H:i \U\T\C', $catalogueState->failedAt()),
        ];

        return match (true) {
            $catalogueState->error() !== null => new DiagnosticCheck('prices', DiagnosticStatus::Warning, 'prices.failed', $context),
            $catalogueState->refreshedAt() === null => new DiagnosticCheck('prices', DiagnosticStatus::Pass, 'prices.empty', $context),
            default => new DiagnosticCheck('prices', DiagnosticStatus::Pass, 'prices.ready', $context),
        };
    }

    /** @param list<string> $affectedOperations */
    private function credential(
        string $code,
        bool $configured,
        CredentialMode $credentialMode,
        array $affectedOperations,
    ): DiagnosticCheck {
        if ($configured === false) {
            return new DiagnosticCheck(
                code: $code,
                status: DiagnosticStatus::Warning,
                messageKey: 'credential.missing',
                affectedOperations: $affectedOperations,
            );
        }

        return new DiagnosticCheck(
            $code,
            DiagnosticStatus::Pass,
            'credential.configured',
            ['mode' => $credentialMode->value],
        );
    }

    private function orderIdentity(): DiagnosticCheck
    {
        if (Uuids::enabled() === false) {
            return new DiagnosticCheck(
                code: 'orderIdentity',
                status: DiagnosticStatus::Fail,
                messageKey: 'orderIdentity.disabled',
                affectedOperations: [AffectedOperation::CHECKOUT],
            );
        }

        // Calling a project-defined generator could consume a sequence number or trigger other project work merely by opening Diagnostics.
        // Its concrete output is therefore checked only when Checkout issues a real token.
        if (Uuid::$generator !== null) {
            return new DiagnosticCheck('orderIdentity', DiagnosticStatus::NotVerifiable, 'orderIdentity.custom');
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
            return new DiagnosticCheck(
                code: 'orderIdentity',
                status: DiagnosticStatus::Fail,
                messageKey: 'orderIdentity.incompatible',
                affectedOperations: [AffectedOperation::CHECKOUT],
            );
        }

        return new DiagnosticCheck('orderIdentity', DiagnosticStatus::Pass, 'orderIdentity.ready');
    }

    /** @param list<string> $affectedOperations */
    private function failure(
        string $code,
        ConfigurationException $error,
        string $messageKey = 'configuration.invalid',
        array $affectedOperations = [],
    ): DiagnosticCheck {
        return new DiagnosticCheck(
            code: $code,
            status: DiagnosticStatus::Fail,
            messageKey: $messageKey,
            context: [
                'code' => $error->errorCode(),
                'path' => $error->path() ?? 'programmatordev.stripe-checkout',
            ],
            affectedOperations: $affectedOperations,
        );
    }
}
