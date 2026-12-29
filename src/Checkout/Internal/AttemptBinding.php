<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;

/**
 * Compares the actor and canonical source/context bound to an already matched token.
 * Actor identity belongs to the attempt, not the cart:
 * changing users preserves selections but must not allow reuse of another actor's attempt binding.
 *
 * @internal No attempt lookup, persistence, or Session reuse happens here.
 */
final readonly class AttemptBinding
{
    private function __construct(
        private CheckoutSource $checkoutSource,
        private ?string $userUuid,
        private ?string $guestReference,
        private ?string $cartRevision,
        private string $fingerprint,
    ) {}

    public static function fromBrowserAttempt(BrowserAttempt $browserAttempt): self
    {
        // Compare the Order against the fingerprint retained independently by the browser session.
        // Recomputing it from today's catalogue would reject valid retries after a price change.
        $browserAttemptContext = $browserAttempt->context();

        return new self(
            checkoutSource: $browserAttemptContext->checkoutSource(),
            userUuid: $browserAttemptContext->userUuid(),
            guestReference: $browserAttemptContext->guestReference(),
            cartRevision: $browserAttemptContext->cartRevision(),
            fingerprint: $browserAttempt->bindingFingerprint() ?? throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT),
        );
    }

    /** @param list<array<string, mixed>> $selection */
    private static function fromSelection(
        CheckoutSource $checkoutSource,
        ?string $userUuid,
        ?string $guestReference,
        string $contextFingerprint,
        ?string $cartId,
        ?string $cartRevision,
        array $selection,
    ): self {
        if (($userUuid === null) === ($guestReference === null)) {
            throw new InvalidArgumentException('An attempt requires exactly one actor.');
        }

        if ($userUuid !== null) {
            ProductData::reference($userUuid);

            if (str_starts_with($userUuid, 'user://') === false || strlen($userUuid) <= 7) {
                throw new InvalidArgumentException('An authenticated actor requires a Kirby User UUID.');
            }
        }

        if ($guestReference !== null) {
            ProductData::identifier($guestReference);
        }

        if (preg_match('/\A[a-f0-9]{64}\z/', $contextFingerprint) !== 1) {
            throw new InvalidArgumentException('The context fingerprint must be a SHA-256 digest.');
        }

        // Ordered tuples avoid delimiter ambiguity and preserve direct-item order.
        // The caller supplies the fingerprint of fully resolved Checkout context;
        // these selection-only values cannot represent prices or navigation yet.
        $fingerprint = hash('sha256', json_encode([
            $checkoutSource->value,
            $userUuid,
            $guestReference,
            $contextFingerprint,
            $cartId,
            $cartRevision,
            $selection,
        ], JSON_THROW_ON_ERROR));

        return new self(
            checkoutSource: $checkoutSource,
            userUuid: $userUuid,
            guestReference: $guestReference,
            cartRevision: $cartRevision,
            fingerprint: $fingerprint,
        );
    }

    public static function cart(
        CartSnapshot $cart,
        string $contextFingerprint,
        ?string $userUuid = null,
        ?string $guestReference = null,
    ): self {
        if ($cart->entries() === []) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        // Cart identity/revision identify selection state.
        // The separate request context fingerprint must still cover current commerce facts,
        // which can change without a cart mutation (for example, a merchant changing a price).
        return self::fromSelection(
            checkoutSource: CheckoutSource::Cart,
            userUuid: $userUuid,
            guestReference: $guestReference,
            contextFingerprint: $contextFingerprint,
            cartId: $cart->id(),
            cartRevision: $cart->revision(),
            selection: [],
        );
    }

    /** @param array<array-key, ProductRequest> $items Merged canonical product requests. */
    public static function direct(
        array $items,
        string $contextFingerprint,
        ?string $userUuid = null,
        ?string $guestReference = null,
    ): self {
        if (array_is_list($items) === false || $items === [] || count($items) > ProductRequestNormalizer::MAX_ENTRIES) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        return self::fromSelection(
            checkoutSource: CheckoutSource::Direct,
            userUuid: $userUuid,
            guestReference: $guestReference,
            contextFingerprint: $contextFingerprint,
            cartId: null,
            cartRevision: null,
            selection: array_map(ProductRequestData::toArray(...), $items),
        );
    }

    public function checkoutSource(): CheckoutSource
    {
        return $this->checkoutSource;
    }

    public function fingerprint(): string
    {
        return $this->fingerprint;
    }

    public function cartRevision(): ?string
    {
        return $this->cartRevision;
    }

    public function assertMatches(self $attemptBinding): void
    {
        if (hash_equals($this->fingerprint, $attemptBinding->fingerprint) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    public function assertMatchesFingerprint(string $fingerprint): void
    {
        if (hash_equals($fingerprint, $this->fingerprint) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    public function assertCompatibleCheckout(CheckoutContext $checkoutContext, ?string $guestReference): void
    {
        $this->assertCompatibleActorAndSource($checkoutContext->checkoutSource(), $checkoutContext->userUuid(), $guestReference);
    }

    public function assertCompatibleBrowserContext(BrowserAttemptContext $browserAttemptContext): void
    {
        $this->assertCompatibleActorAndSource(
            $browserAttemptContext->checkoutSource(),
            $browserAttemptContext->userUuid(),
            $browserAttemptContext->guestReference(),
        );

        if ($this->cartRevision !== $browserAttemptContext->cartRevision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    public function assertCompatibleOrder(OrderCreationContext $orderCreationContext, ?string $guestReference): void
    {
        $this->assertCompatibleActorAndSource($orderCreationContext->checkoutSource(), $orderCreationContext->userUuid(), $guestReference);

        // CheckoutContext carries resolved purchase facts, not cart state.
        // The Order also preserves the revision from which this attempt was prepared.
        if ($this->cartRevision !== $orderCreationContext->cartRevision()) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    private function assertCompatibleActorAndSource(
        CheckoutSource $checkoutSource,
        ?string $userUuid,
        ?string $guestReference,
    ): void {
        if (
            $this->checkoutSource !== $checkoutSource
            || $this->userUuid !== $userUuid
            || $this->guestReference !== $guestReference
        ) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }
}
