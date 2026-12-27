<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Uuid\Uuids;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResult;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderQueryException;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ValueError;

/** @internal Consumes the current destination reference and projects safe Order facts. */
final class CheckoutResultResolver
{
    private ?string $checkoutResultActor = null;
    private ?CheckoutResult $checkoutResult = null;

    public function __construct(
        private readonly App $kirby,
        private readonly CheckoutResultStore $results,
        private readonly OrderPageStore $orders,
    ) {}

    public function resolve(): ?CheckoutResult
    {
        // A missing user UUID would make a signed-in customer look like a guest when consuming the one-time result.
        if ($this->kirby->request()->method() !== 'GET' || Uuids::enabled() === false) {
            return null;
        }

        $requestUrl = $this->kirby->request()->url();
        $reference = $requestUrl->query()->get(CheckoutUrlValidator::RESULT_QUERY_KEY);

        if (is_string($reference) === false) {
            return null;
        }

        $userUuid = $this->kirby->user()?->uuid()?->toString();
        $guestReference = BrowserAttemptContext::guestReferenceFor($userUuid, (string) $this->kirby->csrf());
        // Kirby user UUIDs include the user:// scheme, so they cannot collide with hexadecimal guest references.
        $checkoutResultActor = $userUuid ?? $guestReference;

        if ($this->checkoutResultActor === $checkoutResultActor) {
            return $this->checkoutResult;
        }

        // The session reference was consumed. Keep the result for its owner across temporary impersonation.
        if ($this->checkoutResult !== null) {
            return null;
        }

        $state = $this->results->consume(
            reference: $reference,
            userUuid: $userUuid,
            guestReference: $guestReference,
            destinationUrl: CheckoutUrlBuilder::resultDestinationUrl($requestUrl),
            checkedAt: new DateTimeImmutable(),
        );

        $this->checkoutResult = $state === null ? null : $this->resultFromState($state);
        $this->checkoutResultActor = $checkoutResultActor;

        return $this->checkoutResult;
    }

    private function resultFromState(CheckoutResultState $state): CheckoutResult
    {
        $pageUuid = $state->pageUuid();

        if ($pageUuid === null) {
            return $this->unavailable($state->reason());
        }

        try {
            $page = $this->orders->order($pageUuid);

            if ($page === null) {
                return $this->unavailable($state->reason());
            }

            $data = $this->orders->data($page);
            $checkoutStatus = CheckoutStatus::from(OrderData::string($data['checkoutStatus']));
            $paymentStatus = PaymentStatus::from(OrderData::string($data['paymentStatus']));
            $paymentData = isset($data['payment']) ? OrderData::map($data['payment']) : null;
            $payment = $paymentData === null ? null : Payment::fromArray($paymentData);
            $nextAction = $state->nextAction();

            if (
                $paymentData !== null
                && $nextAction !== null
                && $checkoutStatus !== CheckoutStatus::Expired
                && in_array($paymentStatus, [PaymentStatus::Unpaid, PaymentStatus::Pending], true)
                && $payment->stripePaymentIntentId() === $state->paymentIntentId()
            ) {
                // The one-time action remains usable only while current canonical payment facts still match its provider observation.
                $payment = Payment::fromArray($paymentData, nextAction: $nextAction);
            }

            $canResumeCheckout = $state->canResumeCheckout()
                && $state->reason() === CheckoutResultReason::EmbeddedReturn
                && $checkoutStatus === CheckoutStatus::Open
                && OrderData::date($data['checkoutExpiresAt']) > new DateTimeImmutable();
            $resumableCheckoutSource = $canResumeCheckout
                ? CheckoutSource::from(OrderData::string(OrderData::map($data['checkoutAttempt'])['source']))
                : null;

            return new CheckoutResult(
                reason: $state->reason(),
                order: $page,
                resumableCheckoutSource: $resumableCheckoutSource,
                resumableFormId: $canResumeCheckout ? $state->formId() : null,
                checkoutStatus: $checkoutStatus,
                paymentStatus: $paymentStatus,
                payment: $payment,
            );
        } catch (OrderDataException|OrderQueryException|OrderStorageException|ValueError) {
            return $this->unavailable($state->reason());
        }
    }

    private function unavailable(CheckoutResultReason $reason): CheckoutResult
    {
        return new CheckoutResult(
            reason: $reason,
            order: null,
            resumableCheckoutSource: null,
            checkoutStatus: null,
            paymentStatus: null,
            payment: null,
        );
    }
}
