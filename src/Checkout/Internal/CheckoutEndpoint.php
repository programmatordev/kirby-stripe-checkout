<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\RequestErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Http\ResponseNegotiator;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use Throwable;

/** @internal Adapts browser-authorized Checkout creation to negotiated JSON or hosted HTML responses. */
final class CheckoutEndpoint
{
    public const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Vary' => 'Accept',
        'Referrer-Policy' => 'no-referrer',
    ];

    private const HTTP_OK = 200;
    private const HTTP_CREATED = 201;
    private const HTTP_SEE_OTHER = 303;
    private const HTTP_NOT_ACCEPTABLE = 406;

    public function __construct(private readonly App $kirby) {}

    public function respond(): Response
    {
        // Reject unsupported representations before body parsing, browser binding and creation work.
        $responseType = ResponseNegotiator::preferred($this->kirby, ['application/json', 'text/html']);

        if ($responseType === null) {
            return new Response('', code: self::HTTP_NOT_ACCEPTABLE, headers: self::HEADERS);
        }

        $checkoutSubmissionAuthorization = null;
        $checkoutSubmission = null;
        $attemptTokenChanged = false;
        $htmlResponse = $responseType === 'text/html';
        $acceptedAt = new DateTimeImmutable();
        $runtimeFactory = new RuntimeFactory($this->kirby);

        try {
            // Embedded Checkout has no HTML representation; reject it before parsing or creating anything.
            if ($htmlResponse && $runtimeFactory->settings()->uiMode() === UiMode::Embedded) {
                throw new CheckoutInputException(RequestErrorCode::UNSUPPORTED_REPRESENTATION);
            }

            // Content-Type owns request decoding independently from the negotiated response representation.
            $checkoutHttpRequestParser = new CheckoutHttpRequestParser($this->kirby);
            $checkoutSubmissionInput = CheckoutSubmissionParser::parse($this->kirby, $checkoutHttpRequestParser);
            $checkoutSubmissionResolver = $runtimeFactory->checkoutSubmissionResolver();
            // Keep the authorized attempt so a failed submission can return to its initiating page.
            $checkoutSubmissionAuthorization = $checkoutSubmissionResolver->authorize($checkoutSubmissionInput, $acceptedAt);
            $checkoutSubmission = $checkoutSubmissionResolver->resolve($checkoutSubmissionAuthorization, $acceptedAt);
            $attemptTokenChanged = $checkoutSubmission->attempt()->token()->value() !== $checkoutSubmissionInput->attemptToken()->value();
            $checkoutSessionPresentation = $runtimeFactory->checkoutSessionCreator()->submit(
                submission: $checkoutSubmission,
                attemptStore: $runtimeFactory->browserAttemptStore(),
                now: $acceptedAt,
            );

            if ($htmlResponse) {
                $redirectUrl = $checkoutSessionPresentation->redirectUrl();

                if ($redirectUrl === null) {
                    throw new \LogicException('Hosted Checkout requires a redirect URL.');
                }

                return $this->redirect($redirectUrl);
            }

            // The creator validates and authorizes presentation; project only the configured mode's ephemeral credential.
            $data = ['uiMode' => $checkoutSessionPresentation->uiMode()->value];

            if ($checkoutSessionPresentation->uiMode() === UiMode::Hosted) {
                $data['redirectUrl'] = $checkoutSessionPresentation->redirectUrl();
            } else {
                $data['clientSecret'] = $checkoutSessionPresentation->clientSecret();
            }

            return Response::json([
                'ok' => true,
                'data' => $data,
            ], code: $checkoutSessionPresentation->isReused() ? self::HTTP_OK : self::HTTP_CREATED, headers: self::HEADERS);
        } catch (Throwable $failure) {
            $httpFailure = (new CheckoutFailureMapper($this->kirby))->map($failure);

            if ($htmlResponse && $checkoutSubmissionAuthorization !== null) {
                try {
                    $browserAttempt = $checkoutSubmission?->attempt() ?? $checkoutSubmissionAuthorization->attempt();
                    $checkoutSubmissionInput = $checkoutSubmissionAuthorization->input();

                    // Another request may have bound this token while validation was running.
                    if ($browserAttempt->boundAt() === null) {
                        $browserAttempt = $runtimeFactory->browserAttemptStore()->loadByToken(
                            attemptToken: $browserAttempt->token(),
                            browserAttemptContext: $browserAttempt->context(),
                            checkedAt: $acceptedAt,
                        );
                    }

                    $checkoutRecoveryDecision = CheckoutRecoveryDecision::afterFailure(
                        checkoutSubmissionAuthorization: $checkoutSubmissionAuthorization,
                        browserAttempt: $browserAttempt,
                        submissionResolved: $checkoutSubmission !== null,
                        failure: $failure,
                    );

                    // Dropping the input issues a fresh token on redirect. Stop must preserve the original binding too.
                    $reference = $runtimeFactory->checkoutFormResultStore()->save(
                        error: $httpFailure->error(),
                        attempt: $browserAttempt,
                        retryInput: $checkoutRecoveryDecision === CheckoutRecoveryDecision::Fresh
                            ? null
                            : $checkoutSubmissionInput->withAttemptToken($browserAttempt->token()),
                        savedAt: $acceptedAt,
                    );
                    $location = (new CheckoutUrlBuilder($this->kirby))->formResultUrl($browserAttempt->initiatingUrl(), $reference);

                    return $this->redirect($location);
                } catch (Throwable) {
                    // Preserve the original HTTP failure if session storage fails before a safe redirect.
                }
            }

            if ($htmlResponse) {
                return new Response('', code: $httpFailure->httpStatus(), headers: self::HEADERS);
            }

            $error = $httpFailure->error()->toArray();

            // JSON clients still hold the submitted token. Replaying it after a token change starts another purchase.
            if ($attemptTokenChanged) {
                $error['retryable'] = false;
            }

            return Response::json([
                'ok' => false,
                'error' => $error,
            ], code: $httpFailure->httpStatus(), headers: self::HEADERS);
        }
    }

    private function redirect(string $location): Response
    {
        return new Response('', code: self::HTTP_SEE_OTHER, headers: [
            ...self::HEADERS,
            'Location' => $location,
        ]);
    }
}
