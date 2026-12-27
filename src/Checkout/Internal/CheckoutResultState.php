<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\PaymentAction;

/**
 * @internal Persistable browser and destination binding for one Checkout result.
 *
 * Payment actions are temporary presentation evidence and never become canonical Order data.
 */
final readonly class CheckoutResultState
{
    private const INVALID_STATE_MESSAGE = 'Invalid Checkout result state.';

    public function __construct(
        private CheckoutResultReason $reason,
        private ?string $pageUuid,
        private ?string $userUuid,
        private ?string $guestReference,
        private string $destinationUrl,
        private bool $canResumeCheckout,
        private ?string $formId,
        private ?string $paymentIntentId,
        private ?PaymentAction $nextAction,
        private int $expiresAt,
    ) {
        if (($userUuid === null) === ($guestReference === null)) {
            throw new InvalidArgumentException('A Checkout result requires exactly one browser actor.');
        }

        if ($pageUuid !== null) {
            OrderData::uuid($pageUuid);
        }

        if (CheckoutUrlValidator::isPersistedDestination($destinationUrl, false) === false || $expiresAt < 0) {
            throw new InvalidArgumentException('The Checkout result is invalid.');
        }

        if ($canResumeCheckout && ($pageUuid === null || $reason !== CheckoutResultReason::EmbeddedReturn)) {
            throw new InvalidArgumentException('The Checkout result cannot resume.');
        }

        if (($paymentIntentId === null) !== ($nextAction === null)) {
            throw new InvalidArgumentException('The Checkout result payment action is inconsistent.');
        }

        if ($paymentIntentId !== null) {
            OrderData::nonEmptyString($paymentIntentId);

            if ($pageUuid === null || $reason === CheckoutResultReason::HostedCancel) {
                throw new InvalidArgumentException('The Checkout result cannot expose a payment action.');
            }
        }
    }

    public function reason(): CheckoutResultReason
    {
        return $this->reason;
    }

    public function pageUuid(): ?string
    {
        return $this->pageUuid;
    }

    public function canResumeCheckout(): bool
    {
        return $this->canResumeCheckout;
    }

    public function formId(): ?string
    {
        return $this->formId;
    }

    public function paymentIntentId(): ?string
    {
        return $this->paymentIntentId;
    }

    public function nextAction(): ?PaymentAction
    {
        return $this->nextAction;
    }

    public function expiresAt(): int
    {
        return $this->expiresAt;
    }

    public function matches(
        ?string $userUuid,
        ?string $guestReference,
        string $destinationUrl,
    ): bool {
        return $this->userUuid === $userUuid
            && $this->guestReference === $guestReference
            && hash_equals($this->destinationUrl, $destinationUrl);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'reason' => $this->reason->value,
            'pageUuid' => $this->pageUuid,
            'userUuid' => $this->userUuid,
            'guestReference' => $this->guestReference,
            'destinationUrl' => $this->destinationUrl,
            'canResumeCheckout' => $this->canResumeCheckout,
            'formId' => $this->formId,
            'paymentIntentId' => $this->paymentIntentId,
            'nextAction' => $this->nextAction?->toJson(),
            'expiresAt' => $this->expiresAt,
        ];
    }

    public static function fromArray(mixed $data): self
    {
        if (
            is_array($data) === false
            || array_diff(array_keys($data), ['reason', 'pageUuid', 'userUuid', 'guestReference', 'destinationUrl', 'canResumeCheckout', 'formId', 'paymentIntentId', 'nextAction', 'expiresAt']) !== []
        ) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        $reason = is_string($data['reason'] ?? null) ? CheckoutResultReason::tryFrom($data['reason']) : null;
        $pageUuid = self::nullableString($data, 'pageUuid');
        $userUuid = self::nullableString($data, 'userUuid');
        $guestReference = self::nullableString($data, 'guestReference');
        $destinationUrl = $data['destinationUrl'] ?? null;
        $canResumeCheckout = $data['canResumeCheckout'] ?? null;
        $paymentIntentId = self::nullableString($data, 'paymentIntentId');
        $nextAction = self::nullableString($data, 'nextAction');
        $expiresAt = $data['expiresAt'] ?? null;

        if (
            $reason === null
            || is_string($destinationUrl) === false
            || is_bool($canResumeCheckout) === false
            || is_int($expiresAt) === false
        ) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        return new self(
            reason: $reason,
            pageUuid: $pageUuid,
            userUuid: $userUuid,
            guestReference: $guestReference,
            destinationUrl: $destinationUrl,
            canResumeCheckout: $canResumeCheckout,
            formId: isset($data['formId']) ? self::nullableString($data, 'formId') : null,
            paymentIntentId: $paymentIntentId,
            nextAction: $nextAction === null ? null : PaymentAction::fromJson($nextAction),
            expiresAt: $expiresAt,
        );
    }

    /** @param array<array-key, mixed> $data */
    private static function nullableString(array $data, string $key): ?string
    {
        if (array_key_exists($key, $data) === false) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        $value = $data[$key];

        if ($value !== null && (is_string($value) === false || $value === '')) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        return $value;
    }
}
