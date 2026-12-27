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

    public function success(
        CheckoutSessionPresentation $checkoutSessionPresentation,
        BrowserAttempt $browserAttempt,
        CheckoutSubmissionInput $submittedInput,
    ): Response {
        $uiMode = $checkoutSessionPresentation->uiMode();
        $data = ['uiMode' => $uiMode->value];

        if ($uiMode === UiMode::Hosted) {
            $data['redirectUrl'] = $checkoutSessionPresentation->redirectUrl();
        } else {
            $data['clientSecret'] = $checkoutSessionPresentation->clientSecret();
        }

        // A changed Direct selection can succeed before the browser manages to redirect or mount Checkout.
        // The form needs the accepted token to retrieve that Session on the next submit.
        return Response::json([
            'ok' => true,
            'data' => $data,
            ...$this->submissionUpdate($browserAttempt, $submittedInput),
        ], code: $checkoutSessionPresentation->isReused() ? self::HTTP_OK : self::HTTP_CREATED, headers: CheckoutEndpoint::HEADERS);
    }

    public function failure(CheckoutHttpFailure $httpFailure, ?CheckoutRecovery $checkoutRecovery = null): Response
    {
        $body = [
            'ok' => false,
            'error' => $httpFailure->error()->toArray(),
        ];

        if ($checkoutRecovery !== null) {
            $body += $this->submissionUpdate($checkoutRecovery->browserAttempt, $checkoutRecovery->submittedInput);

            if ($checkoutRecovery->decision === CheckoutRecoveryDecision::Stop) {
                $body['canSubmit'] = false;
            }
        }

        return Response::json($body, code: $httpFailure->httpStatus(), headers: CheckoutEndpoint::HEADERS);
    }

    /** @return array{submissionData?: array{attemptToken: string}} */
    private function submissionUpdate(BrowserAttempt $browserAttempt, CheckoutSubmissionInput $submittedInput): array
    {
        // Only the token changes. Leave the shopper's editable fields in the form.
        $attemptToken = $browserAttempt->token()->value();
        return $attemptToken === $submittedInput->attemptToken()->value()
            ? []
            : ['submissionData' => ['attemptToken' => $attemptToken]];
    }
}
