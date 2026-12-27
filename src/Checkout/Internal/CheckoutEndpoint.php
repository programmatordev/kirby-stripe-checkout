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

    private const HTTP_NOT_ACCEPTABLE = 406;

    public function __construct(private readonly App $kirby) {}

    public function respond(): Response
    {
        // Reject unsupported representations before body parsing, browser binding and creation work.
        $responseType = ResponseNegotiator::preferred($this->kirby, ['application/json', 'text/html']);

        if ($responseType === null) {
            return new Response('', code: self::HTTP_NOT_ACCEPTABLE, headers: self::HEADERS);
        }

        $acceptedAt = new DateTimeImmutable();
        $runtimeFactory = new RuntimeFactory($this->kirby);
        $checkoutFailureMapper = new CheckoutFailureMapper($this->kirby);
        $isHtml = $responseType === 'text/html';
        $checkoutResponse = $isHtml
            ? new CheckoutHtmlResponse(
                kirby: $this->kirby,
                runtimeFactory: $runtimeFactory,
                checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
                acceptedAt: $acceptedAt,
            )
            : new CheckoutJsonResponse();

        try {
            // Embedded Checkout requires JSON, even when the request body is a form.
            if ($isHtml && $runtimeFactory->settings()->uiMode() === UiMode::Embedded) {
                throw new CheckoutInputException(RequestErrorCode::UNSUPPORTED_REPRESENTATION);
            }

            $checkoutSubmissionInput = CheckoutSubmissionParser::parse($this->kirby);
            $checkoutSubmissionResolver = $runtimeFactory->checkoutSubmissionResolver();
            $checkoutSubmissionAuthorization = $checkoutSubmissionResolver->authorize($checkoutSubmissionInput, $acceptedAt);
        } catch (Throwable $failure) {
            // Until authorization succeeds there is no trusted attempt or return URL.
            return $checkoutResponse->failure($checkoutFailureMapper->map($failure));
        }

        $checkoutSubmission = null;

        try {
            $checkoutSubmission = $checkoutSubmissionResolver->resolve($checkoutSubmissionAuthorization, $acceptedAt);
            $checkoutSessionPresentation = $runtimeFactory->checkoutSessionCreator()->submit(
                submission: $checkoutSubmission,
                attemptStore: $runtimeFactory->browserAttemptStore(),
                now: $acceptedAt,
            );

            if ($checkoutResponse instanceof CheckoutHtmlResponse) {
                return $checkoutResponse->success($checkoutSessionPresentation);
            }

            return $checkoutResponse->success($checkoutSessionPresentation, $checkoutSubmission->attempt(), $checkoutSubmissionInput);
        } catch (Throwable $failure) {
            try {
                $checkoutRecovery = $checkoutSubmissionResolver->recoveryAfterFailure(
                    checkoutSubmissionAuthorization: $checkoutSubmissionAuthorization,
                    checkoutSubmission: $checkoutSubmission,
                    failure: $failure,
                    acceptedAt: $acceptedAt,
                );
            } catch (Throwable) {
                // Report the original failure without offering an unverified attempt.
                $checkoutRecovery = null;
            }

            $httpFailure = $checkoutFailureMapper->map($failure, $checkoutRecovery);
            return $checkoutResponse->failure($httpFailure, $checkoutRecovery);
        }
    }
}
