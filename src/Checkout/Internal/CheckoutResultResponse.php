<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use DateTimeImmutable;
use Kirby\Http\Response;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;
use Throwable;

/** @internal Redirects to a saved destination with an optional, same-origin Checkout result. */
final readonly class CheckoutResultResponse
{
    public const HEADERS = [
        'Cache-Control' => 'no-store, private',
        'Referrer-Policy' => 'no-referrer',
    ];

    private const HTTP_SEE_OTHER = 303;

    public bool $isSameOrigin;

    /** @param Closure(): CheckoutResultStore $checkoutResultStoreFactory */
    public function __construct(
        private Closure $checkoutResultStoreFactory,
        private CheckoutUrlBuilder $checkoutUrlBuilder,
        private string $destinationUrl,
        ?string $languageCode,
    ) {
        $this->isSameOrigin = CheckoutUrlValidator::sameOrigin($destinationUrl, $checkoutUrlBuilder->localizedSiteUrl($languageCode));
    }

    public static function redirect(string $location): Response
    {
        // Kirby normalizes configured URLs before the Order is saved.
        // Send the final Location as supplied without rebuilding its query again.
        return new Response('', code: self::HTTP_SEE_OTHER, headers: [
            ...self::HEADERS,
            'Location' => $location,
        ]);
    }

    public function redirectWithResult(
        CheckoutResultReason $reason,
        ?BrowserAttemptContext $browserAttemptContext,
        ?string $pageUuid,
        bool $canResumeCheckout = false,
        ?string $paymentIntentId = null,
        ?PaymentAction $nextAction = null,
    ): Response {
        // A result reference grants access to browser-session state and must never leave the site's origin.
        if ($this->isSameOrigin === false) {
            return self::redirect($this->destinationUrl);
        }

        // Bind the result to the same URL representation Kirby will read on the destination request.
        $destinationUrl = CheckoutUrlBuilder::normalizedDestinationUrl($this->destinationUrl);

        if ($browserAttemptContext === null) {
            return self::redirect($destinationUrl);
        }

        try {
            // Creating the store opens Kirby's session, which can fail before save() runs.
            $checkoutResultStore = ($this->checkoutResultStoreFactory)();
            $reference = $checkoutResultStore->save(
                reason: $reason,
                browserAttemptContext: $browserAttemptContext,
                pageUuid: $pageUuid,
                destinationUrl: $destinationUrl,
                savedAt: new DateTimeImmutable(),
                canResumeCheckout: $canResumeCheckout,
                paymentIntentId: $paymentIntentId,
                nextAction: $nextAction,
            );
            $destinationUrl = $this->checkoutUrlBuilder->checkoutResultUrl($destinationUrl, $reference);
        } catch (Throwable) {
            // Optional session storage must never block navigation.
        }

        return self::redirect($destinationUrl);
    }
}
