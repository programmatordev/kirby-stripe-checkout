<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use DateTimeImmutable;
use Kirby\CLI\CLI;
use Kirby\Filesystem\Dir;
use Kirby\Filesystem\F;
use League\CLImate\Util\Writer\Buffer;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingCommand;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunLock;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingState;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;

final class HousekeepingCommandTest extends KirbyTestCase
{
    public function testCommandIsRegistered(): void
    {
        $this->assertSame(
            HousekeepingCommand::class,
            $this->kirby->extension('commands', 'stripe-checkout:housekeeping'),
        );
    }

    public function testReportsSuccessfulEmptyRunAsJson(): void
    {
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertSame(0, $exitCode);
        $this->assertSame('success', $result['status']);
        $this->assertSame(0, $result['selectedOrders']);
        $this->assertSame(0, $result['processedOrders']);
    }

    public function testInvalidBatchSizeStopsTheRunBeforeDeletion(): void
    {
        $order = $this->createIncompleteOrder();
        $this->kirby = $this->kirby->clone([
            'options' => ['programmatordev.stripe-checkout.housekeeping.batchSize' => 0],
        ]);
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertTrue($order->exists());
        $this->assertSame(4, $exitCode);
        $this->assertSame([
            'status' => 'failed',
            'errorCode' => 'configuration.value_invalid',
        ], $result);
    }

    public function testReportsInvalidLocalStateAsRunFailure(): void
    {
        $stateStore = new HousekeepingStateStore($this->kirby);
        $stateStore->write(new HousekeepingState());
        $statePath = $this->kirby->root('site') . '/storage/stripe-checkout/housekeeping.json';
        $this->assertNotFalse(F::write($statePath, '{invalid'));
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertSame(1, $exitCode);
        $this->assertSame([
            'status' => 'failed',
            'errorCode' => 'housekeeping.state_invalid',
        ], $result);
    }

    public function testReportsWriteFailureWhenTheLockDirectoryCannotBeCreated(): void
    {
        $this->assertTrue(F::write($this->kirby->root('site') . '/storage/stripe-checkout', 'blocked'));
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);

        $this->assertSame(1, $exitCode);
        $this->assertSame([
            'status' => 'failed',
            'errorCode' => 'housekeeping.write_failed',
        ], json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR));
    }

    public function testReportsLockContentionWithItsOwnExitCode(): void
    {
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingRunLock::run(
            $this->kirby,
            static fn(): int => HousekeepingCommand::execute($cli),
        );
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertSame(3, $exitCode);
        $this->assertSame([
            'status' => 'failed',
            'errorCode' => 'housekeeping.locked',
        ], $result);
    }

    public function testDeletionRequiresAReadableSettingsPageEvenWhenDefaultsWouldApply(): void
    {
        $order = $this->createIncompleteOrder();
        $settingsPage = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $this->assertTrue(Dir::remove($settingsPage->root()));
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($order->exists());
        $this->assertSame(2, $exitCode);
        $this->assertIsArray($result);
        $this->assertSame('housekeeping.settings_unavailable', $result['errorCode']);
    }

    public function testInvalidCleanupTogglePreventsDeletion(): void
    {
        $order = $this->createIncompleteOrder();
        $this->kirby = $this->kirby->clone([
            'options' => ['programmatordev.stripe-checkout.settings.cleanupIncompleteOrders' => 'false'],
        ]);
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertTrue($order->exists());
        $this->assertSame(2, $exitCode);
        $this->assertIsArray($result);
        $this->assertSame('housekeeping.settings_unavailable', $result['errorCode']);
        $this->assertSame(0, $result['failedOrders']);
    }

    public function testReadableSettingsPageAllowsLocalDeletionWithDefaultsWithoutStripeAccess(): void
    {
        $order = $this->createIncompleteOrder();
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(0, $exitCode);
        $this->assertIsArray($result);
        $this->assertSame(1, $result['deletedOrders']);
        $this->assertFalse($order->exists());
    }

    public function testReportsPartialRunWithItsOwnExitCode(): void
    {
        $order = $this->createIncompleteOrder();
        $order->version('latest')->update(['subtotal' => 'invalid'], 'default');
        [$cli, $output] = $this->cli();

        $exitCode = HousekeepingCommand::execute($cli);
        $result = json_decode($output->get(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertIsArray($result);
        $this->assertSame(2, $exitCode);
        $this->assertSame('partial_failure', $result['status']);
        $this->assertSame(1, $result['failedOrders']);
        $this->assertSame('housekeeping.partial_failure', $result['errorCode']);
    }

    private function createIncompleteOrder(): OrderPage
    {
        $createdAt = new DateTimeImmutable('-8 days');
        $orderCreationContext = new OrderCreationContext(
            uuid: 'order-incomplete',
            orderNumber: 'ORDER-INCOMPLETE',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: 'en',
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [OrderFixture::lineItem()],
        );

        return (new OrderPageStore($this->kirby))->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(orderCreationContext: $orderCreationContext, createdAt: $createdAt),
            createdAt: $createdAt,
        );
    }

    /** @return array{CLI, Buffer} */
    private function cli(): array
    {
        $cli = new CLI();
        $cli->climate()->forceAnsiOn();
        $output = new Buffer();
        $cli->climate()->output->add('test', $output);
        $cli->climate()->output->defaultTo('test');

        return [$cli, $output];
    }
}
