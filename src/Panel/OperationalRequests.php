<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\App;
use Kirby\Panel\Response\RequestResponse;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ReconciliationOutcome;
use ProgrammatorDev\StripeCheckout\Diagnostics\DiagnosticsErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\Exception\HousekeepingException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Kirby\OrderHookDispatcher;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\OrderErrorCode;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceCatalogueErrorCode;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogueErrorCode;
use Throwable;

/**
 * Authenticated Panel boundary for explicit operator actions.
 * Domain operations remain responsible for eligibility and mutation rules.
 * Every action maps its operation-specific output into the same response envelope.
 *
 * @internal
 */
final class OperationalRequests
{
    private const HTTP_BAD_REQUEST = 400;
    private const HTTP_CONFLICT = 409;
    private const HTTP_OK = 200;
    private const HTTP_SERVICE_UNAVAILABLE = 503;
    private const STATUS_FAILED = 'failed';
    private const STATUS_SUCCESS = 'success';

    /** @return list<array<string, mixed>> */
    public static function definition(App $kirby): array
    {
        // Capture the private method before Kirby rebinds each action to the matched Route.
        $respond = self::requestResponse(...);

        return [[
            'pattern' => 'stripe-checkout/orders/(:any)/sync',
            'method' => 'POST',
            'action' => fn(string $orderId): RequestResponse => $respond(OperationalRequests::syncOrder($kirby, $orderId)),
        ], [
            'pattern' => 'stripe-checkout/orders/(:any)/deliveries/(:any)/retry',
            'method' => 'POST',
            'action' => fn(string $orderId, string $deliveryId): RequestResponse => $respond(
                OperationalRequests::retryFailedDelivery($kirby, $orderId, $deliveryId),
            ),
        ], [
            'pattern' => 'stripe-checkout/orders/(:any)',
            'method' => 'DELETE',
            'action' => fn(string $orderId): RequestResponse => $respond(OperationalRequests::deleteOrder($kirby, $orderId)),
        ], [
            'pattern' => 'stripe-checkout/diagnostics/run',
            'method' => 'POST',
            'action' => fn(): RequestResponse => $respond(OperationalRequests::runDiagnostics($kirby)),
        ], [
            'pattern' => 'stripe-checkout/diagnostics/prices/refresh',
            'method' => 'POST',
            'action' => fn(): RequestResponse => $respond(OperationalRequests::refreshPrices($kirby)),
        ], [
            'pattern' => 'stripe-checkout/diagnostics/tax-codes/refresh',
            'method' => 'POST',
            'action' => fn(): RequestResponse => $respond(OperationalRequests::refreshTaxCodes($kirby)),
        ], [
            'pattern' => 'stripe-checkout/housekeeping/run',
            'method' => 'POST',
            'action' => fn(): RequestResponse => $respond(OperationalRequests::runHousekeeping($kirby)),
        ]];
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function syncOrder(App $kirby, string $orderId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'orders.reconcile');

        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
        } catch (OrderDataException) {
            return self::operationalFailure(OrderErrorCode::DATA_INVALID, self::HTTP_BAD_REQUEST);
        }

        try {
            $reconciliationResult = (new RuntimeFactory($kirby))->checkoutSessionReconciler()->syncOrder($orderPageUuid);
        } catch (ConfigurationException $error) {
            return self::operationalFailure($error->errorCode(), self::HTTP_CONFLICT);
        }

        $reconciliationOutcome = $reconciliationResult->outcome();

        if ($reconciliationOutcome === ReconciliationOutcome::Failed) {
            // Retryability only tells the Panel whether another manual invocation can help.
            // The plugin never retries a manual sync automatically.
            return self::operationalFailure(
                errorCode: $reconciliationResult->errorCodeOrFail(),
                httpStatus: $reconciliationResult->isRetryable() ? self::HTTP_SERVICE_UNAVAILABLE : self::HTTP_CONFLICT,
                retryable: $reconciliationResult->isRetryable(),
            );
        }

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: ['outcome' => $reconciliationOutcome->value],
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function retryFailedDelivery(App $kirby, string $orderId, string $deliveryId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'lifecycle.retry');

        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
            $deliveryId = OrderData::text($deliveryId, 255);
        } catch (OrderDataException) {
            return self::operationalFailure(OrderErrorCode::DATA_INVALID, self::HTTP_BAD_REQUEST);
        }

        $deliveryResult = (new OrderHookDispatcher($kirby))->retryFailed($orderPageUuid, $deliveryId);
        $errorCode = $deliveryResult->errorCode();

        if ($errorCode !== null) {
            return self::operationalFailure(
                errorCode: $errorCode,
                httpStatus: $deliveryResult->isRetryable() ? self::HTTP_SERVICE_UNAVAILABLE : self::HTTP_CONFLICT,
                retryable: $deliveryResult->isRetryable(),
            );
        }

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: ['delivered' => true],
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function deleteOrder(App $kirby, string $orderId): array
    {
        PluginPermissions::require($kirby, 'orders.read');
        PluginPermissions::require($kirby, 'orders.delete');

        try {
            $orderPageUuid = OrderData::pageUuid($orderId);
        } catch (OrderDataException) {
            return self::operationalFailure(OrderErrorCode::DATA_INVALID, self::HTTP_BAD_REQUEST);
        }

        try {
            $deleted = (new RuntimeFactory($kirby))->orderPageStore()->deleteManually($orderPageUuid);
        } catch (OrderStorageException $error) {
            return self::operationalFailure(
                errorCode: $error->errorCode(),
                httpStatus: $error->isRetryable() ? self::HTTP_SERVICE_UNAVAILABLE : self::HTTP_CONFLICT,
                retryable: $error->isRetryable(),
            );
        }

        if ($deleted === false) {
            // The store has reloaded and rejected the order under its write lock.
            // No earlier Panel observation can override that decision.
            return self::operationalFailure(OrderErrorCode::DELETION_NOT_ALLOWED, self::HTTP_CONFLICT);
        }

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: ['deleted' => true],
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function runHousekeeping(App $kirby): array
    {
        PluginPermissions::require($kirby, 'housekeeping.run');

        try {
            $housekeepingRunOutcome = (new RuntimeFactory($kirby))->housekeepingRunner()->run();
        } catch (ConfigurationException $error) {
            return self::operationalFailure($error->errorCode(), self::HTTP_CONFLICT);
        } catch (HousekeepingException $error) {
            $httpStatus = $error->errorCode() === HousekeepingErrorCode::LOCKED
                ? self::HTTP_CONFLICT
                : self::HTTP_SERVICE_UNAVAILABLE;

            return self::operationalFailure(
                errorCode: $error->errorCode(),
                httpStatus: $httpStatus,
                retryable: $error->errorCode() === HousekeepingErrorCode::LOCKED,
            );
        } catch (Throwable) {
            error_log('Stripe Checkout: ' . HousekeepingErrorCode::RUN_FAILED);

            return self::operationalFailure(HousekeepingErrorCode::RUN_FAILED, self::HTTP_SERVICE_UNAVAILABLE);
        }

        $result = $housekeepingRunOutcome->toArray();
        $errorCode = $housekeepingRunOutcome->errorCode();

        if ($housekeepingRunOutcome->status() === HousekeepingRunStatus::Failed) {
            // A failed run has no operation result; partial failures below retain
            // their sanitized counters because the batch itself completed.
            return self::operationalFailure(
                errorCode: $errorCode ?? HousekeepingErrorCode::RUN_FAILED,
                httpStatus: self::HTTP_SERVICE_UNAVAILABLE,
            );
        }

        // Promote the runner's control fields into the shared HTTP envelope;
        // only its sanitized timestamps and counters remain operation-specific.
        unset($result['status'], $result['errorCode']);

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: $housekeepingRunOutcome->status()->value,
            result: $result,
            error: $errorCode === null ? null : self::operationalError($errorCode),
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function runDiagnostics(App $kirby): array
    {
        PluginPermissions::require($kirby, 'diagnostics.read');

        try {
            $diagnosticReport = (new RuntimeFactory($kirby))->remoteDiagnostics()->run();
        } catch (ConfigurationException $error) {
            return self::operationalFailure($error->errorCode(), self::HTTP_CONFLICT);
        } catch (Throwable) {
            error_log('Stripe Checkout: ' . DiagnosticsErrorCode::REMOTE_UNAVAILABLE);

            return self::operationalFailure(DiagnosticsErrorCode::REMOTE_UNAVAILABLE, self::HTTP_SERVICE_UNAVAILABLE);
        }

        // Failed checks are report findings; the explicit diagnostic operation itself completed successfully.
        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: $diagnosticReport->toArray(),
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function refreshPrices(App $kirby): array
    {
        PluginPermissions::require($kirby, 'diagnostics.read');
        PluginPermissions::require($kirby, 'prices.read');

        try {
            $runtimeFactory = new RuntimeFactory($kirby);
            $currency = $runtimeFactory->settings()->currency();

            if ($currency === null) {
                return self::operationalFailure(PriceCatalogueErrorCode::CONFIGURATION_INVALID, self::HTTP_CONFLICT);
            }

            $catalogueState = $runtimeFactory->stripePriceCatalogue()->refresh($currency);
        } catch (ConfigurationException $error) {
            return self::operationalFailure($error->errorCode(), self::HTTP_CONFLICT);
        }

        if ($catalogueState->error() !== null) {
            return self::operationalFailure(PriceCatalogueErrorCode::REFRESH_FAILED, self::HTTP_SERVICE_UNAVAILABLE);
        }

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: ['catalogueStatus' => $catalogueState->status()],
        );
    }

    /** @return array{code: int, status: string, result: array<string, mixed>|null, error: array{code: string, retryable: bool}|null} */
    public static function refreshTaxCodes(App $kirby): array
    {
        PluginPermissions::require($kirby, 'diagnostics.read');
        PluginPermissions::require($kirby, 'taxCodes.read');

        try {
            $catalogueState = (new RuntimeFactory($kirby))->taxCodeCatalogue()->refresh();
        } catch (ConfigurationException $error) {
            return self::operationalFailure($error->errorCode(), self::HTTP_CONFLICT);
        }

        if ($catalogueState->error() !== null) {
            return self::operationalFailure(TaxCodeCatalogueErrorCode::REFRESH_FAILED, self::HTTP_SERVICE_UNAVAILABLE);
        }

        return self::operationalResponse(
            httpStatus: self::HTTP_OK,
            operationStatus: self::STATUS_SUCCESS,
            result: ['catalogueStatus' => $catalogueState->status()],
        );
    }

    /**
     * Kirby sends plain arrays with HTTP 200. Dialogs consume the operation result directly.
     *
     * @param array{code: int, ...} $result
     */
    private static function requestResponse(array $result): RequestResponse
    {
        return new RequestResponse($result, $result['code']);
    }

    /** @return array{code: int, status: string, result: null, error: array{code: string, retryable: bool}} */
    private static function operationalFailure(string $errorCode, int $httpStatus, bool $retryable = false): array
    {
        return [
            'code' => $httpStatus,
            'status' => self::STATUS_FAILED,
            'result' => null,
            'error' => self::operationalError($errorCode, $retryable),
        ];
    }

    /**
     * @param array<string, mixed>                       $result
     * @param array{code: string, retryable: bool}|null $error
     * @return array{code: int, status: string, result: array<string, mixed>, error: array{code: string, retryable: bool}|null}
     */
    private static function operationalResponse(
        int $httpStatus,
        string $operationStatus,
        array $result,
        ?array $error = null,
    ): array {
        return [
            'code' => $httpStatus,
            'status' => $operationStatus,
            'result' => $result,
            'error' => $error,
        ];
    }

    /** @return array{code: string, retryable: bool} */
    private static function operationalError(string $errorCode, bool $retryable = false): array
    {
        return [
            'code' => $errorCode,
            'retryable' => $retryable,
        ];
    }
}
