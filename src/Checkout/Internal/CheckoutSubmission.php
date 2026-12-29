<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

/**
 * The accepted browser action and either its saved Order or the facts needed to create one.
 *
 * @internal
 */
final readonly class CheckoutSubmission
{
    public function __construct(
        private BrowserAttempt $browserAttempt,
        private NewPurchase|SavedPurchase $purchase,
    ) {}

    public function attempt(): BrowserAttempt
    {
        return $this->browserAttempt;
    }

    public function purchase(): NewPurchase|SavedPurchase
    {
        return $this->purchase;
    }
}
