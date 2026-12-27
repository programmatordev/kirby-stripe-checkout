<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/**
 * Parsed browser choices, before product resolution or purchase binding.
 *
 * @internal
 */
final readonly class CheckoutSubmissionInput
{
    private const INVALID_STORED_INPUT_MESSAGE = 'Invalid stored Checkout submission input.';

    public function __construct(
        private CheckoutSource $checkoutSource,
        private AttemptToken $attemptToken,
        private ?string $cartRevision,
        private ?DirectSelection $directSelection,
    ) {}

    public function directFingerprint(): ?string
    {
        return $this->directSelection?->fingerprint();
    }

    public function checkoutSource(): CheckoutSource
    {
        return $this->checkoutSource;
    }

    public function attemptToken(): AttemptToken
    {
        return $this->attemptToken;
    }

    /**
     * A repeated edit can arrive with the original form token.
     * Retry fields and Embedded resume must carry the token of the Order that accepted the edit.
     */
    public function forAttempt(BrowserAttempt $attempt): self
    {
        if ($this->attemptToken === $attempt->token()) {
            return $this;
        }

        return new self(
            checkoutSource: $this->checkoutSource,
            attemptToken: $attempt->token(),
            cartRevision: $this->cartRevision,
            directSelection: $this->directSelection,
        );
    }

    public function cartRevision(): ?string
    {
        return $this->cartRevision;
    }

    public function directSelection(): DirectSelection
    {
        return $this->directSelection ?? throw new \LogicException('Direct Checkout input requires a selection.');
    }

    /**
     * @return array{
     *     source: string,
     *     attemptToken: string,
     *     revision?: string,
     *     items?: list<array{reference: string, quantity: int, options?: array<string, string>}>,
     *     shippingCountry?: string
     * }
     */
    public function toFormData(): array
    {
        $data = [
            'source' => $this->checkoutSource->value,
            'attemptToken' => $this->attemptToken->value(),
        ];

        if ($this->checkoutSource === CheckoutSource::Cart) {
            if ($this->cartRevision === null) {
                throw new \LogicException('Cart Checkout input requires a revision.');
            }

            $data['revision'] = $this->cartRevision;

            return $data;
        }

        $directSelection = $this->directSelection();
        $data['items'] = array_map(static function (ProductRequest $item): array {
            $data = [
                'reference' => $item->reference(),
                'quantity' => $item->quantity(),
            ];
            $options = $item->selectedOptions();

            if ($options !== []) {
                $data['options'] = $options;
            }

            return $data;
        }, $directSelection->items);

        if ($directSelection->shippingCountry !== null) {
            $data['shippingCountry'] = $directSelection->shippingCountry;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function toSessionData(): array
    {
        return [
            'source' => $this->checkoutSource->value,
            'attemptToken' => $this->attemptToken->value(),
            'cartRevision' => $this->cartRevision,
            'items' => array_map(ProductRequestData::toArray(...), $this->directSelection->items ?? []),
            'shippingCountry' => $this->directSelection?->shippingCountry,
        ];
    }

    public static function fromSessionData(mixed $data): self
    {
        if (
            is_array($data) === false
            || array_diff(array_keys($data), ['source', 'attemptToken', 'cartRevision', 'items', 'shippingCountry']) !== []
        ) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        $checkoutSource = is_string($data['source'] ?? null)
            ? CheckoutSource::tryFrom($data['source'])
            : null;
        $attemptToken = $data['attemptToken'] ?? null;
        $cartRevision = $data['cartRevision'] ?? null;
        $shippingCountry = $data['shippingCountry'] ?? null;

        if ($checkoutSource === null || is_string($attemptToken) === false) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        if ($cartRevision !== null && is_string($cartRevision) === false) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        if ($shippingCountry !== null && is_string($shippingCountry) === false) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        $storedItems = $data['items'] ?? null;

        if ($checkoutSource === CheckoutSource::Cart && ($cartRevision === null || $storedItems !== [] || $shippingCountry !== null)) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        if ($checkoutSource === CheckoutSource::Direct && $cartRevision !== null) {
            throw new \InvalidArgumentException(self::INVALID_STORED_INPUT_MESSAGE);
        }

        $directSelection = $checkoutSource === CheckoutSource::Direct
            ? new DirectSelection(ProductRequestData::parseList($storedItems), $shippingCountry)
            : null;

        return new self(
            checkoutSource: $checkoutSource,
            attemptToken: new AttemptToken($attemptToken),
            cartRevision: $cartRevision,
            directSelection: $directSelection,
        );
    }
}
