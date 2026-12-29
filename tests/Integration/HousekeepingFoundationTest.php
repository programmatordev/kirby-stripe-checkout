<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use InvalidArgumentException;
use Kirby\Cms\Page;
use Kirby\Data\Json;
use Kirby\Filesystem\F;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Housekeeping\Exception\HousekeepingException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingErrorCode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunOutcome;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingRunStatus;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunLock;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingState;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\OrderReferenceSelector;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class HousekeepingFoundationTest extends KirbyTestCase
{
    public function testSelectsAStableBoundedReferenceBatchWithoutValidatingOrderContent(): void
    {
        $orderPageStore = new OrderPageStore($this->kirby);
        $container = $orderPageStore->initialize();

        foreach (['charlie', 'alpha', 'bravo'] as $slug) {
            $this->kirby->impersonate('kirby', fn(): Page => Page::create([
                'parent' => $container,
                'site' => $this->kirby->site(),
                'slug' => $slug,
                'template' => 'default',
                'isDraft' => true,
                'content' => ['title' => $slug],
            ]));
        }

        $orderReferenceSelector = new OrderReferenceSelector($orderPageStore);
        $first = $orderReferenceSelector->select(afterPageUuid: null, limit: 2);
        $this->assertSame(['page://alpha', 'page://bravo'], $first->pageUuids());
        $this->assertSame('page://bravo', $first->continueAfterPageUuid());

        $second = $orderReferenceSelector->select(afterPageUuid: $first->continueAfterPageUuid(), limit: 2);
        $this->assertSame(['page://charlie'], $second->pageUuids());
        $this->assertNull($second->continueAfterPageUuid());
    }

    public function testStateRoundTripsContinuationAndSanitizedOutcomes(): void
    {
        $attemptedAt = new DateTimeImmutable('2026-10-18T10:00:00Z');
        $successfulOutcome = new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt,
            completedAt: $attemptedAt->modify('+2 seconds'),
            status: HousekeepingRunStatus::Success,
            selectedOrders: 1,
            processedOrders: 1,
            prunedDeliveries: 2,
            deletedOrders: 0,
            recoveredOrders: 1,
            failedOrders: 0,
            errorCode: null,
        );
        $failedOutcome = new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt->modify('+3 seconds'),
            completedAt: $attemptedAt->modify('+4 seconds'),
            status: HousekeepingRunStatus::Failed,
            selectedOrders: 0,
            processedOrders: 0,
            prunedDeliveries: 0,
            deletedOrders: 0,
            recoveredOrders: 0,
            failedOrders: 0,
            errorCode: HousekeepingErrorCode::WRITE_FAILED,
        );
        $housekeepingState = (new HousekeepingState())
            ->withContinueAfterPageUuid('page://order-one')
            ->withOutcome($successfulOutcome)
            ->withOutcome($failedOutcome);
        $housekeepingStateStore = new HousekeepingStateStore($this->kirby);
        $housekeepingStateStore->write($housekeepingState);
        $restored = $housekeepingStateStore->read();

        $this->assertSame('page://order-one', $restored->continueAfterPageUuid());
        $this->assertSame($failedOutcome->toArray(), $restored->lastAttempt()?->toArray());
        $this->assertSame($successfulOutcome->toArray(), $restored->lastSuccess()?->toArray());
    }

    public function testExistingStateKeepsItsBatchCursorAndDropsTheObsoleteSessionSearch(): void
    {
        $housekeepingState = new HousekeepingState(continueAfterPageUuid: 'page://order-one');
        $restored = HousekeepingState::fromArray([
            ...$housekeepingState->toArray(),
            'discoveryProgress' => [],
        ]);

        $this->assertSame($housekeepingState->toArray(), $restored->toArray());
    }

    #[DataProvider('invalidRunOutcomeProvider')]
    public function testRejectsContradictoryRunOutcome(
        int $processedOrders,
        int $deletedOrders,
        int $recoveredOrders,
        int $failedOrders,
    ): void {
        $attemptedAt = new DateTimeImmutable('2026-10-18T10:00:00Z');

        $this->expectException(InvalidArgumentException::class);

        new HousekeepingRunOutcome(
            attemptedAt: $attemptedAt,
            completedAt: $attemptedAt,
            status: HousekeepingRunStatus::Success,
            selectedOrders: 1,
            processedOrders: $processedOrders,
            prunedDeliveries: 0,
            deletedOrders: $deletedOrders,
            recoveredOrders: $recoveredOrders,
            failedOrders: $failedOrders,
            errorCode: null,
        );
    }

    /** @return iterable<string, array{int, int, int, int}> */
    public static function invalidRunOutcomeProvider(): iterable
    {
        yield 'deleted orders exceed processed orders' => [1, 2, 0, 0];
        yield 'recovered orders exceed processed orders' => [1, 0, 2, 0];
        yield 'successful outcome contains a failed order' => [1, 0, 0, 1];
    }

    public function testRejectsCorruptPersistedStateWithoutReplacingIt(): void
    {
        $path = $this->kirby->root('site') . '/storage/stripe-checkout/housekeeping.json';
        F::write($path, '{invalid');
        $housekeepingStateStore = new HousekeepingStateStore($this->kirby);

        try {
            $housekeepingStateStore->read();
            $this->fail('Expected invalid housekeeping state.');
        } catch (HousekeepingException $error) {
            $this->assertSame(HousekeepingErrorCode::STATE_INVALID, $error->errorCode());
            $this->assertSame('{invalid', F::read($path));
        }
    }

    public function testStateReplacementKeepsOpenReadersOnThePreviousCompleteDocument(): void
    {
        $housekeepingStateStore = new HousekeepingStateStore($this->kirby);
        $housekeepingStateStore->write((new HousekeepingState())->withContinueAfterPageUuid('page://order-one'));
        $path = $this->kirby->root('site') . '/storage/stripe-checkout/housekeeping.json';
        $handle = fopen($path, 'r');
        $this->assertIsResource($handle);

        try {
            $housekeepingStateStore->write((new HousekeepingState())->withContinueAfterPageUuid('page://order-two'));
            $previous = HousekeepingState::fromArray(Json::decode((string) stream_get_contents($handle)));

            $this->assertSame('page://order-one', $previous->continueAfterPageUuid());
            $this->assertSame('page://order-two', $housekeepingStateStore->read()->continueAfterPageUuid());
        } finally {
            fclose($handle);
        }
    }

    public function testRejectsAnOverlappingRunWithoutWaiting(): void
    {
        $errorCode = HousekeepingRunLock::run($this->kirby, function (): string {
            try {
                HousekeepingRunLock::run($this->kirby, static fn(): null => null);
            } catch (HousekeepingException $error) {
                return $error->errorCode();
            }

            return 'missing-error';
        });

        $this->assertSame(HousekeepingErrorCode::LOCKED, $errorCode);
        $available = false;
        HousekeepingRunLock::run($this->kirby, static function () use (&$available): void {
            $available = true;
        });
        $this->assertTrue($available);
    }

    public function testRejectsAnExternallyHeldRunLock(): void
    {
        $path = $this->kirby->root('site') . '/storage/stripe-checkout/housekeeping.lock';
        HousekeepingRunLock::run($this->kirby, static fn(): null => null);
        $handle = fopen($path, 'c');
        $this->assertIsResource($handle);

        try {
            $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

            try {
                HousekeepingRunLock::run($this->kirby, static fn(): null => null);
                $this->fail('Expected an overlapping housekeeping lock.');
            } catch (HousekeepingException $error) {
                $this->assertSame(HousekeepingErrorCode::LOCKED, $error->errorCode());
            }
        } finally {
            fclose($handle);
        }
    }
}
