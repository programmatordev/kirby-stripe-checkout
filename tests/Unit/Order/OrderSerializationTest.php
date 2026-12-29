<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Order;

use Brick\Money\Money;
use DateTimeImmutable;
use Kirby\Data\Txt;
use Kirby\Data\Yaml;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSerializer;
use ProgrammatorDev\StripeCheckout\Order\Internal\PaymentSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutAttemptFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use Stripe\ShippingRate;

final class OrderSerializationTest extends TestCase
{
    public function testCreationRoundTripsThroughNativeKirbyTextAndYaml(): void
    {
        $data = $this->data();
        $fields = OrderSerializer::encodeNormalized($data);
        $decoded = OrderSerializer::decode(OrderData::map(Txt::decode(Txt::encode($fields))), OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');
        $this->assertSame($data, $decoded);
        $this->assertSame('0', $fields['refundedTotal']);
        $this->assertSame('false', $fields['refundHasActive']);
        $this->assertArrayNotHasKey('userUuid', $data);
        $this->assertArrayNotHasKey('initiatingShipping', $data);
        $this->assertArrayNotHasKey('stripeShippingRateIds', $data);
        $this->assertArrayNotHasKey('total', $data);
        $this->assertArrayNotHasKey('locale', $data);
        $this->assertSame('2026-09-05T10:20:30Z', $data['createdAt']);
        $this->assertSame('creating', $data['checkoutStatus']);
        $this->assertSame('unpaid', $data['paymentStatus']);
        $this->assertSame(1, OrderData::map($data['stripeCheckout'])['schemaVersion']);
        $expectedLineItem = OrderFixture::lineItemData();
        ksort($expectedLineItem);
        $this->assertSame([$expectedLineItem], $data['initiatingLineItems']);
    }

    public function testUnicodeProductTextSurvivesOrderSerialization(): void
    {
        $price = Money::of('16', 'EUR');
        $product = new Product(
            'product',
            'T-shirt — Edição 日本語 👕',
            false,
            new Price($price),
            productOptions: ProductFixture::singleVariant(
                options: [new SelectedOption('size', 'Tamanho', 'large', 'Grande — 大')],
                price: new Price($price),
                requiresShipping: false,
                id: 'large-variant',
            ),
        );
        $lineItem = ProductFixture::lineItem($product, selectedOptions: ['size' => 'large']);
        $orderCreationContext = OrderFixture::context(lineItems: [InitiatingLineItemSnapshot::fromCheckoutLineItem($lineItem)]);
        $createdAt = new DateTimeImmutable();
        $data = OrderSerializer::creation(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: 'guest',
            ),
            createdAt: $createdAt,
        );
        $fields = OrderData::map(Txt::decode(Txt::encode(OrderSerializer::encodeNormalized($data))));
        $this->assertSame($data, OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7'));
    }

    #[DataProvider('inconsistentTimestamps')]
    public function testRejectsInconsistentTimestampFacts(CheckoutStatus $state, string $field, string $timestamp): void
    {
        $data = $this->dataWithCheckoutStatus($state);
        $data[$field] = $timestamp;
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{CheckoutStatus, string, string}> */
    public static function inconsistentTimestamps(): iterable
    {
        $now = '2026-09-05T10:20:30Z';
        yield 'premature completion' => [CheckoutStatus::Creating, 'checkoutCompletedAt', $now];
        yield 'premature expiry' => [CheckoutStatus::Creating, 'checkoutExpiredAt', $now];
        yield 'premature opening' => [CheckoutStatus::Creating, 'checkoutOpenedAt', $now];
        yield 'premature uncertainty' => [CheckoutStatus::Creating, 'creationUncertainAt', $now];
        yield 'opening after definitive failure' => [CheckoutStatus::CreationFailed, 'checkoutOpenedAt', $now];
        yield 'completion while uncertain' => [CheckoutStatus::CreationUncertain, 'checkoutCompletedAt', $now];
        yield 'completed and expired' => [CheckoutStatus::Complete, 'checkoutExpiredAt', $now];
        yield 'expired and completed' => [CheckoutStatus::Expired, 'checkoutCompletedAt', $now];
        yield 'expiry before creation' => [CheckoutStatus::Expired, 'checkoutExpiredAt', '2020-01-01T00:00:00Z'];
        yield 'fact after update' => [CheckoutStatus::Open, 'checkoutOpenedAt', '2026-09-06T10:20:30Z'];
        yield 'deadline before creation' => [CheckoutStatus::Open, 'checkoutExpiresAt', '2020-01-01T00:00:00Z'];
    }

    public function testCompletedOrderRetainsEarlierObservationsAndAFutureDeadline(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['creationUncertainAt'] = $data['createdAt'];
        $data['checkoutOpenedAt'] = $data['createdAt'];
        $data['paymentFailedAt'] = $data['createdAt'];
        $data['paymentStatus'] = 'paid';
        $data['paidAt'] = $data['createdAt'];
        $data['checkoutExpiresAt'] = '2026-09-06T10:20:30Z';
        $this->assertSame(OrderData::map($data), OrderSerializer::normalize($data));
    }

    public function testRetainsCreationFailureHistoryAfterAuthoritativeSessionRepair(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Open);
        $data['creationFailedAt'] = $data['createdAt'];
        $normalized = OrderSerializer::normalize($data);
        $this->assertSame($data['createdAt'], $normalized['creationFailedAt']);
        $this->assertSame('open', $normalized['checkoutStatus']);
    }

    public function testCompletedOrderRevalidatesTheAuthoritativeShippingSnapshot(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['stripeShippingRateId'] = 'shr_standard';
        $data['shippingTotal'] = '6.15';
        $data['shipping'] = $this->shippingSnapshot();

        $normalized = OrderSerializer::normalize($data);

        $this->assertSame('shr_standard', $normalized['stripeShippingRateId']);
        $this->assertSame('6.15', $normalized['shippingTotal']);
        $this->assertSame($this->shippingSnapshot(), $normalized['shipping']);
    }

    public function testRejectsShippingSnapshotThatDisagreesWithTheOrderTotal(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['shippingTotal'] = '6.14';
        $data['shipping'] = $this->shippingSnapshot();

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    #[DataProvider('incompleteSelectedShippingSnapshots')]
    public function testSelectedShippingRateAndSnapshotMustBeStoredTogether(
        bool $withShippingRateId,
        bool $withShippingSnapshot,
    ): void {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);

        if ($withShippingRateId) {
            $data['stripeShippingRateId'] = 'shr_standard';
        }

        if ($withShippingSnapshot) {
            $data['shipping'] = $this->shippingSnapshot();
        }

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{bool, bool}> */
    public static function incompleteSelectedShippingSnapshots(): iterable
    {
        yield 'Rate ID without snapshot' => [true, false];
        yield 'snapshot without Rate ID' => [false, true];
    }

    public function testRejectsPersistedShippingSnapshotWithUnknownTaxBehavior(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['stripeShippingRateId'] = 'shr_standard';
        $data['shippingTotal'] = '6.15';
        $data['shipping'] = [
            ...$this->shippingSnapshot(),
            'taxBehavior' => 'automatic',
        ];

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    public function testDefinitiveCreationFailureRetainsEarlierUncertainty(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::CreationFailed);
        $data['creationUncertainAt'] = $data['createdAt'];
        $this->assertSame(OrderData::map($data), OrderSerializer::normalize($data));
    }

    public function testDirectAndSingleLanguageFactsRemainExplicit(): void
    {
        $orderCreationContext = OrderFixture::context(checkoutSource: CheckoutSource::Direct, revision: null, language: null, user: 'user://customer');
        $createdAt = new DateTimeImmutable();
        $data = OrderSerializer::creation(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: null,
            ),
            createdAt: $createdAt,
        );
        $this->assertSame('user://customer', $data['userUuid']);
        $this->assertIsArray($data['checkoutAttempt']);
        $this->assertNull($data['checkoutAttempt']['guestReference']);
        $this->assertNull($data['checkoutAttempt']['cartRevision']);
        $this->assertArrayNotHasKey('languageCode', $data);
    }

    public function testMapOrderDoesNotChangeStoredContent(): void
    {
        $data = $this->data();
        $this->assertIsArray($data['checkoutAttempt']);
        $this->assertIsArray($data['stripeCheckout']);
        $reordered = array_reverse($data, true);
        $reordered['checkoutAttempt'] = array_reverse($data['checkoutAttempt'], true);
        $this->assertSame(OrderSerializer::encodeNormalized($data), OrderSerializer::encodeNormalized(OrderSerializer::normalize($reordered)));
        $this->assertArrayNotHasKey('hash', $data['stripeCheckout']);
        $this->assertArrayNotHasKey('revision', $data['stripeCheckout']);
    }

    #[DataProvider('invalidOrders')]
    public function testRejectsMalformedCanonicalOrderData(string $field, mixed $value): void
    {
        $data = $this->data();
        $data[$field] = $value;
        $this->expectException(OrderDataException::class);
        $this->expectExceptionMessage('order.data_invalid');
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function invalidOrders(): iterable
    {
        yield 'owner' => ['stripeCheckout', [
            'owner' => 'other',
            'schemaVersion' => 1,
        ]];
        yield 'schema' => ['stripeCheckout', [
            'owner' => OrderSchema::OWNER,
            'schemaVersion' => 2,
        ]];
        yield 'metadata key' => ['stripeCheckout', [
            'owner' => OrderSchema::OWNER,
            'schemaVersion' => 1,
            'secret' => 'private',
        ]];
        yield 'UUID URI in native field' => ['uuid', 'page://test'];
        yield 'title mismatch' => ['title', 'Other'];
        yield 'unknown state' => ['paymentStatus', 'succeeded'];
        yield 'required subtotal' => ['subtotal', null];
        yield 'null required snapshot' => ['initiatingLineItems', null];
        yield 'invalid subtotal' => ['subtotal', '33'];
        yield 'float subtotal' => ['subtotal', 32.0];
        yield 'currency case' => ['currency', 'eur'];
        yield 'premature final total' => ['total', '32'];
        yield 'invalid timestamp' => ['createdAt', '2026-02-30T10:20:30Z'];
        yield 'timestamp precision' => ['createdAt', '2026-09-05T10:20:30.123Z'];
        yield 'timestamp order' => ['updatedAt', '2025-09-05T10:20:30Z'];
        yield 'non bool' => ['refundHasActive', 'false'];
        yield 'unbacked summary' => ['refundedTotal', '16'];
        yield 'invented locale' => ['locale', 'en_US'];
        yield 'unvalidated provider facts' => ['payment', ['card' => ['number' => 'private']]];
    }

    public function testPhysicalIdentityAndUnknownYamlAreNotSilentlyAdopted(): void
    {
        $fields = OrderSerializer::encodeNormalized($this->data());
        $fields['stripeCheckout'] = 'owner: [';
        $this->expectException(OrderDataException::class);
        OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');
    }

    #[DataProvider('identities')]
    public function testRejectsWrongTemplateOrSlug(string $template, string $slug): void
    {
        $this->expectException(OrderDataException::class);
        OrderSerializer::decode(OrderSerializer::encodeNormalized($this->data()), $template, $slug);
    }

    /** @return iterable<array{string, string}> */
    public static function identities(): iterable
    {
        yield ['product', 'Abc123def456GHI7'];
        yield [OrderSchema::ORDER_PAGE_TEMPLATE, 'different'];
    }

    #[DataProvider('invalidSessionAssociationPresence')]
    public function testShippingRateIdsArePartOfTheSessionAssociation(
        CheckoutStatus $status,
        bool $present,
    ): void {
        $data = $this->dataWithCheckoutStatus($status);

        if ($present) {
            $data['stripeShippingRateIds'] = [];
        } else {
            unset($data['stripeShippingRateIds']);
        }

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{CheckoutStatus, bool}> */
    public static function invalidSessionAssociationPresence(): iterable
    {
        yield 'present before Session association' => [CheckoutStatus::Creating, true];
        yield 'missing after Session association' => [CheckoutStatus::Open, false];
    }

    #[DataProvider('checkoutStates')]
    public function testCheckoutStateRequiresItsOwnTimestamp(CheckoutStatus $state, string $timestamp, bool $session): void
    {
        $data = $this->data();
        $data['checkoutStatus'] = $state->value;
        $data[$timestamp] = $data['createdAt'];

        if ($session) {
            $data['stripeCheckoutSessionId'] = 'cs_test';
            $data['stripeShippingRateIds'] = [];
        }

        $this->assertSame($state->value, OrderSerializer::normalize($data)['checkoutStatus']);
        unset($data[$timestamp]);
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<array{CheckoutStatus, string, bool}> */
    public static function checkoutStates(): iterable
    {
        yield [CheckoutStatus::Creating, 'createdAt', false];
        yield [CheckoutStatus::CreationUncertain, 'creationUncertainAt', false];
        yield [CheckoutStatus::CreationFailed, 'creationFailedAt', false];
        yield [CheckoutStatus::Open, 'checkoutOpenedAt', true];
        yield [CheckoutStatus::Expired, 'checkoutExpiredAt', true];
    }

    #[DataProvider('paymentStates')]
    public function testCompletedTotalsPreserveZeroWithoutInferringPayment(PaymentStatus $state): void
    {
        $data = $this->data();
        $data['checkoutStatus'] = 'complete';
        $data['checkoutCompletedAt'] = $data['createdAt'];
        $data['stripeCheckoutSessionId'] = 'cs_test';
        $data['stripeShippingRateIds'] = [];
        $data['paymentStatus'] = $state->value;

        if (in_array($state, [PaymentStatus::Paid, PaymentStatus::NoPaymentRequired], true)) {
            $data['paidAt'] = $data['createdAt'];
        }

        if ($state === PaymentStatus::Failed) {
            $data['paymentFailedAt'] = $data['createdAt'];
        }

        $amountFields = ['discountTotal', 'taxTotal', 'shippingTotal', 'total'];

        foreach ($amountFields as $field) {
            $data[$field] = '0.00';
        }

        $data['discounts'] = [];
        $data['customFields'] = [];

        if ($state === PaymentStatus::NoPaymentRequired) {
            $data['payment'] = Payment::fromSnapshot(new PaymentSnapshot(), $state, 'EUR')->toArray();
        }

        $this->assertSame('0', OrderSerializer::normalize($data)['total']);
        unset($data['taxTotal']);
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    #[DataProvider('invalidCompletedPaymentAmounts')]
    public function testDecoderRejectsCompletedPaymentIntentAmountThatDoesNotMatchTheTotal(?string $amount): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['stripePaymentIntentId'] = 'pi_test';
        $data['payment'] = Payment::fromSnapshot(
            snapshot: new PaymentSnapshot(amount: Money::of('32', 'EUR'), stripePaymentIntentId: 'pi_test'),
            status: PaymentStatus::Pending,
            currency: 'EUR',
        )->toArray();
        $fields = OrderSerializer::encodeNormalized(OrderSerializer::normalize($data));
        $data['payment']['amount'] = $amount;
        $fields['payment'] = Yaml::encode($data['payment']);

        $this->expectException(OrderDataException::class);
        OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');
    }

    /** @return iterable<array{?string}> */
    public static function invalidCompletedPaymentAmounts(): iterable
    {
        yield 'contradictory amount' => ['1.00'];
        yield 'missing amount' => [null];
    }

    #[DataProvider('checkoutStatesWithPayment')]
    public function testPaymentFactsRoundTripWithoutRequiringReceivedAmountToEqualTheTotal(CheckoutStatus $state): void
    {
        $data = $this->dataWithCheckoutStatus($state);
        $data['stripePaymentIntentId'] = 'pi_test';
        $data['payment'] = Payment::fromSnapshot(
            snapshot: new PaymentSnapshot(
                amount: Money::of('32', 'EUR'),
                amountReceived: Money::of('16', 'EUR'),
                stripePaymentIntentId: 'pi_test',
                failureMessage: 'The payment method could not be used.',
            ),
            status: $state === CheckoutStatus::Complete ? PaymentStatus::Pending : PaymentStatus::Unpaid,
            currency: 'EUR',
        )->toArray();
        $fields = OrderSerializer::encodeNormalized(OrderSerializer::normalize($data));
        $decoded = OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');

        $this->assertSame($data['payment'], $decoded['payment']);
        $this->assertSame($state === CheckoutStatus::Complete, isset($decoded['total']));
    }

    public function testRestoresStoredPaymentsWithoutAnOptionalFailureMessage(): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Open);
        $data['stripePaymentIntentId'] = 'pi_test';
        $data['payment'] = Payment::fromSnapshot(
            snapshot: new PaymentSnapshot(
                amount: Money::of('32', 'EUR'),
                stripePaymentIntentId: 'pi_test',
            ),
            status: PaymentStatus::Unpaid,
            currency: 'EUR',
        )->toArray();
        $fields = OrderSerializer::encodeNormalized(OrderSerializer::normalize($data));
        unset($data['payment']['failureMessage']);
        $fields['payment'] = Yaml::encode($data['payment']);

        $decoded = OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');

        $payment = OrderData::map($decoded['payment']);
        $this->assertArrayHasKey('failureMessage', $payment);
        $this->assertNull($payment['failureMessage']);
    }

    /** @return iterable<array{CheckoutStatus}> */
    public static function checkoutStatesWithPayment(): iterable
    {
        yield [CheckoutStatus::Open];
        yield [CheckoutStatus::Complete];
        yield [CheckoutStatus::Expired];
    }

    #[DataProvider('requiredCompletedSnapshots')]
    public function testCompletedOrdersRequireExplicitCollectionSnapshots(string $field): void
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        unset($data[$field]);
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<array{string}> */
    public static function requiredCompletedSnapshots(): iterable
    {
        yield ['customFields'];
        yield ['discounts'];
    }

    /** @return iterable<array{PaymentStatus}> */
    public static function paymentStates(): iterable
    {
        $states = [PaymentStatus::Pending, PaymentStatus::Paid, PaymentStatus::NoPaymentRequired, PaymentStatus::Failed];

        foreach ($states as $state) {
            yield [$state];
        }
    }

    public function testInitiatingAttemptRejectsBothOrNeitherActor(): void
    {
        $contexts = [OrderFixture::context(), OrderFixture::context(user: 'user://customer')];

        foreach ($contexts as $context) {
            try {
                $createdAt = new DateTimeImmutable();
                $guestReference = $context->userUuid() === null ? null : 'guest';
                CheckoutAttemptFactory::create(
                    orderCreationContext: $context,
                    createdAt: $createdAt,
                    guestReference: $guestReference,
                );
                $this->fail('Expected actor conflict.');
            } catch (OrderDataException $error) {
                $this->assertSame('order.data_invalid', $error->errorCode());
            }
        }
    }

    public function testDecoderIgnoresCustomFieldsButRejectsCanonicalAliases(): void
    {
        $data = $this->data();
        $fields = OrderSerializer::encodeNormalized($data);
        $fields['customNote'] = 'Keep me';
        $this->assertSame($data, OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7'));
        $fields['UUID'] = 'other';
        $this->expectException(OrderDataException::class);
        OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');
    }

    /** @param list<string> $path */
    #[DataProvider('corruptRefundContent')]
    public function testPersistenceRejectsCorruptedRefundContent(array $path, mixed $value): void
    {
        $data = $this->dataWithRefund();

        if (count($path) === 1) {
            $data[$path[0]] = $value;
        } else {
            $refund = OrderData::map(OrderData::list($data['refunds'])[0]);
            $refund[$path[2]] = $value;
            $data['refunds'] = [$refund];
        }

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{list<string>, mixed}> */
    public static function corruptRefundContent(): iterable
    {
        yield 'wrong summary' => [['refundStatus'], 'full'];
        yield 'null collection' => [['refunds'], null];
        yield 'wrong total' => [['refundedTotal'], '17.00'];
        yield 'wrong active flag' => [['refundHasActive'], true];
        yield 'wrong action flag' => [['refundRequiresAction'], true];
        yield 'wrong failed flag' => [['refundHasFailed'], true];
        yield 'wrong parent' => [['refunds', '0', 'stripePaymentIntentId'], 'pi_other'];
        yield 'wrong amount' => [['refunds', '0', 'amount'], '-1'];
        yield 'unmodeled field' => [['refunds', '0', 'instructionsEmail'], 'PRIVATE'];
        yield 'missing local timestamp' => [['refunds', '0', 'firstObservedAt'], null];
        yield 'item before order' => [['refunds', '0', 'firstObservedAt'], '2026-01-01T00:00:00Z'];
        yield 'future item update' => [['refunds', '0', 'updatedAt'], '2099-01-01T00:00:00Z'];
        yield 'future aggregate update' => [['refundUpdatedAt'], '2099-01-01T00:00:00Z'];
    }

    public function testRefundCollectionRoundTripsThroughNativeKirbyStorage(): void
    {
        $data = OrderSerializer::normalize($this->dataWithRefund());
        $fields = OrderData::map(Txt::decode(Txt::encode(OrderSerializer::encodeNormalized($data))));
        $decoded = OrderSerializer::decode($fields, OrderSchema::ORDER_PAGE_TEMPLATE, 'Abc123def456GHI7');
        $this->assertSame($data, $decoded);
        $this->assertSame('partial', $decoded['refundStatus']);
        $this->assertSame('16.00', $decoded['refundedTotal']);
    }

    #[DataProvider('emptyRefundEventIdentities')]
    public function testPersistenceRequiresRecordedRefundEventIdentities(string $field): void
    {
        $data = $this->dataWithRefund();
        $entry = OrderData::map(OrderData::list($data['events'])[0]);
        $entry[$field] = '';
        $data['events'] = [$entry];

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<array{string}> */
    public static function emptyRefundEventIdentities(): iterable
    {
        yield ['id'];
        yield ['resourceId'];
        yield ['stripePaymentIntentId'];
        yield ['stripeChargeId'];
    }

    /** @return array<string, mixed> */
    private function dataWithRefund(): array
    {
        $data = $this->dataWithCheckoutStatus(CheckoutStatus::Complete);
        $data['stripePaymentIntentId'] = 'pi_test';
        $data['payment'] = Payment::fromSnapshot(
            snapshot: new PaymentSnapshot(amount: Money::of('32', 'EUR'), stripePaymentIntentId: 'pi_test'),
            status: PaymentStatus::Pending,
            currency: 'EUR',
        )->toArray();
        $data['refunds'] = [[
            'stripeRefundId' => 'refund.reference-01',
            'stripePaymentIntentId' => 'pi_test',
            'stripeChargeId' => 'charge.reference-01',
            'currency' => 'EUR',
            'amount' => '16.00',
            'status' => 'succeeded',
            'reason' => null,
            'failureReason' => null,
            'pendingReason' => null,
            'createdAt' => 1700000000,
            'firstObservedAt' => $data['createdAt'],
            'updatedAt' => $data['createdAt'],
        ]];
        $data['refundStatus'] = 'partial';
        $data['refundedTotal'] = '16.00';
        $data['refundUpdatedAt'] = $data['createdAt'];
        $data['events'] = [[
            'id' => 'event.reference-01',
            'type' => 'refund.created',
            'createdAt' => 1700000000,
            'resourceId' => 'refund.reference-01',
            'stripePaymentIntentId' => 'pi_test',
            'stripeChargeId' => 'charge.reference-01',
            'status' => 'processed',
            'attempts' => 1,
            'lastAttemptAt' => $data['createdAt'],
            'errorCode' => null,
        ]];

        return $data;
    }

    /** @return array<string, mixed> */
    private function dataWithCheckoutStatus(CheckoutStatus $state): array
    {
        $data = $this->data();
        $data['checkoutStatus'] = $state->value;
        $timestamp = match ($state) {
            CheckoutStatus::Creating => 'createdAt',
            CheckoutStatus::CreationUncertain => 'creationUncertainAt',
            CheckoutStatus::CreationFailed => 'creationFailedAt',
            CheckoutStatus::Open => 'checkoutOpenedAt',
            CheckoutStatus::Complete => 'checkoutCompletedAt',
            CheckoutStatus::Expired => 'checkoutExpiredAt',
        };
        $data[$timestamp] = $data['createdAt'];

        if (in_array($state, [CheckoutStatus::Open, CheckoutStatus::Complete, CheckoutStatus::Expired], true)) {
            $data['stripeCheckoutSessionId'] = 'cs_test';
            $data['stripeShippingRateIds'] = [];
        }

        if ($state === CheckoutStatus::Complete) {
            $data['paymentStatus'] = 'pending';
            $data['discountTotal'] = '0';
            $data['customFields'] = [];
            $data['discounts'] = [];
            $data['shippingTotal'] = '0';
            $data['taxTotal'] = '0';
            $data['total'] = '32.00';
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        $orderCreationContext = OrderFixture::context();
        $createdAt = new DateTimeImmutable('2026-09-05T11:20:30+01:00');

        return OrderSerializer::creation(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: CheckoutAttemptFactory::create(
                orderCreationContext: $orderCreationContext,
                createdAt: $createdAt,
                guestReference: 'guest',
            ),
            createdAt: $createdAt,
        );
    }

    /** @return array<string, mixed> */
    private function shippingSnapshot(): array
    {
        return [
            'optionKey' => 'standard',
            'quoteFingerprint' => str_repeat('a', 64),
            'label' => 'Standard delivery',
            'currency' => 'EUR',
            'subtotal' => '5.00',
            'providerSubtotal' => 500,
            'tax' => '1.15',
            'providerTax' => 115,
            'total' => '6.15',
            'providerTotal' => 615,
            'deliveryEstimate' => [
                'minimum' => 2,
                'maximum' => 4,
                'unit' => 'business_day',
            ],
            'taxBehavior' => ShippingRate::TAX_BEHAVIOR_EXCLUSIVE,
            'taxCode' => 'txcd_92010001',
        ];
    }

    #[DataProvider('invalidAttemptDestinations')]
    public function testRejectsInvalidSavedDestinations(string $field, ?string $url): void
    {
        $data = $this->data();
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $checkoutAttempt[$field] = $url;
        $data['checkoutAttempt'] = $checkoutAttempt;

        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function invalidAttemptDestinations(): iterable
    {
        yield 'missing success' => ['successUrl', null];
        yield 'missing Hosted cancellation' => ['cancelUrl', null];
        yield 'unsafe previously saved return' => ['returnUrl', '//example.test'];
    }

    #[DataProvider('requiredAttemptKeys')]
    public function testAttemptEvidenceRequiresExplicitKeys(string $key, bool $replace): void
    {
        $data = $this->data();
        $attempt = OrderData::map($data['checkoutAttempt']);
        unset($attempt[$key]);

        if ($replace) {
            $attempt['unexpected'] = null;
        }

        $data['checkoutAttempt'] = $attempt;
        $this->expectException(OrderDataException::class);
        OrderSerializer::normalize($data);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function requiredAttemptKeys(): iterable
    {
        $keys = [
            'tokenHash',
            'bindingFingerprint',
            'requestFingerprint',
            'sessionRequest',
            'idempotencyKey',
            'stripeApiVersion',
            'credentialMode',
            'credentialFingerprint',
            'operation',
            'retryUntil',
            'source',
            'cartRevision',
            'guestReference',
            'uiMode',
            'initiatingUrl',
            'successUrl',
            'cancelUrl',
            'returnUrl',
            'providerFailure',
        ];

        foreach ($keys as $key) {
            yield $key . ' missing' => [$key, false];
        }

        // A same-size replacement must fail too, not just a change in key count.
        yield 'unknown replacement' => ['tokenHash', true];
    }
}
