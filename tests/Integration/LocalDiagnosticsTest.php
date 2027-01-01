<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Filesystem\Dir;
use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticCheck;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticReport;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticStatus;
use ProgrammatorDev\StripeCheckout\Diagnostics\LocalDiagnostics;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunOutcome;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingState;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPage;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Lifecycle\Internal\HookDeliveryLedger;
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEventType;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Panel\DiagnosticsPresenter;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use RuntimeException;
use Stripe\Stripe;

final class LocalDiagnosticsTest extends KirbyTestCase
{
    public function testRendersHealthChecksWithoutSettingsSummary(): void
    {
        $response = DiagnosticsPresenter::present($this->kirby);
        $sections = array_column($response['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $system = array_column($sections['system']['items'], null, 'id');

        $this->assertSame('Overview', $response['summary']['headline']);
        $this->assertCount(4, $response['summary']['reports']);
        $summary = array_column($response['summary']['reports'], null, 'value');
        $this->assertSame('Needs attention (4 issues)', $summary['Checkout setup']['label']);
        $this->assertSame('Not checked', $summary['Stripe account']['label']);
        $this->assertSame('Needs attention (1 issue)', $summary['Webhooks']['label']);
        $this->assertSame('Needs attention (1 issue)', $summary['Operations']['label']);

        foreach ($summary as $summaryReport) {
            $this->assertNull($summaryReport['info']);
        }

        $this->assertSame('Needs attention', $sections['attention']['headline']);
        $this->assertSame('Operations', $sections['operations']['headline']);
        $this->assertSame('System', $sections['system']['headline']);
        $this->assertSame('Environment', $sections['environment']['headline']);
        $this->assertSame('Webhook route', $system['webhookRoute']['text']);
        $this->assertSame('passive', $system['webhookRoute']['theme']);
        $this->assertSame('Ready', $system['webhookRoute']['info']);
        $this->assertSame('Storage write access', $system['storageWriteAccess']['text']);
        $this->assertSame([[
            'icon' => 'open',
            'link' => 'https://dashboard.stripe.com/apikeys',
            'rel' => 'noopener noreferrer',
            'target' => '_blank',
            'title' => 'Open Stripe API keys',
            'variant' => 'filled',
        ]], $attention['secretKey']['buttons']);
        $this->assertSame([[
            'icon' => 'open',
            'link' => 'https://dashboard.stripe.com/webhooks',
            'rel' => 'noopener noreferrer',
            'target' => '_blank',
            'title' => 'Open Stripe Webhooks',
            'variant' => 'filled',
        ]], $attention['webhookSecret']['buttons']);
        $this->assertSame([[
            'icon' => 'settings',
            'link' => $this->kirby->panel()->url('stripe-checkout') . '?tab=settings',
            'title' => 'Open Settings',
            'variant' => 'filled',
        ]], $attention['currency']['buttons']);
        $this->assertSame('After completed Checkout', $attention['successDestination']['text']);
        $this->assertSame($attention['currency']['buttons'], $attention['cancelDestination']['buttons']);
        $this->assertArrayNotHasKey('returnDestination', $attention);
        $this->assertSame('Last housekeeping run', $attention['housekeepingRun']['text']);
        $this->assertSame(
            'Configure the housekeeping command in cron, or run it manually now',
            $attention['housekeepingRun']['info'],
        );
        $stripeItems = array_column($sections['stripe']['items'], null, 'id');
        $this->assertSame('Last Stripe check', $stripeItems['remote-summary']['text']);
        $this->assertSame('Not run yet', $stripeItems['remote-summary']['info']);
        $this->assertSame('clock', $stripeItems['remote-summary']['image']['icon']);
        $this->assertSame('info', $stripeItems['remote-summary']['theme']);
        $this->assertArrayNotHasKey('configuration', $sections);
    }

    public function testWarnsOnlyForTheUnavailablePageWhenTheHomepageIsAlsoSelected(): void
    {
        $home = $this->kirby->site()->createChild([
            'slug' => 'home',
            'template' => 'default',
        ])->changeStatus('unlisted');
        $cart = $this->kirby->site()->createChild([
            'slug' => 'cart',
            'template' => 'default',
        ])->changeStatus('unlisted');
        (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'successDestination' => self::uuidString($home),
            'cancelDestination' => self::uuidString($cart),
        ]);
        $cart->delete();

        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());
        $this->assertSame(DiagnosticStatus::Pass, $checks['successDestination']->status());
        $this->assertSame(DiagnosticStatus::Warning, $checks['cancelDestination']->status());
        $this->assertSame('destination.fallback', $checks['cancelDestination']->messageKey());
        $this->assertSame([], $checks['cancelDestination']->affectedOperations());
    }

    public function testEmbeddedDestinationsReportPhpOverridesWithoutOfferingSettingsEdits(): void
    {
        $page = $this->kirby->site()->createChild([
            'slug' => 'continue',
            'template' => 'default',
        ]);
        $this->kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.settings' => [
                'uiMode' => 'embedded',
                'successDestination' => 'http://example.test/complete',
                'cancelDestination' => '//unused.example/cart',
                'returnDestination' => self::uuidString($page),
            ],
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_live_local_diagnostics',
        ]]);
        $this->kirby->impersonate('kirby');

        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());
        $this->assertArrayNotHasKey('cancelDestination', $checks);
        $this->assertSame('destination.invalidPhp', $checks['successDestination']->messageKey());
        $this->assertSame(['checkout'], $checks['successDestination']->affectedOperations());
        $this->assertSame('destination.fallbackPhp', $checks['returnDestination']->messageKey());
        $this->assertSame([], $checks['returnDestination']->affectedOperations());

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([], $attention['successDestination']['buttons']);
        $this->assertSame([], $attention['returnDestination']['buttons']);
    }

    public function testReportsAnUnsafeSiteUrlOnceEvenWithExternalDestinations(): void
    {
        $this->kirby = $this->kirby->clone([
            'urls' => ['index' => 'http://store.test'],
            'options' => [
                'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_live_local_diagnostics',
                'programmatordev.stripe-checkout.settings' => [
                    'successDestination' => 'https://example.test/complete',
                    'cancelDestination' => 'https://example.test/cart',
                ],
            ],
        ]);
        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());

        $this->assertSame(DiagnosticStatus::Fail, $checks['siteUrl']->status());
        $this->assertSame(['checkout'], $checks['siteUrl']->affectedOperations());
        $this->assertArrayNotHasKey('successDestination', $checks);
        $this->assertArrayNotHasKey('cancelDestination', $checks);
    }

    public function testRendersTheLatestSanitizedRemoteReportWithoutRunningIt(): void
    {
        $this->configureRemoteDiagnostics();
        $diagnosticReport = new DiagnosticReport(
            checkedAt: new DateTimeImmutable('2026-11-15T12:00:00Z'),
            checks: [new DiagnosticCheck(
                code: 'stripeAccount',
                status: DiagnosticStatus::Pass,
                messageKey: 'stripeAccount.ready',
                context: [
                    'configuredMode' => 'test',
                    'providerMode' => 'test',
                ],
            )],
        );
        (new RuntimeFactory($this->kirby))->diagnosticReportStore()->write($diagnosticReport);

        $response = DiagnosticsPresenter::present($this->kirby);
        $sections = array_column($response['sections'], null, 'name');
        $items = array_column($sections['stripe']['items'], null, 'id');
        $summary = array_column($response['summary']['reports'], null, 'value');

        $this->assertSame(
            '2026-11-15 12:00 UTC',
            $items['remote-summary']['info'],
        );
        $this->assertSame(
            'Connected in test mode',
            $items['remote-stripeAccount']['info'],
        );
        $this->assertSame(
            'Ready',
            $summary['Stripe account']['label'],
        );
    }

    public function testDoesNotShowRemoteReadinessForAnotherStripeConfiguration(): void
    {
        $this->configureRemoteDiagnostics();
        $diagnosticReport = new DiagnosticReport(
            checkedAt: new DateTimeImmutable('2026-11-15T12:00:00Z'),
            checks: [
                new DiagnosticCheck(
                    code: 'stripeAccount',
                    status: DiagnosticStatus::Pass,
                    messageKey: 'stripeAccount.ready',
                ),
                new DiagnosticCheck(
                    code: 'stripeWebhook',
                    status: DiagnosticStatus::Pass,
                    messageKey: 'stripeWebhook.ready',
                ),
            ],
        );
        (new RuntimeFactory($this->kirby))->diagnosticReportStore()->write($diagnosticReport);
        $summary = array_column(DiagnosticsPresenter::present($this->kirby)['summary']['reports'], 'label', 'value');
        $this->assertSame('Ready', $summary['Stripe account']);
        $this->assertSame('Ready', $summary['Webhooks']);

        $configurationChanges = [
            'live mode' => ['options' => ['programmatordev.stripe-checkout.stripe.secretKey' => 'sk_live_local_diagnostics']],
            'another credential in test mode' => ['options' => ['programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_rotated_diagnostics']],
            'missing credential' => ['options' => ['programmatordev.stripe-checkout.stripe.secretKey' => null]],
            'another webhook URL' => ['urls' => ['index' => 'https://other-kirby-store.test']],
        ];

        foreach ($configurationChanges as $scenario => $changes) {
            $kirby = $this->kirby->clone($changes);
            $summary = array_column(DiagnosticsPresenter::present($kirby)['summary']['reports'], 'label', 'value');
            $this->assertSame('Not checked', $summary['Stripe account'], $scenario);
            $this->assertSame('Not checked', $summary['Webhooks'], $scenario);
        }
    }

    public function testPresentsTheLatestSuccessfulRunsConsistently(): void
    {
        $this->recordHousekeepingRun(HousekeepingRunStatus::Success);

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $operations = $sections['operations']['items'];

        $this->assertSame('housekeepingRun', $operations[0]['id']);
        $this->assertSame('Last housekeeping run', $operations[0]['text']);
        $this->assertSame('2026-11-15 12:56 UTC', $operations[0]['info']);
        $this->assertSame('clock', $operations[0]['image']['icon']);
        $this->assertSame('info', $operations[0]['theme']);
    }

    public function testExplainsPartialHousekeepingWhenSettingsWereUnavailable(): void
    {
        $this->recordHousekeepingRun(HousekeepingRunStatus::PartialFailure, HousekeepingErrorCode::SETTINGS_UNAVAILABLE);

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');

        $this->assertSame(
            'Partially completed at 2026-11-15 12:56 UTC. Cleanup settings were unavailable or invalid. Last success —',
            $attention['housekeepingRun']['info'],
        );
    }

    public function testPreservesAStableRemoteFailureCodeWithoutATranslation(): void
    {
        $this->configureRemoteDiagnostics();
        $diagnosticReport = new DiagnosticReport(
            checkedAt: new DateTimeImmutable('2026-11-15T12:00:00Z'),
            checks: [new DiagnosticCheck(
                code: 'stripeAccount',
                status: DiagnosticStatus::Fail,
                messageKey: 'remote.authenticationFailed',
                context: ['code' => 'diagnostics.authentication_failed'],
            )],
        );
        (new RuntimeFactory($this->kirby))->diagnosticReportStore()->write($diagnosticReport);

        $response = DiagnosticsPresenter::present($this->kirby);
        $sections = array_column($response['sections'], null, 'name');
        $stripeItems = array_column($sections['stripe']['items'], null, 'id');
        $attentionItems = array_column($sections['attention']['items'], null, 'id');

        $this->assertSame(
            '2026-11-15 12:00 UTC',
            $stripeItems['remote-summary']['info'],
        );
        $this->assertSame(
            'Stripe rejected the configured server key (diagnostics.authentication_failed)',
            $attentionItems['remote-stripeAccount']['info'],
        );
        $this->assertSame([[
            'icon' => 'open',
            'link' => 'https://dashboard.stripe.com/apikeys',
            'rel' => 'noopener noreferrer',
            'target' => '_blank',
            'title' => 'Open Stripe API keys',
            'variant' => 'filled',
        ]], $attentionItems['remote-stripeAccount']['buttons']);
    }

    public function testPresentsCompactWebhookWarningWithConfigurationAction(): void
    {
        $this->configureRemoteDiagnostics();
        $url = 'https://kirby-stripe-checkout.test/stripe-checkout/webhook';
        $diagnosticReport = new DiagnosticReport(
            checkedAt: new DateTimeImmutable('2026-11-15T12:00:00Z'),
            checks: [new DiagnosticCheck(
                code: 'stripeWebhook',
                status: DiagnosticStatus::Warning,
                messageKey: 'stripeWebhook.missing',
                context: [
                    'mode' => 'test',
                    'url' => $url,
                ],
            )],
        );
        (new RuntimeFactory($this->kirby))->diagnosticReportStore()->write($diagnosticReport);

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame('Missing in test mode', $attention['remote-stripeWebhook']['info']);
        $this->assertSame([[
            'icon' => 'open',
            'link' => 'https://dashboard.stripe.com/webhooks',
            'rel' => 'noopener noreferrer',
            'target' => '_blank',
            'title' => 'Open Stripe Webhooks',
            'variant' => 'filled',
        ]], $attention['remote-stripeWebhook']['buttons']);
    }

    public function testCheckingStorageDoesNotCreateMissingDirectories(): void
    {
        $storage = $this->kirby->root('site') . '/storage';

        $check = (new LocalDiagnostics($this->kirby))->report()->check('storageWriteAccess');

        $this->assertSame(DiagnosticStatus::Pass, $check?->status());
        $this->assertDirectoryDoesNotExist($storage);
    }

    /** @return iterable<string, array{string, bool, DiagnosticStatus}> */
    public static function readOnlyStorageDirectories(): iterable
    {
        yield 'missing plugin storage under read-only parent' => ['storage', false, DiagnosticStatus::Fail];
        yield 'writable children' => ['storage', true, DiagnosticStatus::Pass];
        yield 'read-only plugin storage' => ['storage/stripe-checkout', true, DiagnosticStatus::Fail];
        yield 'read-only order locks' => ['storage/stripe-checkout/order-locks', true, DiagnosticStatus::Fail];
    }

    #[DataProvider('readOnlyStorageDirectories')]
    public function testChecksWriteAccessWhereOperationalFilesAreStored(
        string $path,
        bool $createOrderLocks,
        DiagnosticStatus $expected,
    ): void {
        $siteRoot = $this->kirby->root('site');
        $directory = $siteRoot . '/' . $path;
        Dir::make($createOrderLocks ? $siteRoot . '/storage/stripe-checkout/order-locks' : $directory);
        chmod($directory, 0555);

        try {
            if (Dir::isWritable($directory)) {
                $this->markTestSkipped('This process can write to read-only directories.');
            }

            $check = (new LocalDiagnostics($this->kirby))->report()->check('storageWriteAccess');
            $this->assertSame($expected, $check?->status());
        } finally {
            chmod($directory, 0755);
        }
    }

    public function testReportsDependenciesIncompleteCredentialsAndInitializedSettingsLocally(): void
    {
        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Warning, $diagnosticReport->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['php']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['kirby']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['stripePhp']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['intl']->status());
        $this->assertSame(['version' => PHP_VERSION], $checks['php']->context());
        $this->assertSame(['version' => App::version()], $checks['kirby']->context());
        $this->assertSame(['version' => Stripe::VERSION], $checks['stripePhp']->context());
        $this->assertSame(['version' => INTL_ICU_VERSION], $checks['intl']->context());
        $this->assertSame(DiagnosticStatus::Pass, $checks['orderIdentity']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['webhookRoute']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['storageWriteAccess']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['configuration']->status());
        $this->assertSame(DiagnosticStatus::Warning, $checks['secretKey']->status());
        $this->assertSame(
            ['checkout', 'webhook', 'order_sync', 'housekeeping_recovery', 'remote_diagnostics'],
            $checks['secretKey']->affectedOperations(),
        );
        $this->assertSame(DiagnosticStatus::Pass, $checks['publishableKey']->status());
        $this->assertSame(DiagnosticStatus::Warning, $checks['webhookSecret']->status());
        $this->assertSame(DiagnosticStatus::Warning, $checks['currency']->status());
        $this->assertSame(['cart', 'checkout'], $checks['currency']->affectedOperations());
        $this->assertSame('destination.missing', $checks['successDestination']->messageKey());
        $this->assertSame(['checkout'], $checks['cancelDestination']->affectedOperations());
        $this->assertArrayNotHasKey('defaultRequiresShipping', $checks);
        $this->assertSame(DiagnosticStatus::Pass, $checks['hubPage']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['events']->status());
        $this->assertArrayNotHasKey('pendingPayments', $checks);
        $this->assertArrayNotHasKey('settingSources', $checks);
        $this->assertArrayNotHasKey('shippingResolver', $checks);
        $this->assertArrayNotHasKey('housekeeping', $checks);
        $this->assertArrayNotHasKey('retention', $checks);
        $this->assertArrayNotHasKey('housekeepingEligibility', $checks);
    }

    public function testReportsMissingPublishableKeyOnlyForEmbeddedCheckout(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout.settings.uiMode' => 'embedded',
        ]);
        $this->kirby = $this->environment->app();
        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());

        $this->assertSame(DiagnosticStatus::Warning, $checks['publishableKey']->status());
    }

    /** @return iterable<string, array{string, string, DiagnosticStatus, list<string>}> */
    public static function privateKeyInPublishableKeySetting(): iterable
    {
        yield 'required for Embedded' => ['embedded', 'rk_test_private', DiagnosticStatus::Fail, ['checkout']];
        yield 'pasted together with a publishable key' => ['embedded', "pk_test_browser\nrk_test_private", DiagnosticStatus::Fail, ['checkout']];
        yield 'joined credentials' => ['embedded', 'pk_test_browser,rk_test_private', DiagnosticStatus::Fail, ['checkout']];
        yield 'unused for Hosted' => ['hosted', 'rk_test_private', DiagnosticStatus::Warning, []];
    }

    /** @param list<string> $affectedOperations */
    #[DataProvider('privateKeyInPublishableKeySetting')]
    public function testReportsAPrivateKeyInThePublishableKeySettingWithoutDisclosingIt(
        string $uiMode,
        string $publishableKey,
        DiagnosticStatus $diagnosticStatus,
        array $affectedOperations,
    ): void {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout.settings.uiMode' => $uiMode,
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_server',
            'programmatordev.stripe-checkout.stripe.publishableKey' => $publishableKey,
        ]);
        $this->kirby = $this->environment->app();
        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Pass, $checks['secretKey']->status());
        $this->assertSame($diagnosticStatus, $checks['publishableKey']->status());
        $this->assertSame($affectedOperations, $checks['publishableKey']->affectedOperations());
        $this->assertStringNotContainsString('rk_test_private', json_encode($diagnosticReport->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testReportsCredentialPresenceAndModeWithoutTheirValues(): void
    {
        $secret = 'sk_test_diagnostic-private-value';
        $publishable = 'pk_test_diagnostic-public-value';
        $webhook = 'whsec_diagnostic-webhook-value';
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'stripe' => [
                    'secretKey' => $secret,
                    'publishableKey' => $publishable,
                    'webhookSecret' => $webhook,
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $encoded = json_encode($diagnosticReport->toArray(), JSON_THROW_ON_ERROR);
        $checks = $this->checks($diagnosticReport);

        $this->assertStringNotContainsString($secret, $encoded);
        $this->assertStringNotContainsString($publishable, $encoded);
        $this->assertStringNotContainsString($webhook, $encoded);
        $this->assertSame('test', $checks['secretKey']->context()['mode']);
        $this->assertSame('test', $checks['publishableKey']->context()['mode']);
        $this->assertSame([], $checks['webhookSecret']->context());
    }

    public function testInvalidConfigurationRemainsInspectable(): void
    {
        $secret = 'sk_test_diagnostic-private-value';
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => $secret],
                'settings' => ['currency' => false],
            ],
        ]);
        $this->kirby = $this->environment->app();

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $encoded = json_encode($diagnosticReport->toArray(), JSON_THROW_ON_ERROR);
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Fail, $diagnosticReport->status());
        $this->assertSame(DiagnosticStatus::Fail, $checks['configuration.settings']->status());
        $this->assertSame('configuration.type_invalid', $checks['configuration.settings']->context()['code']);
        $this->assertSame(DiagnosticStatus::Pass, $checks['secretKey']->status());
        $this->assertSame(['cart', 'checkout', 'housekeeping_recovery', 'housekeeping_deletion'], $checks['configuration.settings']->affectedOperations());
        $this->assertSame(DiagnosticStatus::Pass, $checks['hubPage']->status());
        $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['currency']->status());
        $this->assertArrayNotHasKey('defaultRequiresShipping', $checks);
        $this->assertStringNotContainsString($secret, $encoded);

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([], $attention['configuration.settings']['buttons']);
    }

    public function testUnknownOptionsDoNotAffectRuntimeOrDiagnostics(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout' => [
                'custom' => true,
                'cart' => ['enabld' => false],
                'settings' => ['currency' => 'EUR'],
                'products.fields.prce' => 'salePrice',
            ],
            'programmatordev.stripe-checkout.settings.cleanupIncompleteOrder' => false,
        ]]);
        $runtimeFactory = new RuntimeFactory($kirby);
        $settings = $runtimeFactory->settings();

        $this->assertNotNull($runtimeFactory->cart());
        $this->assertSame('EUR', $settings->currency());
        $this->assertTrue($settings->cleanupIncompleteOrders());
        $this->assertFalse($settings->setting('cleanupIncompleteOrders')?->isLocked());
        $this->assertSame(DiagnosticStatus::Pass, (new LocalDiagnostics($kirby))->report()->check('configuration')?->status());
    }

    public function testDiagnosticsAndRuntimeUseKirbysEffectiveSettingInEitherOrder(): void
    {
        $options = [
            'programmatordev.stripe-checkout' => ['settings' => ['currency' => 'EUR']],
            'programmatordev.stripe-checkout.settings.currency' => 'GBP',
        ];
        $configurations = [$options, array_reverse($options)];

        foreach ($configurations as $configuration) {
            $kirby = $this->kirby->clone(['options' => $configuration]);
            $this->assertSame('GBP', $kirby->option('programmatordev.stripe-checkout.settings.currency'));
            $this->assertSame('GBP', (new RuntimeFactory($kirby))->settings()->currency());

            $checks = $this->checks((new LocalDiagnostics($kirby))->report());
            $this->assertSame(DiagnosticStatus::Pass, $checks['configuration']->status());
            $this->assertSame(DiagnosticStatus::Pass, $checks['currency']->status());
        }
    }

    public function testTranslationRegistrationAndDiagnosticsUseKirbysMergedOverrides(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout' => ['translations' => ['en' => [
                'area.label' => 'Tickets',
                'cart.configuration_invalid' => 'Store unavailable.',
            ]]],
            'programmatordev.stripe-checkout.translations' => ['en' => [
                'cart.configuration_invalid' => 'Please try later.',
            ]],
        ]]);

        $this->assertSame('Tickets', $kirby->translation('en')->get(Catalogue::PREFIX . 'area.label'));
        $this->assertSame('Please try later.', Catalogue::translate('cart.configuration_invalid', $kirby));
        $this->assertSame(DiagnosticStatus::Pass, (new LocalDiagnostics($kirby))->report()->check('configuration')?->status());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function replacedProductMappings(): iterable
    {
        yield 'nested name' => [['fields' => ['name' => 'customTitle']]];
        yield 'dotted name' => [['fields.name' => 'customTitle']];
    }

    /** @param array<string, mixed> $products */
    #[DataProvider('replacedProductMappings')]
    public function testProductAndDiagnosticsUseOnlyKirbysEffectiveFieldMappings(array $products): void
    {
        $kirby = $this->kirby->clone(['options' => ['programmatordev.stripe-checkout' => [
            'settings' => ['currency' => 'EUR'],
            'products' => $products,
            'products.fields' => ['description' => null],
        ]]]);
        $kirby->impersonate('kirby');
        $page = $kirby->site()->createChild([
            'slug' => 'book',
            'template' => 'default',
            'content' => [
                'title' => 'Book',
                'customTitle' => 'Ignored title',
                'description' => 'Hidden description',
                'price' => '10.00',
            ],
        ])->changeStatus('listed');

        $this->assertSame('title', $kirby->option('programmatordev.stripe-checkout.products.fields.name', 'title'));
        $product = (new RuntimeFactory($kirby))->product($page->id());
        $this->assertSame('Book', $product->name());
        $this->assertNull($product->description());
        $this->assertSame(DiagnosticStatus::Pass, (new LocalDiagnostics($kirby))->report()->check('configuration')?->status());
    }

    /** @return iterable<string, array{mixed, string, list<string>}> */
    public static function malformedOptionGroups(): iterable
    {
        yield 'Cart' => [['cart' => false], 'cart', ['cart']];
        yield 'Stripe' => [['stripe' => false], 'stripe', ['checkout', 'webhook', 'order_sync', 'housekeeping_recovery', 'remote_diagnostics']];
        yield 'housekeeping' => [['housekeeping' => false], 'housekeeping', ['checkout', 'webhook', 'order_sync', 'housekeeping']];
        yield 'plugin' => [false, 'programmatordev.stripe-checkout', ['cart', 'checkout', 'webhook', 'order_sync', 'housekeeping', 'remote_diagnostics']];
    }

    /** @param list<string> $affectedOperations */
    #[DataProvider('malformedOptionGroups')]
    public function testReportsAMalformedOptionGroupOnceWithItsAffectedOperations(
        mixed $options,
        string $path,
        array $affectedOperations,
    ): void {
        $kirby = $this->kirby->clone(['options' => ['programmatordev.stripe-checkout' => $options]]);
        $diagnosticReport = (new LocalDiagnostics($kirby))->report();
        $failures = array_filter(
            $diagnosticReport->checks(),
            static fn(DiagnosticCheck $check): bool => $check->messageKey() === 'configuration.invalid',
        );

        $this->assertCount(1, $failures);
        $failure = reset($failures);
        $this->assertSame($path, $failure->context()['path']);
        $this->assertSame($affectedOperations, $failure->affectedOperations());
        $this->assertSame(DiagnosticStatus::Pass, $diagnosticReport->check('hubPage')?->status());
    }

    public function testDiagnosticsDistinguishBatchSizeFromSchedulingNewDeliveries(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.housekeeping.batchSize' => 0,
            'programmatordev.stripe-checkout.housekeeping.lifecycleDeliveryPayloadRetentionDays' => 0,
        ]]);
        $checks = $this->checks((new LocalDiagnostics($kirby))->report());

        $this->assertSame('housekeeping.batchSize', $checks['configuration.housekeeping']->context()['path']);
        $this->assertSame(['housekeeping'], $checks['configuration.housekeeping']->affectedOperations());
        $retention = $checks['configuration.lifecycleDeliveryPayloadRetentionDays'];
        $this->assertSame('housekeeping.lifecycleDeliveryPayloadRetentionDays', $retention->context()['path']);
        $this->assertSame(['checkout', 'webhook', 'order_sync', 'housekeeping_recovery'], $retention->affectedOperations());
    }

    public function testMissingServerKeyAffectsTheCartWithStripePrices(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.settings.priceSource' => 'stripe',
            'programmatordev.stripe-checkout.settings.currency' => 'EUR',
        ]]);
        $checks = $this->checks((new LocalDiagnostics($kirby))->report());

        $this->assertContains('cart', $checks['secretKey']->affectedOperations());
    }

    public function testInvalidServerKeyDoesNotHideMissingCheckoutDestinations(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.settings.priceSource' => 'stripe',
            'programmatordev.stripe-checkout.settings.currency' => 'EUR',
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_one two',
        ]]);
        $kirby->impersonate('kirby');
        $checks = $this->checks((new LocalDiagnostics($kirby))->report());

        $this->assertSame('stripe.secretKey', $checks['configuration.secretKey']->context()['path']);
        $this->assertContains('cart', $checks['configuration.secretKey']->affectedOperations());
        $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['secretKey']->status());
        $this->assertArrayNotHasKey('prices', $checks);
        $this->assertSame('destination.missing', $checks['successDestination']->messageKey());
        $this->assertSame('destination.missing', $checks['cancelDestination']->messageKey());
    }

    public function testInvalidBrowserAndSigningKeysDoNotHideTheServerKeyOrExposeCredentials(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_private',
            'programmatordev.stripe-checkout.stripe.publishableKey' => ' pk_test_private',
            'programmatordev.stripe-checkout.stripe.webhookSecret' => ' whsec_private',
        ]]);
        $diagnosticReport = (new LocalDiagnostics($kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Pass, $checks['secretKey']->status());
        $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['publishableKey']->status());
        $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['webhookSecret']->status());
        $this->assertSame(['checkout'], $checks['configuration.publishableKey']->affectedOperations());
        $this->assertSame(['checkout', 'webhook'], $checks['configuration.webhookSecret']->affectedOperations());
        $this->assertStringNotContainsString('private', json_encode($diagnosticReport->toArray(), JSON_THROW_ON_ERROR));
        $sections = array_column(DiagnosticsPresenter::present($kirby)['sections'], null, 'name');
        $this->assertSame('stripe-checkout/diagnostics/run', $sections['stripe']['action']['dialog'] ?? null);
    }

    public function testDiagnosticsDistinguishCartPricingFromOrderNumberFormatting(): void
    {
        $kirby = $this->kirby->clone(['options' => ['programmatordev.stripe-checkout' => [
            'settings.currency' => 'EUR',
            'products.resolver' => 'invalid',
            'shipping.resolver' => 'invalid',
            'orders.numberFormatter' => 'invalid',
        ]]]);
        $checks = $this->checks((new LocalDiagnostics($kirby))->report());

        $this->assertSame(['cart', 'checkout'], $checks['configuration.products']->affectedOperations());
        $this->assertSame(['cart', 'checkout'], $checks['configuration.shipping']->affectedOperations());
        $this->assertSame(['checkout'], $checks['configuration.orders']->affectedOperations());
    }

    public function testReportsBothAnInvalidRendererAndTheShippingErrorBlockingCheckout(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.cart.renderer' => 'invalid',
            'programmatordev.stripe-checkout.settings.shippingZones' => [['name' => 'World']],
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_server',
        ]]);
        $runtimeFactory = new RuntimeFactory($kirby);

        try {
            $runtimeFactory->checkoutConfiguration();
            $this->fail('Checkout needs a valid shipping zone.');
        } catch (ConfigurationException $error) {
            $this->assertSame('settings.shippingZones.0.scope', $error->path());
        }

        $diagnosticReport = (new LocalDiagnostics($kirby))->report();
        $renderer = $diagnosticReport->check('configuration.cartRenderer');
        $settings = $diagnosticReport->check('configuration.settings');
        $this->assertSame('cart.renderer', $renderer?->context()['path']);
        $this->assertSame(['cart_html'], $renderer->affectedOperations());
        $this->assertSame('settings.shippingZones.0.scope', $settings?->context()['path']);
        $this->assertSame(['cart', 'checkout', 'housekeeping_recovery', 'housekeeping_deletion'], $settings->affectedOperations());
        $this->assertSame(DiagnosticStatus::NotVerifiable, $diagnosticReport->check('currency')?->status());

        $response = DiagnosticsPresenter::present($kirby);
        $summary = array_column($response['summary']['reports'], 'label', 'value');
        $this->assertSame('Failed (2 issues)', $summary['Checkout setup']);
    }

    public function testMismatchedBrowserKeyDoesNotHideMissingDestinationsOrCatalogueHealth(): void
    {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.settings' => [
                'uiMode' => 'embedded',
                'priceSource' => 'stripe',
                'currency' => 'EUR',
            ],
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_server',
            'programmatordev.stripe-checkout.stripe.publishableKey' => 'pk_live_browser',
        ]]);
        $kirby->impersonate('kirby');
        $diagnosticReport = (new LocalDiagnostics($kirby))->report();

        $this->assertSame('configuration.credential_mode_mismatch', $diagnosticReport->check('publishableKey')?->context()['code']);
        $this->assertSame('destination.missing', $diagnosticReport->check('returnDestination')?->messageKey());
        $this->assertSame('prices.empty', $diagnosticReport->check('prices')?->messageKey());
    }

    public function testInvalidCartRendererDoesNotHideCheckoutOrStripeReadiness(): void
    {
        $this->kirby = $this->kirby->clone(['options' => ['programmatordev.stripe-checkout' => [
            'stripe' => [
                'secretKey' => 'sk_test_private',
                'webhookSecret' => 'whsec_test_hook',
            ],
            'settings' => [
                'currency' => 'EUR',
                'successDestination' => '/thanks',
                'cancelDestination' => '/cart',
            ],
            'cart' => ['renderer' => 'invalid'],
        ]]]);
        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());

        $this->assertSame('cart.renderer', $checks['configuration.cartRenderer']->context()['path']);
        $this->assertSame(['cart_html'], $checks['configuration.cartRenderer']->affectedOperations());
        $this->assertSame(DiagnosticStatus::Pass, $checks['secretKey']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['currency']->status());
        $this->assertSame(DiagnosticStatus::Pass, $checks['successDestination']->status());

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $this->assertSame('stripe-checkout/diagnostics/run', $sections['stripe']['action']['dialog'] ?? null);
    }

    /** @return iterable<string, array{string, string, string, list<string>}> */
    public static function invalidOptionsWithMismatchedKeys(): iterable
    {
        yield 'Cart switch' => ['cart.enabled', 'off', 'configuration.cart', ['cart']];
        yield 'Cart renderer' => ['cart.renderer', 'invalid', 'configuration.cartRenderer', ['cart_html']];
        yield 'store currency' => ['settings.currency', 'XXX', 'configuration.settings', ['cart', 'checkout', 'housekeeping_recovery', 'housekeeping_deletion']];
    }

    /** @param list<string> $affectedOperations */
    #[DataProvider('invalidOptionsWithMismatchedKeys')]
    public function testInvalidOptionsDoNotHideMismatchedCheckoutKeys(
        string $path,
        string $value,
        string $check,
        array $affectedOperations,
    ): void {
        $kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.' . $path => $value,
            'programmatordev.stripe-checkout.settings.uiMode' => 'embedded',
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_server',
            'programmatordev.stripe-checkout.stripe.publishableKey' => 'pk_live_browser',
        ]]);
        $checks = $this->checks((new LocalDiagnostics($kirby))->report());

        $this->assertSame($path, $checks[$check]->context()['path']);
        $this->assertSame($affectedOperations, $checks[$check]->affectedOperations());
        $this->assertSame(DiagnosticStatus::Fail, $checks['publishableKey']->status());
        $this->assertSame('configuration.credential_mode_mismatch', $checks['publishableKey']->context()['code']);
        $this->assertSame(['checkout'], $checks['publishableKey']->affectedOperations());
        $this->assertSame(DiagnosticStatus::Pass, $checks['secretKey']->status());
    }

    public function testMissingSettingsPageIsReportedEvenWithAnInvalidOption(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout.cart.renderer' => 'invalid'],
            hooks: ['page.create:before' => function (Page $page): void {
                if ($page instanceof StripeCheckoutPage) {
                    throw new RuntimeException('Settings storage unavailable.');
                }
            }],
        );
        $this->kirby = $this->environment->app();
        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());

        $this->assertSame('cart.renderer', $checks['configuration.cartRenderer']->context()['path']);
        $this->assertSame('hubPage.missing', $checks['hubPage']->messageKey());
        $this->assertSame(['panel', 'checkout', 'housekeeping_recovery', 'housekeeping_deletion'], $checks['hubPage']->affectedOperations());
    }

    public function testReportsConfiguredStoreDefaultsLocally(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'settings' => [
                    'currency' => 'EUR',
                    'defaultRequiresShipping' => false,
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();
        $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());
        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $visibleIds = [];

        foreach ($sections as $section) {
            $visibleIds = [...$visibleIds, ...array_column($section['items'], 'id')];
        }

        $this->assertSame(DiagnosticStatus::Pass, $checks['currency']->status());
        $this->assertArrayNotHasKey('defaultRequiresShipping', $checks);
        $this->assertNotContains('currency', $visibleIds);
        $this->assertNotContains('defaultRequiresShipping', $visibleIds);
    }

    public function testDoesNotPresentAnUnloadedTaxCodeCatalogueAsAnIssue(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => 'sk_test_tax_diagnostics'],
                'settings' => [
                    'automaticTax' => true,
                    'currency' => 'EUR',
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $check = $diagnosticReport->check('taxCodes');
        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $visibleIds = array_merge(...array_map(
            static fn(array $section): array => array_column($section['items'], 'id'),
            array_values($sections),
        ));

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Pass, $check->status());
        $this->assertSame('taxCodes.empty', $check->messageKey());
        $this->assertNotContains('taxCodes', $visibleIds);
    }

    public function testDoesNotPresentAnUnloadedStripePriceCatalogueAsAnIssue(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => 'sk_test_price_diagnostics'],
                'settings' => [
                    'currency' => 'EUR',
                    'priceSource' => 'stripe',
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $check = $diagnosticReport->check('prices');
        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $visibleIds = array_merge(...array_map(
            static fn(array $section): array => array_column($section['items'], 'id'),
            array_values($sections),
        ));

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Pass, $check->status());
        $this->assertSame('prices.empty', $check->messageKey());
        $this->assertNotContains('prices', $visibleIds);
    }

    public function testFailedTaxCodeRefreshProvidesAnExplicitRecoveryAction(): void
    {
        $secretKey = 'sk_test_failed_tax_diagnostics';
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => $secretKey],
                'settings' => [
                    'automaticTax' => true,
                    'currency' => 'EUR',
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $stripeConfiguration = $runtimeFactory->stripeServerConfiguration();
        $this->kirby->cache('programmatordev.stripe-checkout.taxCodes')->set(
            $stripeConfiguration->secretKeyFingerprint('tax-codes'),
            [
                'failedAt' => 1_763_208_000,
                'items' => [],
                'refreshedAt' => null,
            ],
        );

        $check = (new LocalDiagnostics($this->kirby))->report()->check('taxCodes');
        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Warning, $check->status());
        $this->assertSame('taxCodes.failed', $check->messageKey());
        $this->assertSame('Refresh failed 2025-11-15 12:00 UTC; using 0 cached from —', $attention['taxCodes']['info']);
        $this->assertSame([[
            'endpoint' => 'stripe-checkout/diagnostics/tax-codes/refresh',
            'icon' => 'refresh',
            'successMessage' => 'Tax Codes refreshed.',
            'title' => 'Refresh Tax Codes',
            'variant' => 'filled',
        ]], $attention['taxCodes']['buttons']);
    }

    public function testReportsPageSlugSettingsThatWouldChangeOrderUuids(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'content.uuid' => 'uuid-v4',
            'slugs.maxlength' => 16,
        ]);
        $this->kirby = $this->environment->app();
        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Fail, $diagnosticReport->status());
        $this->assertSame(DiagnosticStatus::Fail, $checks['orderIdentity']->status());
        $this->assertSame('orderIdentity.incompatible', $checks['orderIdentity']->messageKey());
    }

    public function testReportsDisabledContentUuidsWithoutFlaggingSavedDestinations(): void
    {
        $page = $this->kirby->site()->createChild([
            'slug' => 'confirmation',
            'template' => 'default',
        ])->changeStatus('unlisted');
        (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'successDestination' => self::uuidString($page),
            'cancelDestination' => '/cart',
        ]);
        $this->kirby = $this->kirby->clone(['options' => ['content.uuid' => false]]);

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Fail, $diagnosticReport->status());
        $this->assertSame(DiagnosticStatus::Fail, $checks['orderIdentity']->status());
        $this->assertSame('orderIdentity.disabled', $checks['orderIdentity']->messageKey());
        $this->assertArrayNotHasKey('successDestination', $checks);
        $this->assertArrayNotHasKey('cancelDestination', $checks);
    }

    public function testDoesNotInvokeACustomUuidGeneratorDuringDiagnostics(): void
    {
        $calls = 0;
        $previousGenerator = Uuid::$generator;

        try {
            Uuid::$generator = static function (int $length) use (&$calls): string {
                $calls++;

                return 'custom-order-identity';
            };
            $checks = $this->checks((new LocalDiagnostics($this->kirby))->report());

            $this->assertSame(0, $calls);
            $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['orderIdentity']->status());
        } finally {
            Uuid::$generator = $previousGenerator;
        }
    }

    public function testReportsSettingsOwnershipProblemsWithoutThrowing(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: ['programmatordev.stripe-checkout.cart.renderer' => 'invalid'],
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writeDraftPage(
                    'stripe-checkout',
                    'default',
                    ['title' => 'Unrelated page'],
                );
            },
        );
        $this->kirby = $this->environment->app();

        $diagnosticReport = (new LocalDiagnostics($this->kirby))->report();
        $checks = $this->checks($diagnosticReport);

        $this->assertSame(DiagnosticStatus::Fail, $diagnosticReport->status());
        $this->assertSame('cart.renderer', $checks['configuration.cartRenderer']->context()['path']);
        $this->assertSame(DiagnosticStatus::NotVerifiable, $checks['currency']->status());
        $this->assertSame(DiagnosticStatus::Fail, $checks['hubPage']->status());
        $this->assertSame('persistence.model_mismatch', $checks['hubPage']->context()['code']);
        $this->assertSame('stripe-checkout', $checks['hubPage']->context()['path']);
        $this->assertSame(['panel', 'cart', 'checkout', 'housekeeping_recovery', 'housekeeping_deletion'], $checks['hubPage']->affectedOperations());
    }

    public function testReportsFailedEvents(): void
    {
        $checkedAt = new DateTimeImmutable('2026-10-24T12:00:00Z');
        $createdAt = $checkedAt->modify('-8 days');
        $orderCreationContext = new OrderCreationContext(
            uuid: 'diagnostic-order',
            orderNumber: 'ORDER-DIAGNOSTIC',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [OrderFixture::lineItem()],
        );
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create($orderCreationContext, $createdAt),
            createdAt: $createdAt,
        );
        $orderPageStore->update($orderCreationContext->pageUuid(), static function (array $data) use ($createdAt): array {
            $data['events'] = [[
                'id' => 'evt_diagnostic',
                'type' => 'checkout.session.completed',
                'createdAt' => $createdAt->getTimestamp(),
                'resourceId' => 'cs_diagnostic',
                'status' => 'failed',
                'attempts' => 1,
                'lastAttemptAt' => OrderData::timestamp($createdAt),
                'errorCode' => CheckoutErrorCode::SESSION_UNAVAILABLE,
            ]];

            return $data;
        });

        $checks = $this->checks((new LocalDiagnostics($this->kirby, $checkedAt))->report());

        $this->assertSame(DiagnosticStatus::Warning, $checks['events']->status());
        $this->assertSame('events.failed', $checks['events']->messageKey());
        $this->assertSame('0', $checks['events']->context()['pending']);
        $this->assertSame('1', $checks['events']->context()['failed']);
        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([[
            'icon' => 'cart',
            'link' => $this->kirby->panel()->url('stripe-checkout') . '?tab=orders&attention=failed_events',
            'title' => 'View affected orders',
            'variant' => 'filled',
        ]], $attention['events']['buttons']);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function pendingHookDeliveries(): iterable
    {
        yield 'not started' => [0, '1', '0'];
        yield 'attempted without a recorded outcome' => [1, '0', '1'];
    }

    #[DataProvider('pendingHookDeliveries')]
    public function testPendingOperationalRecordsRequireAttentionWithoutFailedOnlyLinks(
        int $attempts,
        string $notStarted,
        string $unconfirmed,
    ): void {
        $createdAt = new DateTimeImmutable('2026-10-24T12:00:00Z');
        $orderCreationContext = new OrderCreationContext(
            uuid: 'pending-diagnostic-order',
            orderNumber: 'ORDER-PENDING-DIAGNOSTIC',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [OrderFixture::lineItem()],
        );
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create($orderCreationContext, $createdAt),
            createdAt: $createdAt,
        );
        $orderPageStore->update($orderCreationContext->pageUuid(), static function (array $data) use ($createdAt, $attempts): array {
            $deliveries = array_map(
                OrderData::map(...),
                OrderData::list($data['lifecycleDeliveries'] ?? []),
            );
            $delivery = HookDeliveryLedger::pending(
                HookDeliveryLedger::event(
                    $data,
                    [],
                    LifecycleEventType::OrderCreated,
                    HookDeliveryLedger::nextRevision($deliveries),
                ),
                30,
                $createdAt,
            );
            $delivery['attempts'] = $attempts;
            $delivery['lastAttemptAt'] = $attempts > 0 ? OrderData::timestamp($createdAt) : null;
            $deliveries[] = $delivery;
            $data['lifecycleDeliveries'] = $deliveries;
            $data['events'] = [[
                'id' => 'evt_pending_diagnostic',
                'type' => 'checkout.session.completed',
                'createdAt' => $createdAt->getTimestamp(),
                'resourceId' => 'cs_pending_diagnostic',
                'status' => 'pending',
                'attempts' => 1,
                'lastAttemptAt' => OrderData::timestamp($createdAt),
                'errorCode' => null,
            ]];

            return $data;
        });

        $diagnosticReport = (new LocalDiagnostics($this->kirby, $createdAt))->report();
        $eventCheck = $diagnosticReport->check('events');
        $lifecycleCheck = $diagnosticReport->check('lifecycle');

        $this->assertNotNull($eventCheck);
        $this->assertSame(DiagnosticStatus::Warning, $eventCheck->status());
        $this->assertSame('events.summary', $eventCheck->messageKey());
        $this->assertSame('1', $eventCheck->context()['pending']);
        $this->assertSame('0', $eventCheck->context()['failed']);
        $this->assertNotNull($lifecycleCheck);
        $this->assertSame(DiagnosticStatus::Warning, $lifecycleCheck->status());
        $this->assertSame('lifecycle.summary', $lifecycleCheck->messageKey());
        $this->assertSame('1', $lifecycleCheck->context()['pending']);
        $this->assertSame($notStarted, $lifecycleCheck->context()['notStarted']);
        $this->assertSame($unconfirmed, $lifecycleCheck->context()['unconfirmed']);
        $this->assertSame('0', $lifecycleCheck->context()['failed']);

        $sections = array_column(DiagnosticsPresenter::present($this->kirby)['sections'], null, 'name');
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([], $attention['events']['buttons']);
        $this->assertSame([], $attention['lifecycle']['buttons']);
    }

    public function testReportsInvalidChildrenWhileSummarizingValidOrders(): void
    {
        $checkedAt = new DateTimeImmutable('2026-10-24T12:00:00Z');
        $createdAt = $checkedAt->modify('-8 days');
        $orderCreationContext = new OrderCreationContext(
            uuid: 'valid-diagnostic-order',
            orderNumber: 'ORDER-VALID-DIAGNOSTIC',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [OrderFixture::lineItem()],
        );
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create($orderCreationContext, $createdAt),
            createdAt: $createdAt,
        );
        $this->environment->workspace()->writeDraftPage(
            'stripe-checkout-orders/invalid-diagnostic-order',
            'default',
            ['title' => 'Invalid diagnostic order'],
        );

        $checks = $this->checks((new LocalDiagnostics($this->kirby, $checkedAt))->report());

        $this->assertSame(DiagnosticStatus::Fail, $checks['orders']->status());
        $this->assertSame('1', $checks['orders']->context()['count']);
    }

    private function recordHousekeepingRun(HousekeepingRunStatus $housekeepingRunStatus, ?string $errorCode = null): void
    {
        $attemptedAt = new DateTimeImmutable('2026-11-15T12:55:00Z');
        $housekeepingRunOutcome = new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt,
            completedAt: $attemptedAt->modify('+1 minute'),
            status: $housekeepingRunStatus,
            selectedOrders: 0,
            processedOrders: 0,
            prunedDeliveries: 0,
            deletedOrders: 0,
            recoveredOrders: 0,
            failedOrders: 0,
            errorCode: $errorCode,
        );
        (new HousekeepingStateStore($this->kirby))->write(
            (new HousekeepingState())->withOutcome($housekeepingRunOutcome),
        );
    }

    private function configureRemoteDiagnostics(): void
    {
        $this->kirby = $this->kirby->clone(['options' => [
            'programmatordev.stripe-checkout.stripe.secretKey' => 'sk_test_local_diagnostics',
            'programmatordev.stripe-checkout.stripe.webhookSecret' => 'whsec_local_diagnostics',
            // Kirby's default prefix varies with the site URL. Keep the same entry to exercise the plugin's scope check.
            'cache.programmatordev.stripe-checkout.diagnostics' => ['prefix' => 'local-diagnostics-test'],
        ]]);
        $this->kirby->impersonate('kirby');
    }

    /** @return array<string, DiagnosticCheck> */
    private function checks(DiagnosticReport $diagnosticReport): array
    {
        $checks = [];

        foreach ($diagnosticReport->checks() as $check) {
            $checks[$check->code()] = $check;
        }

        return $checks;
    }
}
