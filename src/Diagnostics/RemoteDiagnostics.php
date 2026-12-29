<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Diagnostics;

use DateTimeImmutable;
use Kirby\Http\Url;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ReconciliationEvent;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Diagnostics\Exception\DiagnosticsException;
use ProgrammatorDev\StripeCheckout\Diagnostics\Internal\DiagnosticReportStore;
use ProgrammatorDev\StripeCheckout\Stripe\Diagnostics\StripeDiagnosticsGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Diagnostics\WebhookEndpointRecord;
use Stripe\Util\ApiVersion;

/** Runs explicit read-only Stripe checks and caches their sanitized result. */
final readonly class RemoteDiagnostics
{
    private const WEBHOOK_STATUS_ENABLED = 'enabled';

    public function __construct(
        private StripeDiagnosticsGatewayInterface $gateway,
        private DiagnosticReportStore $store,
        private CredentialMode $configuredMode,
        private string $canonicalWebhookUrl,
    ) {}

    public function run(?DateTimeImmutable $checkedAt = null): DiagnosticReport
    {
        $checkedAt ??= new DateTimeImmutable();
        $accountMode = null;
        $accountFailure = null;

        try {
            $accountMode = $this->gateway->accountMode();
            $accountCheck = $this->accountCheck($accountMode);
        } catch (DiagnosticsException $error) {
            $accountFailure = $error;
            $accountCheck = $this->remoteFailure('stripeAccount', $error);
        }

        // Stripe will reject every subsequent read made with the same unauthenticated credential.
        $webhookCheck = $accountFailure?->errorCode() === DiagnosticsErrorCode::AUTHENTICATION_FAILED
            ? $this->remoteFailure('stripeWebhook', $accountFailure)
            : $this->webhookCheck($accountMode);

        $diagnosticReport = new DiagnosticReport($checkedAt, [
            $accountCheck,
            $webhookCheck,
        ]);
        $this->store->write($diagnosticReport);

        return $diagnosticReport;
    }

    public function latest(): ?DiagnosticReport
    {
        return $this->store->read();
    }

    private function accountCheck(CredentialMode $accountMode): DiagnosticCheck
    {
        $context = [
            'configuredMode' => $this->configuredMode->value,
            'providerMode' => $accountMode->value,
        ];

        if ($this->configuredMode !== CredentialMode::Unknown && $accountMode !== $this->configuredMode) {
            return new DiagnosticCheck(
                code: 'stripeAccount',
                status: DiagnosticStatus::Fail,
                messageKey: 'stripeAccount.modeMismatch',
                context: $context,
                affectedOperations: [
                    AffectedOperation::CHECKOUT,
                    AffectedOperation::WEBHOOK,
                    AffectedOperation::ORDER_SYNC,
                    AffectedOperation::HOUSEKEEPING_RECOVERY,
                ],
            );
        }

        return new DiagnosticCheck(
            code: 'stripeAccount',
            status: DiagnosticStatus::Pass,
            messageKey: 'stripeAccount.ready',
            context: $context,
        );
    }

    private function webhookCheck(?CredentialMode $accountMode): DiagnosticCheck
    {
        $canonicalUrl = self::normalizeWebhookUrl($this->canonicalWebhookUrl);

        if ($canonicalUrl === null) {
            return new DiagnosticCheck(
                code: 'stripeWebhook',
                status: DiagnosticStatus::Fail,
                messageKey: 'stripeWebhook.canonicalInvalid',
                context: ['url' => $this->canonicalWebhookUrl],
                affectedOperations: [AffectedOperation::WEBHOOK],
            );
        }

        try {
            $endpoints = $this->gateway->webhookEndpoints();
        } catch (DiagnosticsException $error) {
            return $this->remoteFailure('stripeWebhook', $error);
        }

        $matches = array_values(array_filter(
            $endpoints,
            static fn(WebhookEndpointRecord $webhookEndpointRecord): bool => self::normalizeWebhookUrl($webhookEndpointRecord->url()) === $canonicalUrl,
        ));
        $credentialMode = $accountMode ?? $this->configuredMode;

        if ($matches === []) {
            if ($credentialMode === CredentialMode::Unknown) {
                return new DiagnosticCheck(
                    code: 'stripeWebhook',
                    status: DiagnosticStatus::NotVerifiable,
                    messageKey: 'stripeWebhook.missingUnknownMode',
                    context: ['url' => $this->canonicalWebhookUrl],
                );
            }

            // A missing live endpoint blocks deliveries; test mode can still use local Stripe CLI forwarding.
            return new DiagnosticCheck(
                code: 'stripeWebhook',
                status: $credentialMode === CredentialMode::Live ? DiagnosticStatus::Fail : DiagnosticStatus::Warning,
                messageKey: 'stripeWebhook.missing',
                context: [
                    'mode' => $credentialMode->value,
                    'url' => $this->canonicalWebhookUrl,
                ],
                affectedOperations: $credentialMode === CredentialMode::Live ? [AffectedOperation::WEBHOOK] : [],
            );
        }

        if ($credentialMode === CredentialMode::Unknown) {
            $credentialMode = $matches[0]->liveMode() ? CredentialMode::Live : CredentialMode::Test;
        }

        $disabled = 0;
        $modeMismatches = 0;
        $apiVersionMismatches = 0;
        $missingEvents = [];
        $validEndpointCount = 0;

        foreach ($matches as $webhookEndpointRecord) {
            if ($webhookEndpointRecord->status() !== self::WEBHOOK_STATUS_ENABLED) {
                $disabled++;

                continue;
            }

            $invalid = false;

            if ($webhookEndpointRecord->liveMode() !== ($credentialMode === CredentialMode::Live)) {
                $modeMismatches++;
                $invalid = true;
            }

            // Matching the SDK's pinned version keeps webhook payloads compatible with the parser.
            // https://docs.stripe.com/api/webhook_endpoints/object#webhook_endpoint_object-api_version
            if ($webhookEndpointRecord->apiVersion() !== ApiVersion::CURRENT) {
                $apiVersionMismatches++;
                $invalid = true;
            }

            $endpointMissingEvents = $this->missingEvents($webhookEndpointRecord);

            if ($endpointMissingEvents !== []) {
                $missingEvents = array_values(array_unique([...$missingEvents, ...$endpointMissingEvents]));
                $invalid = true;
            }

            if ($invalid === false) {
                $validEndpointCount++;
            }
        }

        $context = [
            'apiVersionMismatches' => (string) $apiVersionMismatches,
            'disabled' => (string) $disabled,
            'matches' => (string) count($matches),
            'missingEvents' => $missingEvents === [] ? '—' : implode(', ', $missingEvents),
            'mode' => $credentialMode->value,
            'modeMismatches' => (string) $modeMismatches,
            'url' => $this->canonicalWebhookUrl,
        ];

        if ($validEndpointCount === 0) {
            return new DiagnosticCheck(
                code: 'stripeWebhook',
                status: $credentialMode === CredentialMode::Live ? DiagnosticStatus::Fail : DiagnosticStatus::Warning,
                messageKey: 'stripeWebhook.incomplete',
                context: $context,
                affectedOperations: $credentialMode === CredentialMode::Live ? [AffectedOperation::WEBHOOK] : [],
            );
        }

        if (count($matches) > 1) {
            return new DiagnosticCheck(
                code: 'stripeWebhook',
                status: DiagnosticStatus::Warning,
                messageKey: 'stripeWebhook.duplicate',
                context: $context,
            );
        }

        return new DiagnosticCheck(
            code: 'stripeWebhook',
            status: DiagnosticStatus::Pass,
            messageKey: 'stripeWebhook.ready',
            context: $context,
        );
    }

    /** @return list<string> */
    private function missingEvents(WebhookEndpointRecord $webhookEndpointRecord): array
    {
        $enabledEvents = $webhookEndpointRecord->enabledEvents();

        return in_array('*', $enabledEvents, true)
            ? []
            : array_values(array_diff(ReconciliationEvent::TYPES, $enabledEvents));
    }

    private function remoteFailure(string $code, DiagnosticsException $error): DiagnosticCheck
    {
        $diagnosticStatus = match ($error->errorCode()) {
            DiagnosticsErrorCode::PERMISSION_DENIED,
            DiagnosticsErrorCode::REMOTE_UNAVAILABLE => DiagnosticStatus::NotVerifiable,
            default => DiagnosticStatus::Fail,
        };
        $messageKey = match ($error->errorCode()) {
            DiagnosticsErrorCode::AUTHENTICATION_FAILED => 'remote.authenticationFailed',
            DiagnosticsErrorCode::PERMISSION_DENIED => 'remote.permissionDenied',
            DiagnosticsErrorCode::REMOTE_UNAVAILABLE => 'remote.unavailable',
            DiagnosticsErrorCode::REMOTE_REJECTED => 'remote.rejected',
            default => 'remote.incompatible',
        };
        // Only rejected credentials establish that dependent Stripe operations are unavailable.
        $affectedOperations = match (true) {
            $error->errorCode() !== DiagnosticsErrorCode::AUTHENTICATION_FAILED => [],
            $code === 'stripeAccount' => AffectedOperation::STRIPE_SERVER_OPERATIONS,
            default => [AffectedOperation::WEBHOOK, AffectedOperation::REMOTE_DIAGNOSTICS],
        };

        return new DiagnosticCheck(
            code: $code,
            status: $diagnosticStatus,
            messageKey: $messageKey,
            context: ['code' => $error->errorCode()],
            affectedOperations: $affectedOperations,
        );
    }

    private static function normalizeWebhookUrl(string $url): ?string
    {
        $parts = parse_url(Url::normalize($url));

        if ($parts === false || isset($parts['scheme'], $parts['host']) === false) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $port = $parts['port'] ?? null;
        $authority = '';

        if (isset($parts['user'])) {
            $authority = $parts['user'];

            if (isset($parts['pass'])) {
                $authority .= ':' . $parts['pass'];
            }

            $authority .= '@';
        }

        $authority .= str_contains($host, ':') ? '[' . $host . ']' : $host;

        if ($port !== null && !(($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80))) {
            $authority .= ':' . $port;
        }

        $path = isset($parts['path'])
            ? rtrim($parts['path'], '/')
            : '';
        $normalized = $scheme . '://' . $authority . $path;

        if (isset($parts['query'])) {
            $normalized .= '?' . $parts['query'];
        }

        if (isset($parts['fragment'])) {
            $normalized .= '#' . $parts['fragment'];
        }

        return $normalized;
    }
}
