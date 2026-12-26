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
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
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

        if ($input->checkoutSource() === CheckoutSource::Cart && $this->configuration->cartEnabled() === false) {
            throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        // Use one snapshot for revision, selections and country so they cannot come from different cart versions.
        $cart = $input->checkoutSource() === CheckoutSource::Cart ? $this->cartStore->read() : null;

        if ($input->cartRevision() !== $cart?->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $context = BrowserAttemptContext::capture(
            checkoutSource: $input->checkoutSource(),
            uiMode: $uiMode,
            languageCode: $this->kirby->languageCode(),
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: (string) $this->kirby->csrf(),
            cart: $cart,
        );
        // Verify browser authority before resolver callbacks; purchase acceptance follows successful resolution.
        $attempt = $this->attemptStore->load($input->attemptToken(), $context, $checkedAt);

        return new CheckoutSubmissionAuthorization(
            input: $input,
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
        $cart = $authorization->cart();

        // A webhook may have completed this Cart since the form was rendered, even in another language.
        // Bound retries already check their own saved Order.
        if ($cart !== null && $attempt->boundAt() === null) {
            $currentCart = $this->cartClearer->clearIfCheckoutCompleted($acceptedAt, $cart);

            if ($currentCart->revision() !== $cart->revision()) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
            }
        }

        if ($attempt->conflictsWithDirectInput($input)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        $replaceableOrderPageUuids = [];

        foreach ($this->attemptStore->recoveryCandidates($attempt, $acceptedAt) as $candidate) {
            $pageUuid = OrderData::pageUuid($candidate->token()->orderUuid());
            $data = $this->orderPageStore->orderData($pageUuid);

            if ($data === null) {
                // Only an interrupted first submission can still prepare an Order for this binding.
                if ($candidate->orderPersisted()) {
                    throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
                }

                break;
            }

            // Only a different Cart action can replace a definitively failed or expired attempt.
            $allowsCartReplacement = in_array($data['checkoutStatus'], [CheckoutStatus::CreationFailed->value, CheckoutStatus::Expired->value], true);

            if ($attempt->boundAt() === null && $allowsCartReplacement) {
                $replaceableOrderPageUuids[] = $pageUuid;
                continue;
            }

            return new CheckoutSubmission(
                input: $input,
                attempt: $candidate,
                purchase: new SavedPurchase($data),
            );
        }

        $purchase = $this->prepareNewPurchase($authorization);

        // Hooks can change the Cart while we resolve products or shipping.
        // Keep the final Cart read and binding under the same session lock.
        $attempt = SessionWriteLock::run($this->kirby->session(), function () use (
            $authorization,
            $cart,
            $purchase,
            $acceptedAt,
            $replaceableOrderPageUuids,
        ): BrowserAttempt {
            if ($cart !== null) {
                $currentCart = $this->cartStore->read();

                if ($currentCart->id() !== $cart->id() || $currentCart->revision() !== $cart->revision()) {
                    throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
                }
            }

            return $this->attemptStore->bind(
                input: $authorization->input(),
                context: $authorization->context(),
                boundAt: $acceptedAt,
                binding: $purchase->binding,
                replaceableOrderPageUuids: $replaceableOrderPageUuids,
            );
        });

        return new CheckoutSubmission(
            input: $input,
            attempt: $attempt,
            purchase: $purchase,
        );
    }

    private function prepareNewPurchase(CheckoutSubmissionAuthorization $authorization): NewPurchase
    {
        $input = $authorization->input();
        $cart = $authorization->cart();
        $context = $authorization->context();

        $shippingContext = $cart !== null
            ? $this->resolver->shippingContext($cart->shippingCountry())
            : $this->resolver->directShippingContext($input->directSelection()->shippingCountry);
        $checkoutContext = $cart !== null
            ? $this->cartCheckoutContext($cart)
            : $this->resolver->directCheckoutContext($input->directSelection());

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
