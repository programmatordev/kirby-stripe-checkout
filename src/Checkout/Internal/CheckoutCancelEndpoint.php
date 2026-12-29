<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use Throwable;

/** @internal Validates hosted browser cancellation and returns to its saved destination. */
final class CheckoutCancelEndpoint
{
    public function __construct(private readonly App $kirby) {}

    public function respond(): Response
    {
        $fallbackUrl = $this->kirby->site()->url();

        try {
            $query = $this->kirby->request()->url()->query();
            $pageUuid = OrderData::string($query->get(CheckoutUrlBuilder::ORDER_QUERY_KEY));
            $runtimeFactory = new RuntimeFactory($this->kirby);
            $orderPageStore = $runtimeFactory->orderPageStore();
            $orderData = $orderPageStore->orderData($pageUuid);

            if ($orderData === null) {
                return CheckoutResultResponse::redirect($fallbackUrl);
            }

            $checkoutAttempt = OrderData::map($orderData['checkoutAttempt']);

            if (UiMode::from(OrderData::string($checkoutAttempt['uiMode'])) !== UiMode::Hosted) {
                return CheckoutResultResponse::redirect($fallbackUrl);
            }

            // Use the destination frozen into this attempt.
            // Current configuration must not retarget a Session already handed to Stripe.
            $destinationUrl = OrderData::string($checkoutAttempt['cancelUrl']);
            $languageCode = OrderData::nullableString($orderData['languageCode'] ?? null);

            $checkoutResultResponse = $runtimeFactory->checkoutResultResponse($destinationUrl, $languageCode);
            $browserAttemptContext = null;

            // External cancellation needs no browser session or Cart access.
            if ($checkoutResultResponse->isSameOrigin) {
                try {
                    $browserAttemptContext = (new BrowserAttemptContextResolver($this->kirby, $runtimeFactory->browserAttemptStore()))->forOrder(
                        pageUuid: $pageUuid,
                        orderData: $orderData,
                        checkoutAttempt: $checkoutAttempt,
                        uiMode: UiMode::Hosted,
                        checkedAt: new DateTimeImmutable(),
                    );
                } catch (Throwable) {
                    // Cancellation still reaches the saved destination when the session is unavailable.
                }
            }

            return $checkoutResultResponse->redirectWithResult(
                reason: CheckoutResultReason::HostedCancel,
                browserAttemptContext: $browserAttemptContext,
                pageUuid: $pageUuid,
            );
        } catch (OrderDataException|OrderQueryException) {
            // Cancellation is navigation only. Invalid or unavailable local state falls back without exposing Order facts.
            return CheckoutResultResponse::redirect($fallbackUrl);
        }
    }
}
