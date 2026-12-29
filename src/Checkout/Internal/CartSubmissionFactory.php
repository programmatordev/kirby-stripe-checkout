<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Session\Session;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartStoreInterface;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Kirby\SessionWriteLock;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/** @internal */
final readonly class CartSubmissionFactory
{
    public function __construct(
        private bool $cartEnabled,
        private Session $session,
        private CartStoreInterface $cartStore,
        private CompletedCheckoutCartClearer $completedCheckoutCartClearer,
        private BrowserAttemptStore $browserAttemptStore,
    ) {}

    public function submittedCart(?string $cartRevision): CartSnapshot
    {
        if ($this->cartEnabled === false) {
            throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        // Use one snapshot for the revision, selections and country.
        $cartSnapshot = $this->cartStore->read();

        if ($cartRevision !== $cartSnapshot->revision()) {
            throw new CheckoutInputException(CartErrorCode::REVISION_CONFLICT);
        }

        return $cartSnapshot;
    }

    public function create(
        CheckoutPreparationFactory $checkoutPreparationFactory,
        CheckoutSubmissionInput $checkoutSubmissionInput,
        BrowserAttemptContext $browserAttemptContext,
        CartSnapshot $cartSnapshot,
        CheckoutDestinations $destinations,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        // Another Checkout can complete the Cart after this token is bound but before its Order is saved.
        $currentCartSnapshot = $this->completedCheckoutCartClearer->clearIfCheckoutCompleted($acceptedAt, $cartSnapshot);

        if ($currentCartSnapshot->revision() !== $cartSnapshot->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        $checkoutResolver = $checkoutPreparationFactory->resolver;
        $shippingContext = $checkoutResolver->shippingContext($cartSnapshot->shippingCountry());
        $newPurchase = $checkoutPreparationFactory->newPurchase(
            selection: $cartSnapshot,
            browserAttemptContext: $browserAttemptContext,
            destinations: $destinations,
            checkoutContext: $checkoutResolver->purchaseContext(
                array_map(static fn(CartEntry $entry): ProductRequest => $entry->request(), $cartSnapshot->entries()),
                CheckoutSource::Cart,
            ),
            shippingContext: $shippingContext,
        );

        // Hooks can change the Cart while we resolve products or shipping.
        // Keep the final Cart read and binding under the same session lock.
        $browserAttempt = SessionWriteLock::run($this->session, function () use (
            $checkoutSubmissionInput,
            $browserAttemptContext,
            $cartSnapshot,
            $newPurchase,
            $acceptedAt,
        ): BrowserAttempt {
            $currentCartSnapshot = $this->cartStore->read();

            if (
                $currentCartSnapshot->id() !== $cartSnapshot->id()
                || $currentCartSnapshot->revision() !== $cartSnapshot->revision()
            ) {
                throw new CheckoutInputException(CartErrorCode::REVISION_CONFLICT);
            }

            return $this->browserAttemptStore->bindAttempt(
                checkoutSubmissionInput: $checkoutSubmissionInput,
                browserAttemptContext: $browserAttemptContext,
                boundAt: $acceptedAt,
                attemptBinding: $newPurchase->binding,
            );
        });

        return new CheckoutSubmission($browserAttempt, $newPurchase);
    }
}
