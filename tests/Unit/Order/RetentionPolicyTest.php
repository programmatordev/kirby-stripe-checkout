<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Order;

use Brick\Money\Money;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;

final class RetentionPolicyTest extends TestCase
{
    #[DataProvider('states')]
    public function testKnownCheckoutOutcomesRequireTerminalUnpaidStatusForDeletion(string $checkout, string $payment, bool $eligible): void
    {
        $policy = $this->policy();
        $data = $this->data($checkout, $payment);
        $this->assertSame($eligible, $policy->isEligible($data, new DateTimeImmutable('2026-12-01T00:00:00Z')));
        $this->assertSame($eligible, RetentionPolicy::isTerminalUnpaid($data));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function states(): iterable
    {
        yield 'open' => ['open', 'unpaid', false];
        yield 'creation failure' => ['creation_failed', 'unpaid', true];
        yield 'expired' => ['expired', 'unpaid', true];
        yield 'expired failed' => ['expired', 'failed', true];
        yield 'completed unpaid' => ['complete', 'unpaid', false];
        yield 'failed' => ['complete', 'failed', true];
        yield 'pending' => ['complete', 'pending', false];
        yield 'paid' => ['complete', 'paid', false];
        yield 'free' => ['complete', 'no_payment_required', false];
    }

    #[DataProvider('abandonedCreations')]
    public function testAbandonedCreationRequiresAutomaticRetentionAndAFullDay(string $checkout): void
    {
        $data = $this->data($checkout, 'unpaid');
        $policy = $this->policy(['incompleteOrderRetentionDays' => 1]);
        $eligibleAt = new DateTimeImmutable('2026-09-02T00:00:00Z');

        $this->assertFalse($policy->isEligible($data, $eligibleAt->modify('-1 second')));
        $this->assertTrue($policy->isEligible($data, $eligibleAt));
        $this->assertFalse(RetentionPolicy::isManuallyEligible($data, $eligibleAt));
        $this->assertFalse($this->policy()->isEligible($data, $eligibleAt));
        $this->assertFalse($this->policy(['cleanupIncompleteOrders' => false])->isEligible($data, $eligibleAt->modify('+30 days')));
    }

    /** @return iterable<string, array{string}> */
    public static function abandonedCreations(): iterable
    {
        yield 'creating' => ['creating'];
        yield 'uncertain' => ['creation_uncertain'];
    }

    public function testOnlyAnAgedOpenSessionIsReadWhenCleanupIsEnabled(): void
    {
        $data = $this->data('open', 'unpaid');
        $checkedAt = new DateTimeImmutable('2026-09-08T00:00:00Z');
        $policy = $this->policy();

        $this->assertNull($policy->sessionIdForRecovery($data, $checkedAt->modify('-1 second')));
        $this->assertSame('cs_test', $policy->sessionIdForRecovery($data, $checkedAt));
        $this->assertNull($this->policy(['cleanupIncompleteOrders' => false])->sessionIdForRecovery($data, $checkedAt));
        $this->assertNull($policy->sessionIdForRecovery($this->data('expired', 'unpaid'), $checkedAt));
        $this->assertNull($policy->sessionIdForRecovery($this->data('complete', 'pending'), $checkedAt));
    }

    public function testUnresolvedEventsProtectAnOrderWithoutGuessingTheSession(): void
    {
        $policy = $this->policy();
        $checkedAt = new DateTimeImmutable('2026-09-08T00:00:00Z');
        $data = $this->data('creation_uncertain', 'unpaid');
        $data['events'] = [[
            'type' => 'refund.created',
            'resourceId' => 'refund',
            'status' => 'pending',
        ]];

        $this->assertFalse($policy->isEligible($data, $checkedAt));
        $this->assertNull($policy->sessionIdForRecovery($data, $checkedAt));

        $data['events'][] = [
            'type' => 'checkout.session.completed',
            'resourceId' => 'first-session',
            'status' => 'failed',
        ];
        $data['events'][] = [
            'type' => 'checkout.session.expired',
            'resourceId' => 'second-session',
            'status' => 'pending',
        ];

        $this->assertNull($policy->sessionIdForRecovery($data, $checkedAt));
        $this->assertFalse($policy->isEligible($data, $checkedAt));
    }

    public function testAgeBoundaryUsesWholeUtcDaysAndDisabledCategoriesRemainIndependent(): void
    {
        $failure = $this->data('creation_failed', 'unpaid');
        $expired = $this->data('expired', 'unpaid');
        $completedFailure = $this->data('complete', 'failed');
        $this->assertFalse($this->policy()->isEligible($failure, new DateTimeImmutable('2026-09-07T23:59:59Z')));
        $this->assertTrue($this->policy()->isEligible($failure, new DateTimeImmutable('2026-09-08T01:00:00+01:00')));
        $this->assertFalse($this->policy()->isEligible($expired, new DateTimeImmutable('2026-09-07T23:59:59Z')));
        $this->assertTrue($this->policy()->isEligible($expired, new DateTimeImmutable('2026-09-08T00:00:00Z')));
        $this->assertFalse($this->policy()->isEligible($completedFailure, new DateTimeImmutable('2026-09-30T23:59:59Z')));
        $this->assertTrue($this->policy()->isEligible($completedFailure, new DateTimeImmutable('2026-10-01T00:00:00Z')));
        $now = new DateTimeImmutable('2026-12-01T00:00:00Z');
        $this->assertFalse($this->policy(['cleanupIncompleteOrders' => false])->isEligible($failure, $now));
        $this->assertFalse($this->policy(['cleanupIncompleteOrders' => false])->isEligible($expired, $now));
        $this->assertTrue($this->policy(['cleanupIncompleteOrders' => false])->isEligible($completedFailure, $now));
        $this->assertFalse($this->policy(['cleanupUnpaidOrders' => false])->isEligible($completedFailure, $now));
        $this->assertTrue($this->policy(['cleanupUnpaidOrders' => false])->isEligible($expired, $now));
        $this->assertTrue($this->policy(['cleanupUnpaidOrders' => false])->isEligible($failure, $now));
        $this->assertFalse($this->policy(['incompleteOrderRetentionDays' => PHP_INT_MAX])->isEligible($failure, $now));
    }

    #[DataProvider('incompleteTerminalStates')]
    public function testLaterTerminalObservationDoesNotRestartIncompleteRetention(
        string $checkoutStatus,
        string $timestampField,
        string $terminalObservedAt,
    ): void {
        $data = $this->data($checkoutStatus, 'unpaid');
        $data['updatedAt'] = $data[$timestampField] = $terminalObservedAt;
        $now = new DateTimeImmutable('2026-09-08T00:00:00Z');
        $this->assertTrue($this->policy()->isEligible($data, $now));
        $this->assertFalse($this->policy(['incompleteOrderRetentionDays' => 14])->isEligible($data, $now));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function incompleteTerminalStates(): iterable
    {
        yield 'creation failure' => ['creation_failed', 'creationFailedAt', '2026-09-01T01:00:00Z'];
        yield 'expired Session' => ['expired', 'checkoutExpiredAt', '2026-09-08T00:00:00Z'];
    }

    public function testManualEligibilityIgnoresCleanupConfigurationButKeepsTheBrowserAttemptSafetyWindow(): void
    {
        $data = $this->data('creation_failed', 'unpaid');
        $policy = $this->policy(['cleanupIncompleteOrders' => false, 'cleanupUnpaidOrders' => false]);
        $this->assertFalse($policy->isEligible($data, new DateTimeImmutable('2026-09-01T00:00:00Z')));
        $this->assertFalse(RetentionPolicy::isManuallyEligible($data, new DateTimeImmutable('2026-09-01T23:59:59Z')));
        $this->assertTrue(RetentionPolicy::isManuallyEligible($data, new DateTimeImmutable('2026-09-02T00:00:00Z')));
        $data['stripeCheckoutSessionId'] = 'opaque-session';
        $this->assertFalse(RetentionPolicy::isManuallyEligible($data, new DateTimeImmutable('2026-09-02T00:00:00Z')));
    }

    public function testLaterPaymentFailureControlsTheCompletedFailureRetentionClock(): void
    {
        $data = $this->data('complete', 'failed');
        $data['updatedAt'] = $data['paymentFailedAt'] = '2026-09-20T00:00:00Z';
        $this->assertFalse($this->policy()->isEligible($data, new DateTimeImmutable('2026-10-01T00:00:00Z')));
        $this->assertTrue($this->policy()->isEligible($data, new DateTimeImmutable('2026-10-20T00:00:00Z')));
    }

    /** @param array<string, mixed> $settings */
    private function policy(array $settings = []): RetentionPolicy
    {
        return new RetentionPolicy((new ConfigurationResolver())->settings([
            'programmatordev.stripe-checkout' => ['settings' => $settings],
        ]));
    }

    /** @return array<string, mixed> */
    private function data(string $checkout, string $payment): array
    {
        $price = Money::of('16', 'EUR');
        $product = new Product('product', 'Product', false, new Price($price));
        $orderCreationContext = new OrderCreationContext(
            uuid: 'example',
            orderNumber: 'ORD-EXAMPLE',
            checkoutSource: CheckoutSource::Direct,
            cartRevision: null,
            userUuid: null,
            languageCode: null,
            uiMode: UiMode::Hosted,
            currency: 'EUR',
            lineItems: [InitiatingLineItemSnapshot::fromCheckoutLineItem(ProductFixture::lineItem($product))],
        );
        $createdAt = new DateTimeImmutable('2026-09-01T00:00:00Z');
        $data = OrderSerializer::creation(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: 'guest',
            ),
            createdAt: $createdAt,
        );
        $data['checkoutStatus'] = $checkout;
        $data['paymentStatus'] = $payment;
        $timestamp = match ($checkout) {
            'creating' => 'createdAt',
            'creation_uncertain' => 'creationUncertainAt',
            'creation_failed' => 'creationFailedAt',
            'open' => 'checkoutOpenedAt',
            'complete' => 'checkoutCompletedAt',
            'expired' => 'checkoutExpiredAt',
            default => throw new \LogicException('Unknown test status.'),
        };
        $data[$timestamp] = $data['createdAt'];

        if (in_array($checkout, ['open', 'complete', 'expired'], true)) {
            $data['stripeCheckoutSessionId'] = 'cs_test';
            $data['stripeShippingRateIds'] = [];
        }

        if ($checkout === 'complete') {
            $data = [
                ...$data,
                'discountTotal' => '0',
                'customFields' => [],
                'discounts' => [],
                'shippingTotal' => '0',
                'taxTotal' => '0',
                'total' => $payment === 'no_payment_required' ? '0' : '16.00',
            ];
        }

        if (in_array($payment, ['paid', 'no_payment_required'], true)) {
            $data['paidAt'] = $data['createdAt'];
        }

        if ($payment === 'failed') {
            $data['paymentFailedAt'] = $data['createdAt'];
        }

        return $data;
    }
}
