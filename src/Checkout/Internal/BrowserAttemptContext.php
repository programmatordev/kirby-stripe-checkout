<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;

/**
 * Captures browser authority independently of resolved purchase facts.
 *
 * @internal
 */
final readonly class BrowserAttemptContext
{
    private function __construct(
        private CheckoutSource $checkoutSource,
        private UiMode $uiMode,
        private ?string $languageCode,
        private ?string $userUuid,
        private string $csrfFingerprint,
        private ?string $cartId,
        private ?string $cartRevision,
        private ?string $formId,
    ) {}

    /** @param string $csrf The native App::csrf() value, never an unverified transport field. */
    public static function capture(
        CheckoutSource $checkoutSource,
        UiMode $uiMode,
        ?string $languageCode,
        ?string $userUuid,
        string $csrf,
        ?CartSnapshot $cart,
        ?string $formId = null,
    ): self {
        if (($checkoutSource === CheckoutSource::Cart) !== ($cart !== null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        return new self(
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
            languageCode: $languageCode,
            userUuid: $userUuid,
            csrfFingerprint: hash('sha256', $csrf),
            cartId: $cart?->id(),
            cartRevision: $cart?->revision(),
            formId: $formId,
        );
    }

    public function checkoutSource(): CheckoutSource
    {
        return $this->checkoutSource;
    }

    public function formId(): ?string
    {
        return $this->formId;
    }

    public function uiMode(): UiMode
    {
        return $this->uiMode;
    }

    public function languageCode(): ?string
    {
        return $this->languageCode;
    }

    public function userUuid(): ?string
    {
        return $this->userUuid;
    }

    public function guestReference(): ?string
    {
        return self::guestReferenceFromFingerprint($this->userUuid, $this->csrfFingerprint);
    }

    public static function guestReferenceFor(?string $userUuid, string $csrf): ?string
    {
        return self::guestReferenceFromFingerprint($userUuid, hash('sha256', $csrf));
    }

    private static function guestReferenceFromFingerprint(?string $userUuid, string $csrfFingerprint): ?string
    {
        if ($userUuid !== null) {
            return null;
        }

        // Kirby's CSRF value is native session state, not a caller-supplied identity.
        // Its rotation on logout also invalidates earlier guest actions.
        return hash('sha256', 'stripe-checkout.guest:' . $csrfFingerprint);
    }

    public function cartId(): ?string
    {
        return $this->cartId;
    }

    public function cartRevision(): ?string
    {
        return $this->cartRevision;
    }

    public function matchesActor(?string $userUuid, ?string $guestReference): bool
    {
        return $this->userUuid === $userUuid && $this->guestReference() === $guestReference;
    }

    /** The form ID only selects where to present recovery. It is never submitted for authorization. */
    public function assertMatches(self $currentContext): void
    {
        if ($this->userUuid !== $currentContext->userUuid || hash_equals($this->csrfFingerprint, $currentContext->csrfFingerprint) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($this->checkoutSource !== $currentContext->checkoutSource) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($this->uiMode !== $currentContext->uiMode) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        // An existing action keeps its original content, locale and navigation context.
        // Switching language may issue a new bootstrap, but cannot retarget this token.
        if ($this->languageCode !== $currentContext->languageCode) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        if ($this->cartId !== $currentContext->cartId || $this->cartRevision !== $currentContext->cartRevision) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'source' => $this->checkoutSource->value,
            'uiMode' => $this->uiMode->value,
            'languageCode' => $this->languageCode,
            'userUuid' => $this->userUuid,
            'csrfFingerprint' => $this->csrfFingerprint,
            'cartId' => $this->cartId,
            'cartRevision' => $this->cartRevision,
            'formId' => $this->formId,
        ];
    }

    /** Revalidates only the browser contract when reading native session storage. */
    public static function fromArray(mixed $data): self
    {
        if (is_array($data) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $checkoutSource = CheckoutSource::tryFrom(self::requiredString($data, 'source'));
        $uiMode = UiMode::tryFrom(self::requiredString($data, 'uiMode'));

        if ($checkoutSource === null || $uiMode === null) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $cartId = self::nullableString($data, 'cartId');
        $cartRevision = self::nullableString($data, 'cartRevision');

        if ($checkoutSource === CheckoutSource::Cart && ($cartId === null || $cartRevision === null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($checkoutSource === CheckoutSource::Direct && ($cartId !== null || $cartRevision !== null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return new self(
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
            languageCode: self::nullableString($data, 'languageCode'),
            userUuid: self::nullableString($data, 'userUuid'),
            csrfFingerprint: self::requiredString($data, 'csrfFingerprint'),
            cartId: $cartId,
            cartRevision: $cartRevision,
            formId: isset($data['formId']) ? self::requiredString($data, 'formId') : null,
        );
    }

    /** @param array<array-key, mixed> $data */
    private static function requiredString(array $data, string $key): string
    {
        $value = self::nullableString($data, $key);

        return $value ?? throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
    }

    /** @param array<array-key, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        if (array_key_exists($key, $data) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $value = $data[$key];

        if ($value !== null && (is_string($value) === false || $value === '')) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return $value;
    }
}
