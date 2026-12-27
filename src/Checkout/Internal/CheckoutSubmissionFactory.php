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
        private CheckoutResolver $checkoutResolver,
        private CheckoutPreparationFactory $checkoutPreparationFactory,
        private CartStoreInterface $cartStore,
        private CompletedCheckoutCartClearer $completedCheckoutCartClearer,
        private BrowserAttemptStore $browserAttemptStore,
        private OrderPageStore $orderPageStore,
    ) {}

    public function create(
        CheckoutSubmissionInput $checkoutSubmissionInput,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        return $this->createAuthorized(
            checkoutSubmissionAuthorization: $this->authorize($checkoutSubmissionInput, $acceptedAt),
            acceptedAt: $acceptedAt,
        );
    }

    public function authorize(
        CheckoutSubmissionInput $checkoutSubmissionInput,
        DateTimeImmutable $checkedAt,
    ): CheckoutSubmissionAuthorization {
        $uiMode = $this->configuration->settings()->uiMode();

        $cartSnapshot = $checkoutSubmissionInput->checkoutSource() === CheckoutSource::Cart
            ? $this->submittedCart($checkoutSubmissionInput)
            : null;
        $browserAttemptContext = BrowserAttemptContext::capture(
            checkoutSource: $checkoutSubmissionInput->checkoutSource(),
            uiMode: $uiMode,
            languageCode: $this->kirby->languageCode(),
            userUuid: $this->kirby->user()?->uuid()?->toString(),
            csrf: (string) $this->kirby->csrf(),
            cart: $cartSnapshot,
        );

        // Verify browser authority before product and shipping callbacks can run.
        $browserAttempt = $this->browserAttemptStore->loadByToken($checkoutSubmissionInput->attemptToken(), $browserAttemptContext, $checkedAt);

        return new CheckoutSubmissionAuthorization(
            checkoutSubmissionInput: $checkoutSubmissionInput,
            browserAttempt: $browserAttempt,
            cartSnapshot: $cartSnapshot,
        );
    }

    public function createAuthorized(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        $browserAttempt = $checkoutSubmissionAuthorization->attempt();

        if ($browserAttempt->boundAt() !== null) {
            $pageUuid = OrderData::pageUuid($browserAttempt->token()->orderUuid());
            $orderData = $this->orderPageStore->orderData($pageUuid);

            // Browser Back can restore a Direct form whose token already belongs to a different selection.
            // If another request binds the token after authorization, bindAttempt() must reject different choices.
            if ($browserAttempt->conflictsWithDirectInput($checkoutSubmissionAuthorization->input())) {
                return match ($orderData['checkoutStatus'] ?? null) {
                    CheckoutStatus::Open->value,
                    CheckoutStatus::Expired->value,
                    CheckoutStatus::CreationFailed->value => $this->createDirectSubmission(
                        checkoutSubmissionAuthorization: $checkoutSubmissionAuthorization,
                        acceptedAt: $acceptedAt,
                        issueNewAttempt: true,
                    ),
                    default => throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT),
                };
            }

            if ($orderData !== null) {
                return new CheckoutSubmission($browserAttempt, new SavedPurchase($orderData));
            }

            // A temporarily unavailable Order must never be recreated under the same token.
            if ($browserAttempt->orderPersisted()) {
                throw new OrderStorageException(PersistenceErrorCode::ORDER_UNAVAILABLE);
            }
        }

        $cartSnapshot = $checkoutSubmissionAuthorization->cart();

        return $cartSnapshot !== null
            ? $this->createCartSubmission($checkoutSubmissionAuthorization, $cartSnapshot, $acceptedAt)
            : $this->createDirectSubmission($checkoutSubmissionAuthorization, $acceptedAt);
    }

    private function submittedCart(CheckoutSubmissionInput $checkoutSubmissionInput): CartSnapshot
    {
        if ($this->configuration->cartEnabled() === false) {
            throw new CheckoutInputException(CheckoutErrorCode::CART_DISABLED);
        }

        // Use one snapshot for the revision, selections and country.
        $cartSnapshot = $this->cartStore->read();

        if ($checkoutSubmissionInput->cartRevision() !== $cartSnapshot->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        return $cartSnapshot;
    }

    private function createCartSubmission(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        CartSnapshot $cartSnapshot,
        DateTimeImmutable $acceptedAt,
    ): CheckoutSubmission {
        // Another Checkout can complete the Cart after this token is bound but before its Order is saved.
        $currentCartSnapshot = $this->completedCheckoutCartClearer->clearIfCheckoutCompleted($acceptedAt, $cartSnapshot);

        if ($currentCartSnapshot->revision() !== $cartSnapshot->revision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CLOSED);
        }

        $newPurchase = $this->prepareNewPurchase($checkoutSubmissionAuthorization);

        // Hooks can change the Cart while we resolve products or shipping.
        // Keep the final Cart read and binding under the same session lock.
        $browserAttempt = SessionWriteLock::run($this->kirby->session(), function () use (
            $checkoutSubmissionAuthorization,
            $cartSnapshot,
            $newPurchase,
            $acceptedAt,
        ): BrowserAttempt {
            $currentCartSnapshot = $this->cartStore->read();

            if (
                $currentCartSnapshot->id() !== $cartSnapshot->id()
                || $currentCartSnapshot->revision() !== $cartSnapshot->revision()
            ) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            return $this->browserAttemptStore->bindAttempt(
                checkoutSubmissionInput: $checkoutSubmissionAuthorization->input(),
                browserAttemptContext: $checkoutSubmissionAuthorization->attempt()->context(),
                boundAt: $acceptedAt,
                attemptBinding: $newPurchase->binding,
            );
        });

        return new CheckoutSubmission($browserAttempt, $newPurchase);
    }

    private function createDirectSubmission(
        CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization,
        DateTimeImmutable $acceptedAt,
        bool $issueNewAttempt = false,
    ): CheckoutSubmission {
        $newPurchase = $this->prepareNewPurchase($checkoutSubmissionAuthorization);
        $checkoutSubmissionInput = $checkoutSubmissionAuthorization->input();
        $browserAttempt = $checkoutSubmissionAuthorization->attempt();

        // A rejected selection must not consume a browser slot or evict another form.
        if ($issueNewAttempt) {
            $browserAttempt = $this->browserAttemptStore->issue($browserAttempt->context(), $browserAttempt->initiatingUrl(), $acceptedAt);
            $checkoutSubmissionInput = $checkoutSubmissionInput->withAttemptToken($browserAttempt->token());
        }

        $browserAttempt = $this->browserAttemptStore->bindAttempt(
            checkoutSubmissionInput: $checkoutSubmissionInput,
            browserAttemptContext: $browserAttempt->context(),
            boundAt: $acceptedAt,
            attemptBinding: $newPurchase->binding,
        );

        return new CheckoutSubmission($browserAttempt, $newPurchase);
    }

    private function prepareNewPurchase(CheckoutSubmissionAuthorization $checkoutSubmissionAuthorization): NewPurchase
    {
        $checkoutSubmissionInput = $checkoutSubmissionAuthorization->input();
        $cartSnapshot = $checkoutSubmissionAuthorization->cart();
        $browserAttemptContext = $checkoutSubmissionAuthorization->attempt()->context();

        if ($cartSnapshot !== null) {
            $shippingContext = $this->checkoutResolver->shippingContext($cartSnapshot->shippingCountry());
            $checkoutContext = $this->cartCheckoutContext($cartSnapshot);
        } else {
            $directSelection = $checkoutSubmissionInput->directSelection();
            $shippingContext = $this->checkoutResolver->directShippingContext($directSelection->shippingCountry);
            $checkoutContext = $this->checkoutResolver->directCheckoutContext($directSelection);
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
        $attemptBinding = $cartSnapshot !== null
            ? AttemptBinding::cart(
                cart: $cartSnapshot,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            )
            : AttemptBinding::direct(
                items: $checkoutSubmissionInput->directSelection()->items,
                contextFingerprint: $contextFingerprint,
                userUuid: $browserAttemptContext->userUuid(),
                guestReference: $browserAttemptContext->guestReference(),
            );

        return new NewPurchase(
            checkoutContext: $checkoutContext,
            initiatingShippingSnapshot: $initiatingShippingSnapshot,
            binding: $attemptBinding,
        );
    }

    private function cartCheckoutContext(CartSnapshot $cartSnapshot): CheckoutContext
    {
        if ($cartSnapshot->entries() === []) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        $lineItems = [];

        foreach ($cartSnapshot->entries() as $entry) {
            $purchaseItem = $this->checkoutResolver->resolveCartPurchase($entry->request());
            $lineItems[] = $this->checkoutResolver->checkoutLineItem($purchaseItem);
        }

        return $this->checkoutResolver->checkoutContext($lineItems, CheckoutSource::Cart);
    }
}
