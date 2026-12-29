<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Housekeeping\Internal;

use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionReconciler;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunOutcome;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;

/** @internal Runs one non-overlapping housekeeping batch and persists its continuation. */
final readonly class HousekeepingRunner
{
    /** @param Closure(): CheckoutSessionReconciler $checkoutSessionReconcilerFactory */
    public function __construct(
        private App $kirby,
        private OrderPageStore $orders,
        private OrderReferenceSelector $orderReferenceSelector,
        private HousekeepingStateStore $stateStore,
        private ?RetentionPolicy $retentionPolicy,
        private Closure $checkoutSessionReconcilerFactory,
        private int $batchSize,
    ) {}

    public function run(): HousekeepingRunOutcome
    {
        $attemptedAt = new DateTimeImmutable();

        return HousekeepingRunLock::run(
            $this->kirby,
            fn(): HousekeepingRunOutcome => $this->runLocked($attemptedAt),
        );
    }

    private function runLocked(DateTimeImmutable $attemptedAt): HousekeepingRunOutcome
    {
        $state = $this->stateStore->read();

        try {
            $batch = $this->orderReferenceSelector->select(
                afterPageUuid: $state->continueAfterPageUuid(),
                limit: $this->batchSize,
            );
        } catch (OrderStorageException|OrderQueryException) {
            return $this->finishFailedRun($state, $attemptedAt);
        }

        $pageUuids = $batch->pageUuids();
        $processedOrders = 0;
        $prunedDeliveries = 0;
        $deletedOrders = 0;
        $recoveredOrders = 0;
        $failedOrders = 0;

        foreach ($pageUuids as $pageUuid) {
            $processedOrders++;
            $orderFailed = false;

            // Each delivery already has a pruning deadline. Only Session recovery and Order deletion need the current retention policy.
            try {
                $prunedDeliveries += $this->orders->pruneLifecycleDeliveryPayloads($pageUuid, $attemptedAt);
            } catch (OrderStorageException $error) {
                if ($error->errorCode() !== PersistenceErrorCode::ORDER_UNAVAILABLE) {
                    $orderFailed = true;
                }
            } catch (OrderDataException|OrderQueryException) {
                $orderFailed = true;
            }

            try {
                if ($this->recoverOrder($pageUuid, $attemptedAt)) {
                    $recoveredOrders++;
                }
            } catch (OrderStorageException $error) {
                if ($error->errorCode() !== PersistenceErrorCode::ORDER_UNAVAILABLE) {
                    $orderFailed = true;
                }
            } catch (CheckoutSessionException|ConfigurationException|OrderDataException|OrderQueryException) {
                $orderFailed = true;
            }

            // A provider failure cannot erase already-confirmed terminal facts.
            // Deletion remains independent and rechecks those facts under the order lock.
            try {
                if ($this->retentionPolicy !== null && $this->orders->deleteEligible($pageUuid, $this->retentionPolicy, $attemptedAt)) {
                    $deletedOrders++;
                }
            } catch (OrderStorageException $error) {
                if ($error->errorCode() !== PersistenceErrorCode::ORDER_UNAVAILABLE) {
                    $orderFailed = true;
                }
            } catch (OrderDataException|OrderQueryException) {
                $orderFailed = true;
            }

            if ($orderFailed) {
                $failedOrders++;
            }

            // Persist after each selected order so a terminated process resumes after its last completed candidate.
            $state = $state->withContinueAfterPageUuid($pageUuid);
            $this->stateStore->write($state);
        }

        // A missing retention policy affects the run, not the number of failed Orders.
        $errorCode = match (true) {
            $this->retentionPolicy === null => HousekeepingErrorCode::SETTINGS_UNAVAILABLE,
            $failedOrders > 0 => HousekeepingErrorCode::PARTIAL_FAILURE,
            default => null,
        };
        $outcome = new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt,
            completedAt: new DateTimeImmutable(),
            status: $errorCode === null ? HousekeepingRunStatus::Success : HousekeepingRunStatus::PartialFailure,
            selectedOrders: count($pageUuids),
            processedOrders: $processedOrders,
            prunedDeliveries: $prunedDeliveries,
            deletedOrders: $deletedOrders,
            recoveredOrders: $recoveredOrders,
            failedOrders: $failedOrders,
            errorCode: $errorCode,
        );
        $state = $state
            ->withContinueAfterPageUuid($batch->continueAfterPageUuid())
            ->withOutcome($outcome);
        $this->stateStore->write($state);

        return $outcome;
    }

    private function recoverOrder(string $pageUuid, DateTimeImmutable $checkedAt): bool
    {
        if ($this->retentionPolicy === null) {
            return false;
        }

        $storedOrder = $this->orders->readOrder($pageUuid);

        if ($storedOrder === null) {
            return false;
        }

        $sessionId = $this->retentionPolicy->sessionIdForRecovery($storedOrder->data, $checkedAt);

        if ($sessionId === null) {
            return false;
        }

        // Local pruning and confirmed deletions can run without Stripe credentials.
        // Only a known Session needs a read, without acknowledging an event or refreshing financial collections.
        $checkoutSessionReconciler = ($this->checkoutSessionReconcilerFactory)();
        $reconciliationResult = $checkoutSessionReconciler->reconcileResult($storedOrder, $sessionId);

        return $reconciliationResult->checkoutStatusChanged();
    }

    private function finishFailedRun(HousekeepingState $state, DateTimeImmutable $attemptedAt): HousekeepingRunOutcome
    {
        $outcome = new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt,
            completedAt: new DateTimeImmutable(),
            status: HousekeepingRunStatus::Failed,
            selectedOrders: 0,
            processedOrders: 0,
            prunedDeliveries: 0,
            deletedOrders: 0,
            recoveredOrders: 0,
            failedOrders: 0,
            errorCode: HousekeepingErrorCode::RUN_FAILED,
        );
        $this->stateStore->write($state->withOutcome($outcome));

        return $outcome;
    }
}
