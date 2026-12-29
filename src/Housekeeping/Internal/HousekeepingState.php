<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Housekeeping\Internal;

use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunOutcome;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;

/** @internal Minimal continuation and outcome state shared by CLI and Panel runs. */
final readonly class HousekeepingState
{
    private const INVALID_STATE_MESSAGE = 'Invalid housekeeping state.';
    private const SCHEMA_VERSION = 1;

    public function __construct(
        private ?string $continueAfterPageUuid = null,
        private ?HousekeepingRunOutcome $lastAttempt = null,
        private ?HousekeepingRunOutcome $lastSuccess = null,
    ) {
        if ($continueAfterPageUuid !== null) {
            OrderData::uuid($continueAfterPageUuid);
        }

        if ($lastSuccess !== null && $lastSuccess->status() !== HousekeepingRunStatus::Success) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }
    }

    public function continueAfterPageUuid(): ?string
    {
        return $this->continueAfterPageUuid;
    }

    public function lastAttempt(): ?HousekeepingRunOutcome
    {
        return $this->lastAttempt;
    }

    public function lastSuccess(): ?HousekeepingRunOutcome
    {
        return $this->lastSuccess;
    }

    public function withContinueAfterPageUuid(?string $continueAfterPageUuid): self
    {
        return new self(
            continueAfterPageUuid: $continueAfterPageUuid,
            lastAttempt: $this->lastAttempt,
            lastSuccess: $this->lastSuccess,
        );
    }

    public function withOutcome(HousekeepingRunOutcome $housekeepingRunOutcome): self
    {
        return new self(
            continueAfterPageUuid: $this->continueAfterPageUuid,
            lastAttempt: $housekeepingRunOutcome,
            lastSuccess: $housekeepingRunOutcome->status() === HousekeepingRunStatus::Success ? $housekeepingRunOutcome : $this->lastSuccess,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'schemaVersion' => self::SCHEMA_VERSION,
            'continueAfterPageUuid' => $this->continueAfterPageUuid,
            'lastAttempt' => $this->lastAttempt?->toArray(),
            'lastSuccess' => $this->lastSuccess?->toArray(),
        ];
    }

    public static function fromArray(mixed $data): self
    {
        $keys = ['schemaVersion', 'continueAfterPageUuid', 'lastAttempt', 'lastSuccess'];

        if (is_array($data) === false) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        // Keep the batch cursor and outcomes from runs that also stored a Stripe search cursor.
        unset($data['discoveryProgress']);

        if (array_diff(array_keys($data), $keys) !== []) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        if (array_diff($keys, array_keys($data)) !== []) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        if ($data['schemaVersion'] !== self::SCHEMA_VERSION) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        if ($data['continueAfterPageUuid'] !== null && is_string($data['continueAfterPageUuid']) === false) {
            throw new InvalidArgumentException(self::INVALID_STATE_MESSAGE);
        }

        return new self(
            continueAfterPageUuid: $data['continueAfterPageUuid'],
            lastAttempt: $data['lastAttempt'] === null ? null : HousekeepingRunOutcome::fromArray($data['lastAttempt']),
            lastSuccess: $data['lastSuccess'] === null ? null : HousekeepingRunOutcome::fromArray($data['lastSuccess']),
        );
    }
}
