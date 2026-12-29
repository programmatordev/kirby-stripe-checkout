<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use Throwable;
use ValueError;

/** @internal Reconciles one hosted-success or embedded-return navigation before redirecting. */
final class CheckoutProviderReturnEndpoint
{
    public function __construct(
        private readonly App $kirby,
        private readonly UiMode $uiMode,
    ) {}

    public function respond(): Response
    {
        $fallbackUrl = $this->kirby->site()->url();

        try {
            $query = $this->kirby->request()->url()->query();
            $pageUuid = OrderData::string($query->get(CheckoutUrlBuilder::ORDER_QUERY_KEY));
            $sessionId = OrderData::nonEmptyString($query->get(CheckoutUrlBuilder::SESSION_ID_QUERY_KEY));
            $runtimeFactory = new RuntimeFactory($this->kirby);
            $orderPageStore = $runtimeFactory->orderPageStore();
            $storedOrder = $orderPageStore->readOrder($pageUuid);

            if ($storedOrder === null) {
                return CheckoutResultResponse::redirect($fallbackUrl);
            }

            $orderData = $storedOrder->data;
            $checkoutAttempt = OrderData::map($orderData['checkoutAttempt']);

            if (UiMode::from(OrderData::string($checkoutAttempt['uiMode'])) !== $this->uiMode) {
                return CheckoutResultResponse::redirect($fallbackUrl);
            }

            $browserAttemptContext = $this->browserAttemptContext($runtimeFactory, $pageUuid, $orderData, $checkoutAttempt);
            $checkoutStatus = null;
            $canResumeCheckout = false;
            $paymentIntentId = null;
            $nextAction = null;

            try {
                $reconciliation = $runtimeFactory->checkoutSessionReconciler()->reconcileReturn($storedOrder, $sessionId);
                $orderPage = $reconciliation->orderPageOrFail();

                // A webhook may have updated the Order even when this request made no changes.
                // Reuse the validated data only for the original Page instance.
                if ($orderPage !== $storedOrder->orderPage) {
                    $orderData = $orderPageStore->data($orderPage);
                }

                $checkoutStatus = CheckoutStatus::from(OrderData::string($orderData['checkoutStatus']));
                $paymentStatus = PaymentStatus::from(OrderData::string($orderData['paymentStatus']));
                $canResumeCheckout = $this->uiMode === UiMode::Embedded
                    && $checkoutStatus === CheckoutStatus::Open
                    && OrderData::date($orderData['checkoutExpiresAt']) > new DateTimeImmutable();
                $observedAction = $reconciliation->nextAction();

                // Keep return-time instructions only while the Checkout remains usable or completed with payment pending.
                // The result resolver also requires the same PaymentIntent before exposing them.
                if (
                    $observedAction !== null
                    && $checkoutStatus !== CheckoutStatus::Expired
                    && in_array($paymentStatus, [PaymentStatus::Unpaid, PaymentStatus::Pending], true)
                ) {
                    $paymentIntentId = $reconciliation->paymentIntentId();
                    $nextAction = $observedAction;
                }
            } catch (CheckoutSessionException|ConfigurationException|OrderDataException|OrderQueryException|OrderStorageException|ValueError) {
                // Browser navigation cannot establish provider facts. Preserve the saved safe destination and expose only an unavailable result.
            }

            $destinationUrl = $this->destination($checkoutAttempt, $checkoutStatus);

            if ($browserAttemptContext === null) {
                return CheckoutResultResponse::redirect($destinationUrl);
            }

            // Checkout completion freezes the purchase even when payment remains pending.
            // Clear the originating Cart before redirecting, including to external destinations.
            if ($checkoutStatus === CheckoutStatus::Complete) {
                $this->clearOriginatingCart($runtimeFactory, $browserAttemptContext);
            }

            $checkoutResultResponse = $runtimeFactory->checkoutResultResponse($destinationUrl, $browserAttemptContext->languageCode());

            if ($canResumeCheckout && $checkoutResultResponse->isSameOrigin) {
                try {
                    $acceptedAttempt = $runtimeFactory->browserAttemptStore()->findAcceptedAttemptForOrder(
                        $pageUuid,
                        $browserAttemptContext,
                        new DateTimeImmutable(),
                    );
                    $canResumeCheckout = $acceptedAttempt !== null;
                } catch (Throwable) {
                    // The browser session can become unavailable between the initial lookup and Stripe's response.
                    return CheckoutResultResponse::redirect($destinationUrl);
                }
            }

            return $checkoutResultResponse->redirectWithResult(
                reason: $this->reason(),
                browserAttemptContext: $browserAttemptContext,
                pageUuid: $checkoutStatus === null ? null : $pageUuid,
                canResumeCheckout: $canResumeCheckout,
                paymentIntentId: $paymentIntentId,
                nextAction: $nextAction,
            );
        } catch (OrderDataException|OrderQueryException) {
            return CheckoutResultResponse::redirect($fallbackUrl);
        }
    }

    /**
     * @param array<string, mixed> $orderData
     * @param array<string, mixed> $checkoutAttempt
     */
    private function browserAttemptContext(
        RuntimeFactory $runtimeFactory,
        string $pageUuid,
        array $orderData,
        array $checkoutAttempt,
    ): ?BrowserAttemptContext {
        try {
            return (new BrowserAttemptContextResolver($this->kirby, $runtimeFactory->browserAttemptStore()))->forOrder(
                pageUuid: $pageUuid,
                orderData: $orderData,
                checkoutAttempt: $checkoutAttempt,
                uiMode: $this->uiMode,
                checkedAt: new DateTimeImmutable(),
            );
        } catch (Throwable) {
            // Reconciliation remains authoritative when optional browser-session correlation is unavailable.
            return null;
        }
    }

    private function clearOriginatingCart(RuntimeFactory $runtimeFactory, BrowserAttemptContext $browserAttemptContext): void
    {
        if ($browserAttemptContext->checkoutSource() !== CheckoutSource::Cart) {
            return;
        }

        $cartId = $browserAttemptContext->cartId();
        $cartRevision = $browserAttemptContext->cartRevision();

        if ($cartId === null || $cartRevision === null) {
            return;
        }

        try {
            $runtimeFactory->cartMutator()->clearIfMatches($cartId, $cartRevision);
        } catch (Throwable) {
            // Cart cleanup is browser-local follow-up; it must not replace the committed Order result or block navigation.
        }
    }

    /** @param array<string, mixed> $checkoutAttempt */
    private function destination(array $checkoutAttempt, ?CheckoutStatus $checkoutStatus): string
    {
        if ($this->uiMode === UiMode::Embedded && $checkoutStatus !== CheckoutStatus::Complete) {
            return OrderData::string($checkoutAttempt['returnUrl']);
        }

        return OrderData::string($checkoutAttempt['successUrl']);
    }

    private function reason(): CheckoutResultReason
    {
        return match ($this->uiMode) {
            UiMode::Hosted => CheckoutResultReason::HostedSuccess,
            UiMode::Embedded => CheckoutResultReason::EmbeddedReturn,
        };
    }
}
