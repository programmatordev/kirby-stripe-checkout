<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSessionPresentation;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;

/** @internal Formats Hosted and Embedded Checkout responses for JavaScript clients. */
final class CheckoutJsonResponse
{
    private const HTTP_OK = 200;
    private const HTTP_CREATED = 201;

    public function success(CheckoutSessionPresentation $checkoutSessionPresentation): Response
    {
        $uiMode = $checkoutSessionPresentation->uiMode();
        $data = ['uiMode' => $uiMode->value];

        if ($uiMode === UiMode::Hosted) {
            $data['redirectUrl'] = $checkoutSessionPresentation->redirectUrl();
        } else {
            $data['clientSecret'] = $checkoutSessionPresentation->clientSecret();
        }

        return Response::json([
            'ok' => true,
            'data' => $data,
        ], code: $checkoutSessionPresentation->isReused() ? self::HTTP_OK : self::HTTP_CREATED, headers: CheckoutEndpoint::HEADERS);
    }

    public function failure(CheckoutHttpFailure $httpFailure, ?CheckoutRecovery $checkoutRecovery = null): Response
    {
        // The client still holds the submitted token. Replaying it after a token change starts another purchase.
        if ($checkoutRecovery?->attemptTokenChanged()) {
            $httpFailure = $httpFailure->withoutRetry();
        }

        return Response::json([
            'ok' => false,
            'error' => $httpFailure->error()->toArray(),
        ], code: $httpFailure->httpStatus(), headers: CheckoutEndpoint::HEADERS);
    }
}
