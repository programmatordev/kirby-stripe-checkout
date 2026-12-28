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
        private AttemptToken $token,
        private BrowserAttemptContext $context,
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
        return $this->token;
    }

    public function context(): BrowserAttemptContext
    {
        return $this->context;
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

    public function conflictsWithDirectInput(CheckoutSubmissionInput $input): bool
    {
        // Cart choices are already identified by the Cart ID and revision in the browser context.
        return $this->directFingerprint !== null && $this->directFingerprint !== $input->directFingerprint();
    }

    public function bind(
        AttemptBinding $binding,
        CheckoutSubmissionInput $acceptedInput,
        int $boundAt,
    ): self {
        $binding->assertCompatibleBrowserContext($this->context);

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
            $binding->assertMatchesFingerprint($this->bindingFingerprint);

            // Preserve first acceptance: an identical submission cannot refresh browser retention.
            return $this;
        }

        return new self(
            token: $this->token,
            context: $this->context,
            initiatingUrl: $this->initiatingUrl,
            issuedAt: $this->issuedAt,
            bindingFingerprint: $binding->fingerprint(),
            directFingerprint: $acceptedInput->directFingerprint(),
            boundAt: $boundAt,
            // Embedded returns need the original form to resume the open Session.
            acceptedInput: $this->context->uiMode() === UiMode::Embedded ? $acceptedInput : null,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'pageUuid' => OrderData::pageUuid($this->token->orderUuid()),
            'context' => $this->context->toArray(),
            'initiatingUrl' => $this->initiatingUrl,
            'issuedAt' => $this->issuedAt,
            'bindingFingerprint' => $this->bindingFingerprint,
            'directFingerprint' => $this->directFingerprint,
            'boundAt' => $this->boundAt,
            'orderPersisted' => $this->orderPersisted,
            'acceptedInput' => $this->acceptedInput?->toSessionData(),
        ];
    }

    public static function fromArray(mixed $data, ?AttemptToken $token = null): self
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
        $context = BrowserAttemptContext::fromArray($data['context'] ?? null);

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

        $isBoundDirect = $bindingFingerprint !== null && $context->checkoutSource() === CheckoutSource::Direct;

        if ($isBoundDirect && (is_string($directFingerprint) === false || $directFingerprint === '')) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($isBoundDirect === false && $directFingerprint !== null) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        $requiresAcceptedInput = $bindingFingerprint !== null && $context->uiMode() === UiMode::Embedded;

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
        if ($token === null) {
            $token = $acceptedInput?->attemptToken() ?? throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        } elseif ($acceptedInput !== null && hash_equals($token->value(), $acceptedInput->attemptToken()->value()) === false) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if (($data['pageUuid'] ?? null) !== OrderData::pageUuid($token->orderUuid())) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        if ($acceptedInput !== null && $acceptedInput->directFingerprint() !== $directFingerprint) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_TOKEN_INVALID);
        }

        return new self(
            token: $token,
            context: $context,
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
