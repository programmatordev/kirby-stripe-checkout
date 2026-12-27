<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartStoreInterface;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\PersistenceErrorCode;
use ProgrammatorDev\StripeCheckout\Kirby\SessionWriteLock;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/**
 * Authorizes one submission and identifies a saved Order before resolving a new purchase.
 * The HTTP edge supplies parsed input after verifying transport, CSRF and origin requirements.
 *
 * @internal
 */
final readonly class CheckoutSubmissionFactory
{
    public function __construct(
        private App $kirby,
        private Configuration $configuration,
        private CheckoutResolver $resolver,
        private CheckoutPreparationFactory $checkoutPreparationFactory,
        private CartStoreInterface $cartStore,
        private CompletedCheckoutCartClearer $cartClearer,
        private BrowserAttemptStore $attemptStore,
        private OrderPageStore $orderPageStore,
    ) {}

    public function create(CheckoutSubmissionInput $input, DateTimeImmutable $acceptedAt): CheckoutSubmission
    {
        return $this->createAuthorized(
            authorization: $this->authorize($input, $acceptedAt),
            acceptedAt: $acceptedAt,
        );
    }

    public function authorize(CheckoutSubmissionInput $input, DateTimeImmutable $checkedAt): CheckoutSubmissionAuthorization
    {
        $uiMode = $this->configuration->settings()->uiMode();

        $cart = $input->checkoutSource() === CheckoutSource::Cart ? $this->submittedCart($input) : null;
        $context = BrowserAttemptContext::capture(
            checkoutSource: $input->checkoutSource(),
            uiMode: $uiMode,
            languageCode: $this->kirby->languageCode(),
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: (string) $this->kirby->csrf(),
            cart: $cart,
        );
        // Verify browser authority before resolver callbacks; purchase acceptance follows successful resolution.
        $attempt = $cart !== null
            ? $this->attemptStore->load($input->attemptToken(), $context, $checkedAt)
            : $this->attemptStore->loadDirect($input, $context, $checkedAt);

        return new CheckoutSubmissionAuthorization(
            input: $input->forAttempt($attempt),
            attempt: $attempt,
            context: $context,
            cart: $cart,
        );
    }

    public function createAuthorized(
        CheckoutSubmissionAuthorization $authorization,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        $input = $authorization->input();
        $attempt = $authorization->attempt();

        if ($attempt->boundAt() !== null) {
            if ($attempt->conflictsWithDirectInput($input)) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            $pageUuid = OrderData::pageUuid($attempt->token()->orderUuid());
            $orderData = $this->orderPageStore->orderData($pageUuid);

            if ($orderData !== null) {
                return new CheckoutSubmission($attempt, new SavedPurchase($orderData));
            }

            // A temporarily unavailable Order must never be recreated under the same token.
            if ($attempt->orderPersisted()) {
                throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }
        }

        return $this->createNewSubmission($authorization, $acceptedAt);
    }

    /** Resolve and bind a purchase only after the caller has ruled out recovery of a saved Order. */
    public function createNewSubmission(
        CheckoutSubmissionAuthorization $authorization,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        $cart = $authorization->cart();

        return $cart !== null
            ? $this->createCartSubmission($authorization, $cart, $acceptedAt)
            : $this->createDirectSubmission($authorization, $acceptedAt);
    }

    private function submittedCart(CheckoutSubmissionInput $input): CartSnapshot
    {
        if ($this->configuration->cartEnabled() === false) {
            throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        // Use one snapshot for the revision, selections and country.
        $cart = $this->cartStore->read();

        if ($input->cartRevision() !== $cart->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        return $cart;
    }

    private function createCartSubmission(
        CheckoutSubmissionAuthorization $authorization,
        CartSnapshot $cart,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        // Another Checkout can complete the Cart after this token is bound but before its Order is saved.
        $currentCart = $this->cartClearer->clearIfCheckoutCompleted($acceptedAt, $cart);

        if ($currentCart->revision() !== $cart->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        $purchase = $this->prepareNewPurchase($authorization);

        // Hooks can change the Cart while we resolve products or shipping.
        // Keep the final Cart read and binding under the same session lock.
        $attempt = SessionWriteLock::run($this->kirby->session(), function () use ($authorization, $cart, $purchase, $acceptedAt): BrowserAttempt {
            $currentCart = $this->cartStore->read();

            if ($currentCart->id() !== $cart->id() || $currentCart->revision() !== $cart->revision()) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            return $this->attemptStore->bind(
                input: $authorization->input(),
                context: $authorization->context(),
                boundAt: $acceptedAt,
                binding: $purchase->binding,
            );
        });

        return new CheckoutSubmission($attempt, $purchase);
    }

    private function createDirectSubmission(
        CheckoutSubmissionAuthorization $authorization,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        $input = $authorization->input();
        $context = $authorization->context();
        $purchase = $this->prepareNewPurchase($authorization);

        // Use the binding seen at authorization. A concurrent first submission cannot turn this one into an edit.
        $attempt = $authorization->attempt()->conflictsWithDirectInput($input)
            ? $this->attemptStore->bindDirectChange($input, $context, $acceptedAt, $purchase->binding)
            : $this->attemptStore->bind($input, $context, $acceptedAt, $purchase->binding);

        return new CheckoutSubmission($attempt, $purchase);
    }

    private function prepareNewPurchase(CheckoutSubmissionAuthorization $authorization): NewPurchase
    {
        $input = $authorization->input();
        $cart = $authorization->cart();
        $context = $authorization->context();

        if ($cart !== null) {
            $shippingContext = $this->resolver->shippingContext($cart->shippingCountry());
            $checkoutContext = $this->cartCheckoutContext($cart);
        } else {
            $directSelection = $input->directSelection();
            $shippingContext = $this->resolver->directShippingContext($directSelection->shippingCountry);
            $checkoutContext = $this->resolver->directCheckoutContext($directSelection);
        }

        // A rejected destination must leave the token free for a correction.
        $initiatingShippingSnapshot = $this->checkoutPreparationFactory->initiatingShippingSnapshot($checkoutContext, $shippingContext);

        // Country and shipping tax inputs affect the saved request even when merchandise has not changed.
        // Include them in the binding so a duplicate cannot retarget an accepted purchase.
        $contextFingerprint = hash('sha256', json_encode([
            'checkout' => CheckoutContextFingerprint::fromCheckout($checkoutContext),
            'shippingCountry' => $shippingContext->shippingCountry(),
            'shippingTaxBehavior' => $shippingContext->taxBehavior()->value,
            'shippingTaxCode' => $shippingContext->taxCode(),
        ], JSON_THROW_ON_ERROR));
        $binding = $cart !== null
            ? AttemptBinding::cart(
                cart: $cart,
                contextFingerprint: $contextFingerprint,
                userUuid: $context->userUuid(),
                guestReference: $context->guestReference(),
            )
            : AttemptBinding::direct(
                items: $input->directSelection()->items,
                contextFingerprint: $contextFingerprint,
                userUuid: $context->userUuid(),
                guestReference: $context->guestReference(),
            );

        return new NewPurchase(
            checkoutContext: $checkoutContext,
            initiatingShippingSnapshot: $initiatingShippingSnapshot,
            binding: $binding,
        );
    }

    private function cartCheckoutContext(CartSnapshot $cart): CheckoutContext
    {
        if ($cart->entries() === []) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        $lineItems = [];

        foreach ($cart->entries() as $entry) {
            $purchaseItem = $this->resolver->resolveCartPurchase($entry->request());
            $lineItems[] = $this->resolver->checkoutLineItem($purchaseItem);
        }

        return $this->resolver->checkoutContext($lineItems, CheckoutSource::Cart);
    }
}
