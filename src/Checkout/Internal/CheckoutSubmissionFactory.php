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
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/**
 * Authorizes one submission, resolves its facts once, and atomically accepts its purchase binding.
 * The HTTP edge supplies parsed input after verifying transport, CSRF and origin requirements.
 * Shipping quotation and Order/Session mutation belong to CheckoutSessionCreator.
 *
 * @internal
 */
final readonly class CheckoutSubmissionFactory
{
    public function __construct(
        private App $kirby,
        private Configuration $configuration,
        private CheckoutResolver $resolver,
        private CartStoreInterface $cartStore,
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
        $cart = $authorization->cart();
        $context = $authorization->context();

        $shipping = $cart !== null
            ? $this->resolver->shippingContext($cart->shippingCountry())
            : $this->resolver->directShippingContext($input->directSelection()->shippingCountry);

        if ($authorization->attempt()->conflictsWithDirectInput($input)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // Browser authorization releases its native lock before any project/product or provider resolution.
        $checkout = $cart !== null
            ? $this->cartCheckoutContext($cart)
            : $this->resolver->directCheckoutContext($input->directSelection());

        // Country and shipping tax inputs affect the saved request even when merchandise has not changed.
        // Include them in the binding so a duplicate cannot retarget an accepted purchase.
        $contextFingerprint = hash('sha256', json_encode([
            'checkout' => CheckoutContextFingerprint::fromCheckout($checkout),
            'shippingCountry' => $shipping->shippingCountry(),
            'shippingTaxBehavior' => $shipping->taxBehavior()->value,
            'shippingTaxCode' => $shipping->taxCode(),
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
        // Read terminal Order evidence before taking the native session lock; Order storage must not extend that lock.
        $nonBlockingOrderPageUuids = $cart === null
            ? []
            : $this->nonBlockingOrderPageUuids($cart, $acceptedAt);
        // A competitor may bind while resolution runs; the store compares the winning fingerprint under its native lock.
        $attempt = $this->attemptStore->bind(
            token: $input->attemptToken(),
            context: $context,
            binding: $binding,
            acceptedInput: $input,
            boundAt: $acceptedAt,
            nonBlockingOrderPageUuids: $nonBlockingOrderPageUuids,
        );

        return new CheckoutSubmission(
            // A competing Cart tab may have won with a different token.
            acceptedInput: $attempt->acceptedInput() ?? $input,
            attempt: $attempt,
            checkout: $checkout,
            shipping: $shipping,
            binding: $binding,
        );
    }

    /** @return list<string> */
    private function nonBlockingOrderPageUuids(CartSnapshot $cart, DateTimeImmutable $checkedAt): array
    {
        $nonBlockingOrderPageUuids = [];

        foreach ($this->attemptStore->acceptedOrderPageUuidsForCart($cart, $checkedAt) as $pageUuid) {
            $data = $this->orderPageStore->orderData($pageUuid);

            if ($data === null) {
                continue;
            }

            $checkoutStatus = CheckoutStatus::from(OrderData::string($data['checkoutStatus']));

            if (in_array($checkoutStatus, [CheckoutStatus::CreationFailed, CheckoutStatus::Expired], true)) {
                $nonBlockingOrderPageUuids[] = $pageUuid;
            }
        }

        return $nonBlockingOrderPageUuids;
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
