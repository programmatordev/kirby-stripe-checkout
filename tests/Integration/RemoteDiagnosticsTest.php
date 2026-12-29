<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\Cache\MemoryCache;
use Kirby\Cache\NullCache;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticsErrorCode;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticStatus;
use ProgrammatorDev\StripeCheckout\Diagnostics\Exception\DiagnosticsException;
use ProgrammatorDev\StripeCheckout\Diagnostics\Internal\DiagnosticReportStore;
use ProgrammatorDev\StripeCheckout\Diagnostics\RemoteDiagnostics;
use ProgrammatorDev\StripeCheckout\Stripe\Diagnostics\WebhookEndpointRecord;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\FakeDiagnosticsGateway;
use Stripe\Util\ApiVersion;

final class RemoteDiagnosticsTest extends KirbyTestCase
{
    private const WEBHOOK_URL = 'https://kirby-stripe-checkout.test/stripe-checkout/webhook';
    private const REPORT_SCOPE = 'remote-diagnostics-test';

    public function testCachesASanitizedPassingReportForOneWildcardEndpoint(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->webhookEndpoints = [new WebhookEndpointRecord(
            endpointId: 'we_test',
            url: 'HTTPS://KIRBY-STRIPE-CHECKOUT.TEST:443/stripe-checkout/webhook/',
            enabledEvents: ['*'],
            liveMode: false,
            apiVersion: ApiVersion::CURRENT,
            status: 'enabled',
        )];
        $remoteDiagnostics = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test);

        $diagnosticReport = $remoteDiagnostics->run(new DateTimeImmutable('2026-10-23T10:15:00Z'));
        $latest = $remoteDiagnostics->latest();

        $this->assertSame(DiagnosticStatus::Pass, $diagnosticReport->status());
        $this->assertNotNull($latest);
        $this->assertSame($diagnosticReport->toArray(), $latest->toArray());
        $encoded = json_encode($latest->toArray(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('we_test', $encoded);
    }

    public function testMissingLiveEndpointFailsWhileMissingTestEndpointWarns(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Live;
        $liveReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Live)->run();
        $liveCheck = $liveReport->check('stripeWebhook');

        $this->assertNotNull($liveCheck);
        $this->assertSame(DiagnosticStatus::Fail, $liveCheck->status());
        $this->assertSame(['webhook'], $liveCheck->affectedOperations());

        $fakeDiagnosticsGateway->accountMode = CredentialMode::Test;
        $testReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test)->run();
        $testCheck = $testReport->check('stripeWebhook');

        $this->assertNotNull($testCheck);
        $this->assertSame(DiagnosticStatus::Warning, $testCheck->status());
        $this->assertSame([], $testCheck->affectedOperations());
    }

    public function testDuplicateExactEndpointsWarnAndUnrelatedEndpointsAreIgnored(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->webhookEndpoints = [
            $this->endpoint('we_first'),
            $this->endpoint('we_second'),
            new WebhookEndpointRecord(
                endpointId: 'we_unrelated',
                url: 'https://kirby-stripe-checkout.test/other',
                enabledEvents: ['checkout.session.completed'],
                liveMode: false,
                apiVersion: null,
                status: 'disabled',
            ),
        ];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Warning, $check->status());
        $this->assertSame('stripeWebhook.duplicate', $check->messageKey());
        $this->assertSame('2', $check->context()['matches']);
    }

    public function testValidLiveEndpointWithAnIncompleteDuplicateWarns(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Live;
        $fakeDiagnosticsGateway->webhookEndpoints = [
            new WebhookEndpointRecord(
                endpointId: 'we_valid',
                url: self::WEBHOOK_URL,
                enabledEvents: ['*'],
                liveMode: true,
                apiVersion: ApiVersion::CURRENT,
                status: 'enabled',
            ),
            new WebhookEndpointRecord(
                endpointId: 'we_incomplete',
                url: self::WEBHOOK_URL,
                enabledEvents: ['checkout.session.completed'],
                liveMode: true,
                apiVersion: null,
                status: 'enabled',
            ),
        ];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Live)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Warning, $check->status());
        $this->assertSame('stripeWebhook.duplicate', $check->messageKey());
        $this->assertSame([], $check->affectedOperations());
        $this->assertSame('2', $check->context()['matches']);
        $this->assertSame('1', $check->context()['apiVersionMismatches']);
        $this->assertStringContainsString('refund.created', $check->context()['missingEvents']);
    }

    public function testIncompleteLiveEndpointReportsMissingConfiguration(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Live;
        $fakeDiagnosticsGateway->webhookEndpoints = [new WebhookEndpointRecord(
            endpointId: 'we_live',
            url: self::WEBHOOK_URL,
            enabledEvents: ['checkout.session.completed'],
            liveMode: true,
            apiVersion: null,
            status: 'enabled',
        )];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Live)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Fail, $check->status());
        $this->assertSame('stripeWebhook.incomplete', $check->messageKey());
        $this->assertSame('1', $check->context()['apiVersionMismatches']);
        $this->assertStringContainsString('refund.created', $check->context()['missingEvents']);
    }

    public function testDisabledLiveEndpointFailsConfiguration(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Live;
        $fakeDiagnosticsGateway->webhookEndpoints = [new WebhookEndpointRecord(
            endpointId: 'we_disabled',
            url: self::WEBHOOK_URL,
            enabledEvents: ['*'],
            liveMode: true,
            apiVersion: ApiVersion::CURRENT,
            status: 'disabled',
        )];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Live)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Fail, $check->status());
        $this->assertSame('stripeWebhook.incomplete', $check->messageKey());
        $this->assertSame('1', $check->context()['disabled']);
        $this->assertSame(['webhook'], $check->affectedOperations());
    }

    public function testReportsConfiguredAndProviderAccountModeMismatch(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Live;
        $fakeDiagnosticsGateway->webhookEndpoints = [new WebhookEndpointRecord(
            endpointId: 'we_live',
            url: self::WEBHOOK_URL,
            enabledEvents: ['*'],
            liveMode: true,
            apiVersion: ApiVersion::CURRENT,
            status: 'enabled',
        )];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test)->run();
        $accountCheck = $diagnosticReport->check('stripeAccount');
        $webhookCheck = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($accountCheck);
        $this->assertSame(DiagnosticStatus::Fail, $accountCheck->status());
        $this->assertSame('stripeAccount.modeMismatch', $accountCheck->messageKey());
        $this->assertSame('test', $accountCheck->context()['configuredMode']);
        $this->assertSame('live', $accountCheck->context()['providerMode']);
        $this->assertNotNull($webhookCheck);
        $this->assertSame(DiagnosticStatus::Pass, $webhookCheck->status());
    }

    public function testReportsWebhookEndpointModeMismatch(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->accountMode = CredentialMode::Test;
        $fakeDiagnosticsGateway->webhookEndpoints = [new WebhookEndpointRecord(
            endpointId: 'we_wrong_mode',
            url: self::WEBHOOK_URL,
            enabledEvents: ['*'],
            liveMode: true,
            apiVersion: ApiVersion::CURRENT,
            status: 'enabled',
        )];
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::Warning, $check->status());
        $this->assertSame('stripeWebhook.incomplete', $check->messageKey());
        $this->assertSame('1', $check->context()['modeMismatches']);
    }

    public function testRestrictedRemoteReadIsNotVerifiable(): void
    {
        $fakeDiagnosticsGateway = new FakeDiagnosticsGateway();
        $fakeDiagnosticsGateway->webhookFailure = new DiagnosticsException(DiagnosticsErrorCode::PERMISSION_DENIED);
        $diagnosticReport = $this->diagnostics($fakeDiagnosticsGateway, CredentialMode::Test)->run();
        $check = $diagnosticReport->check('stripeWebhook');

        $this->assertNotNull($check);
        $this->assertSame(DiagnosticStatus::NotVerifiable, $check->status());
        $this->assertSame('remote.permissionDenied', $check->messageKey());
    }

    public function testTreatsAnInvalidCachedReportAsMissing(): void
    {
        $cache = new MemoryCache();
        $cache->set('latest', [
            'scope' => self::REPORT_SCOPE,
            'report' => ['status' => 'pass'],
        ]);
        $diagnosticReportStore = new DiagnosticReportStore(cache: $cache, scope: self::REPORT_SCOPE);

        $this->assertNull($diagnosticReportStore->read());
    }

    public function testCompletesWhenDiagnosticCachingIsDisabled(): void
    {
        $remoteDiagnostics = new RemoteDiagnostics(
            gateway: new FakeDiagnosticsGateway(),
            store: new DiagnosticReportStore(cache: new NullCache(), scope: self::REPORT_SCOPE),
            configuredMode: CredentialMode::Test,
            canonicalWebhookUrl: self::WEBHOOK_URL,
        );

        $diagnosticReport = $remoteDiagnostics->run();

        $this->assertNotNull($diagnosticReport->check('stripeAccount'));
        $this->assertNull($remoteDiagnostics->latest());
    }

    public function testCompletesWhenDiagnosticCacheIsUnavailable(): void
    {
        $cache = new class extends NullCache {
            public function get(string $key, mixed $default = null): mixed
            {
                throw new \RuntimeException('Cache unavailable.');
            }

            public function set(string $key, mixed $value, int $minutes = 0): bool
            {
                throw new \RuntimeException('Cache unavailable.');
            }
        };
        $remoteDiagnostics = new RemoteDiagnostics(
            gateway: new FakeDiagnosticsGateway(),
            store: new DiagnosticReportStore(cache: $cache, scope: self::REPORT_SCOPE),
            configuredMode: CredentialMode::Test,
            canonicalWebhookUrl: self::WEBHOOK_URL,
        );

        $diagnosticReport = $remoteDiagnostics->run();

        $this->assertNotNull($diagnosticReport->check('stripeAccount'));
        $this->assertNull($remoteDiagnostics->latest());
    }

    private function diagnostics(FakeDiagnosticsGateway $fakeDiagnosticsGateway, CredentialMode $configuredMode): RemoteDiagnostics
    {
        return new RemoteDiagnostics(
            gateway: $fakeDiagnosticsGateway,
            store: new DiagnosticReportStore(
                cache: $this->kirby->cache('programmatordev.stripe-checkout.diagnostics'),
                scope: self::REPORT_SCOPE,
            ),
            configuredMode: $configuredMode,
            canonicalWebhookUrl: self::WEBHOOK_URL,
        );
    }

    private function endpoint(string $endpointId): WebhookEndpointRecord
    {
        return new WebhookEndpointRecord(
            endpointId: $endpointId,
            url: self::WEBHOOK_URL,
            enabledEvents: ['*'],
            liveMode: false,
            apiVersion: ApiVersion::CURRENT,
            status: 'enabled',
        );
    }
}
