<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/**
 * An issued action, its first accepted purchase binding and whether recovery requires a saved Order.
 *
 * @internal
 */
final readonly class BrowserAttempt
{
    public function __construct(
        private AttemptToken $attemptToken,
        private BrowserAttemptContext $browserAttemptContext,
        private string $initiatingUrl,
        private int $issuedAt,
        private ?string $bindingFingerprint = null,
        private ?string $directFingerprint = null,
        private ?int $boundAt = null,
        private ?CheckoutSubmissionInput $acceptedInput = null,
        private bool $orderPersisted = false,
    ) {}

    public function token(): AttemptToken
    {
        return $this->attemptToken;
    }

    public function context(): BrowserAttemptContext
    {
        return $this->browserAttemptContext;
    }

    public function initiatingUrl(): string
    {
        return $this->initiatingUrl;
    }

    public function issuedAt(): int
    {
        return $this->issuedAt;
    }

    public function boundAt(): ?int
    {
        return $this->boundAt;
    }

    public function orderPersisted(): bool
    {
        return $this->orderPersisted;
    }

    public function bindingFingerprint(): ?string
    {
        return $this->bindingFingerprint;
    }

    public function acceptedInput(): ?CheckoutSubmissionInput
    {
        return $this->acceptedInput;
    }

    public function conflictsWithDirectInput(CheckoutSubmissionInput $checkoutSubmissionInput): bool
    {
        // Cart choices are already identified by the Cart ID and revision in the browser context.
        return $this->directFingerprint !== null && $this->directFingerprint !== $checkoutSubmissionInput->directFingerprint();
    }

    public function bind(
        AttemptBinding $attemptBinding,
        CheckoutSubmissionInput $acceptedInput,
        int $boundAt,
    ): self {
        $attemptBinding->assertCompatibleBrowserContext($this->browserAttemptContext);

        // Once persistence is confirmed, compare the shopper's choices even if catalogue prices have changed.
        // CheckoutSessionCreator verifies the saved Order against the original binding.
        if ($this->orderPersisted) {
            if ($this->conflictsWithDirectInput($acceptedInput)) {
                throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
            }

            return $this;
        }

        // The creator marks persistence after order.created returns. Until then the full binding must still match.
        if ($this->bindingFingerprint !== null) {
            $attemptBinding->assertMatchesFingerprint($this->bindingFingerprint);

            // Preserve first acceptance: an identical submission cannot refresh browser retention.
            return $this;
        }

        return new self(
            attemptToken: $this->attemptToken,
            browserAttemptContext: $this->browserAttemptContext,
            initiatingUrl: $this->initiatingUrl,
            issuedAt: $this->issuedAt,
            bindingFingerprint: $attemptBinding->fingerprint(),
            directFingerprint: $acceptedInput->directFingerprint(),
            boundAt: $boundAt,
            // Embedded returns need the original form to resume the open Session.
            acceptedInput: $this->browserAttemptContext->uiMode() === UiMode::Embedded ? $acceptedInput : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'pageUuid' => OrderData::pageUuid($this->attemptToken->orderUuid()),
            'context' => $this->browserAttemptContext->toArray(),
            'initiatingUrl' => $this->initiatingUrl,
            'issuedAt' => $this->issuedAt,
            'bindingFingerprint' => $this->bindingFingerprint,
            'directFingerprint' => $this->directFingerprint,
            'boundAt' => $this->boundAt,
            'orderPersisted' => $this->orderPersisted,
            'acceptedInput' => $this->acceptedInput?->toSessionData(),
        ];
    }

    public static function fromArray(mixed $data, ?AttemptToken $attemptToken = null): self
    {
        if (is_array($data) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $initiatingUrl = $data['initiatingUrl'] ?? null;
        $issuedAt = $data['issuedAt'] ?? null;

        if (is_string($initiatingUrl) === false || CheckoutUrlValidator::isPersistedDestination($initiatingUrl, false) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (is_int($issuedAt) === false || $issuedAt < 0) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (
            array_key_exists('bindingFingerprint', $data) === false
            || array_key_exists('boundAt', $data) === false
            || array_key_exists('acceptedInput', $data) === false
        ) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $bindingFingerprint = $data['bindingFingerprint'];
        $directFingerprint = $data['directFingerprint'] ?? null;
        $boundAt = $data['boundAt'];
        $orderPersisted = $data['orderPersisted'] ?? null;
        $acceptedInputData = $data['acceptedInput'];
        $browserAttemptContext = BrowserAttemptContext::fromArray($data['context'] ?? null);

        if ($bindingFingerprint !== null && (is_string($bindingFingerprint) === false || $bindingFingerprint === '')) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($boundAt !== null && (is_int($boundAt) === false || $boundAt < $issuedAt)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        // An incomplete binding record must not be interpreted as an unused form.
        if (($bindingFingerprint === null) !== ($boundAt === null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        // Defaulting a missing flag to false could allow a retry to rebuild a previously saved Stripe request.
        if (is_bool($orderPersisted) === false || ($orderPersisted && $boundAt === null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $isBoundDirect = $bindingFingerprint !== null && $browserAttemptContext->checkoutSource() === CheckoutSource::Direct;

        if ($isBoundDirect && (is_string($directFingerprint) === false || $directFingerprint === '')) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($isBoundDirect === false && $directFingerprint !== null) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $requiresAcceptedInput = $bindingFingerprint !== null && $browserAttemptContext->uiMode() === UiMode::Embedded;

        if ($requiresAcceptedInput !== ($acceptedInputData !== null)) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        try {
            $acceptedInput = $acceptedInputData === null
                ? null
                : CheckoutSubmissionInput::fromSessionData($acceptedInputData);
        } catch (\Throwable $error) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, previous: $error);
        }

        // Embedded returns have no submitted token. Only the accepted input can supply it.
        if ($attemptToken === null) {
            $attemptToken = $acceptedInput?->attemptToken() ?? throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        } elseif ($acceptedInput !== null && hash_equals($attemptToken->value(), $acceptedInput->attemptToken()->value()) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (($data['pageUuid'] ?? null) !== OrderData::pageUuid($attemptToken->orderUuid())) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($acceptedInput !== null && $acceptedInput->directFingerprint() !== $directFingerprint) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return new self(
            attemptToken: $attemptToken,
            browserAttemptContext: $browserAttemptContext,
            initiatingUrl: $initiatingUrl,
            issuedAt: $issuedAt,
            bindingFingerprint: $bindingFingerprint,
            directFingerprint: $directFingerprint,
            boundAt: $boundAt,
            acceptedInput: $acceptedInput,
            orderPersisted: $orderPersisted,
        );
    }

    /** Revalidates an accepted attempt when the raw token is not retained. */
    public static function boundContextFromArray(string $pageUuid, mixed $data): BrowserAttemptContext
    {
        if (is_array($data) === false || ($data['pageUuid'] ?? null) !== $pageUuid) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        try {
            OrderData::uuid($pageUuid);
        } catch (\Throwable $error) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID, previous: $error);
        }

        $initiatingUrl = $data['initiatingUrl'] ?? null;
        $issuedAt = $data['issuedAt'] ?? null;
        $bindingFingerprint = $data['bindingFingerprint'] ?? null;
        $boundAt = $data['boundAt'] ?? null;

        if (is_string($initiatingUrl) === false || CheckoutUrlValidator::isPersistedDestination($initiatingUrl, false) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (is_int($issuedAt) === false || is_int($boundAt) === false || $boundAt < $issuedAt) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (is_string($bindingFingerprint) === false || $bindingFingerprint === '') {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return BrowserAttemptContext::fromArray($data['context'] ?? null);
    }
}
