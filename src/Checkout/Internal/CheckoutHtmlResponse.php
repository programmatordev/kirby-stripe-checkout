<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSessionPresentation;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use Throwable;

/** @internal Redirects a Hosted form when possible and renders failures that cannot safely return. */
final readonly class CheckoutHtmlResponse
{
    private const HTTP_SEE_OTHER = 303;

    public function __construct(
        private App $kirby,
        private RuntimeFactory $runtimeFactory,
        private CheckoutUrlBuilder $checkoutUrlBuilder,
        private DateTimeImmutable $acceptedAt,
    ) {}

    public function success(CheckoutSessionPresentation $checkoutSessionPresentation): Response
    {
        $redirectUrl = $checkoutSessionPresentation->redirectUrl()
            ?? throw new \LogicException('Hosted Checkout requires a redirect URL.');

        return $this->redirect($redirectUrl);
    }

    public function failure(CheckoutHttpFailure $httpFailure, ?CheckoutRecovery $checkoutRecovery = null): Response
    {
        if ($checkoutRecovery !== null) {
            try {
                // Constructing the store accesses Kirby's session, so defer it until an authorized form needs a redirect.
                $reference = $this->runtimeFactory->checkoutFormFailureStore()->save(
                    checkoutError: $httpFailure->error(),
                    checkoutRecovery: $checkoutRecovery,
                    savedAt: $this->acceptedAt,
                );

                return $this->redirect($this->checkoutUrlBuilder->formFailureUrl(
                    $checkoutRecovery->browserAttempt->initiatingUrl(),
                    $reference,
                ));
            } catch (Throwable) {
                // Without the saved form failure, the initiating page could issue a competing Checkout attempt.
            }
        }

        $html = $this->kirby->snippet('stripe-checkout/error', ['error' => $httpFailure->error()]);

        return new Response($html, code: $httpFailure->httpStatus(), headers: CheckoutEndpoint::HEADERS);
    }

    private function redirect(string $location): Response
    {
        return new Response('', code: self::HTTP_SEE_OTHER, headers: [
            ...CheckoutEndpoint::HEADERS,
            'Location' => $location,
        ]);
    }
}
