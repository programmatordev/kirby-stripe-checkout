<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;

/** @internal Browser and initiating-page binding for one redirected form failure. */
final readonly class CheckoutFormFailureContext
{
    private const INVALID_CONTEXT_MESSAGE = 'Invalid Checkout form failure context.';

    private function __construct(
        private CheckoutSource $checkoutSource,
        public UiMode $uiMode,
        private ?string $languageCode,
        private ?string $userUuid,
        private ?string $guestReference,
        private string $initiatingUrl,
        private ?string $formId,
    ) {}

    public static function fromAttempt(BrowserAttempt $browserAttempt): self
    {
        $browserAttemptContext = $browserAttempt->context();

        return new self(
            checkoutSource: $browserAttemptContext->checkoutSource(),
            uiMode: $browserAttemptContext->uiMode(),
            languageCode: $browserAttemptContext->languageCode(),
            userUuid: $browserAttemptContext->userUuid(),
            guestReference: $browserAttemptContext->guestReference(),
            initiatingUrl: $browserAttempt->initiatingUrl(),
            formId: $browserAttemptContext->formId(),
        );
    }

    public function matchesForm(BrowserAttemptContext $browserAttemptContext, string $initiatingUrl): bool
    {
        // Cart revision belongs to exact retry authorization, not error presentation.
        // A changed cart may receive a fresh action while still showing the preceding failure.
        return $this->checkoutSource === $browserAttemptContext->checkoutSource()
            && $this->formId === $browserAttemptContext->formId()
            && $this->languageCode === $browserAttemptContext->languageCode()
            && $this->userUuid === $browserAttemptContext->userUuid()
            && $this->guestReference === $browserAttemptContext->guestReference()
            && hash_equals($this->initiatingUrl, $initiatingUrl);
    }

    /** @return array<string, string|null> */
    public function toArray(): array
    {
        return [
            'source' => $this->checkoutSource->value,
            'uiMode' => $this->uiMode->value,
            'languageCode' => $this->languageCode,
            'userUuid' => $this->userUuid,
            'guestReference' => $this->guestReference,
            'initiatingUrl' => $this->initiatingUrl,
            'formId' => $this->formId,
        ];
    }

    public static function fromArray(mixed $data): self
    {
        if (
            is_array($data) === false
            || array_diff(array_keys($data), ['source', 'uiMode', 'languageCode', 'userUuid', 'guestReference', 'initiatingUrl', 'formId']) !== []
        ) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        $checkoutSource = is_string($data['source'] ?? null) ? CheckoutSource::tryFrom($data['source']) : null;
        $uiMode = is_string($data['uiMode'] ?? null) ? UiMode::tryFrom($data['uiMode']) : null;
        $languageCode = self::nullableString($data, 'languageCode');
        $userUuid = self::nullableString($data, 'userUuid');
        $guestReference = self::nullableString($data, 'guestReference');
        $initiatingUrl = $data['initiatingUrl'] ?? null;

        if ($checkoutSource === null || $uiMode === null) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        if (($userUuid === null) === ($guestReference === null)) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        if (is_string($initiatingUrl) === false || CheckoutUrlValidator::isPersistedDestination($initiatingUrl, false) === false) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        return new self(
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
            languageCode: $languageCode,
            userUuid: $userUuid,
            guestReference: $guestReference,
            initiatingUrl: $initiatingUrl,
            formId: isset($data['formId']) ? self::nullableString($data, 'formId') : null,
        );
    }

    /** @param array<array-key, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        if (array_key_exists($key, $data) === false) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        $value = $data[$key];

        if ($value !== null && (is_string($value) === false || $value === '')) {
            throw new InvalidArgumentException(self::INVALID_CONTEXT_MESSAGE);
        }

        return $value;
    }
}
