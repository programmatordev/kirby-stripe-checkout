<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutError;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use Throwable;

/** @internal A Hosted redirect keeps its attempt even when no selection can be restored. */
final readonly class CheckoutFormFailure
{
    private const INVALID_FAILURE_MESSAGE = 'Invalid Checkout form failure data.';

    public function __construct(
        public CheckoutError $checkoutError,
        public CheckoutFormFailureContext $checkoutFormFailureContext,
        public CheckoutRecoveryDecision $decision,
        public AttemptToken $attemptToken,
        public ?CheckoutSubmissionInput $retryInput,
        public int $expiresAt,
    ) {}

    public function forForm(BrowserAttemptContext $browserAttemptContext, string $initiatingUrl): ?self
    {
        if ($this->checkoutFormFailureContext->matchesForm($browserAttemptContext, $initiatingUrl) === false) {
            return null;
        }

        if ($this->checkoutFormFailureContext->uiMode === $browserAttemptContext->uiMode()) {
            return $this;
        }

        // A mode switch can discard a validation error, but cannot turn a protected retry into a second purchase.
        if ($this->decision !== CheckoutRecoveryDecision::Fresh) {
            throw new CheckoutInputException(CheckoutErrorCode::ATTEMPT_CONFLICT);
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'error' => $this->checkoutError->toArray(),
            'context' => $this->checkoutFormFailureContext->toArray(),
            'decision' => $this->decision->value,
            'expiresAt' => $this->expiresAt,
        ];

        if ($this->retryInput !== null) {
            $data['retryInput'] = $this->retryInput->toSessionData();
        } else {
            $data['attemptToken'] = $this->attemptToken->value();
        }

        return $data;
    }

    public static function fromArray(mixed $data): self
    {
        if (
            is_array($data) === false
            || array_diff(array_keys($data), ['error', 'context', 'decision', 'attemptToken', 'retryInput', 'expiresAt']) !== []
            || is_array($data['error'] ?? null) === false
            || is_string($data['decision'] ?? null) === false
        ) {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE);
        }

        $errorData = $data['error'];

        if (array_diff(array_keys($errorData), ['code', 'message', 'retryable']) !== []) {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE);
        }

        $code = $errorData['code'] ?? null;
        $message = $errorData['message'] ?? null;
        $retryable = $errorData['retryable'] ?? null;
        $expiresAt = $data['expiresAt'] ?? null;

        if (is_string($code) === false || $code === '' || array_key_exists(Catalogue::PREFIX . $code, Catalogue::bundled()['en']) === false) {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE);
        }

        if (is_string($message) === false || $message === '') {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE);
        }

        if (is_bool($retryable) === false || is_int($expiresAt) === false || $expiresAt < 0) {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE);
        }

        try {
            if (is_string($data['attemptToken'] ?? null)) {
                $attemptToken = new AttemptToken($data['attemptToken']);
                $retryInput = null;
            } else {
                $retryInput = CheckoutSubmissionInput::fromSessionData($data['retryInput'] ?? null);
                $attemptToken = $retryInput->attemptToken();
            }

            return new self(
                checkoutError: new CheckoutError($code, $message, $retryable),
                checkoutFormFailureContext: CheckoutFormFailureContext::fromArray($data['context'] ?? null),
                decision: CheckoutRecoveryDecision::from($data['decision']),
                attemptToken: $attemptToken,
                retryInput: $retryInput,
                expiresAt: $expiresAt,
            );
        } catch (Throwable $error) {
            throw new InvalidArgumentException(self::INVALID_FAILURE_MESSAGE, previous: $error);
        }
    }
}
