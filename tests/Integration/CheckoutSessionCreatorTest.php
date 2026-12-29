<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Brick\Money\Money;
use Closure;
use DateInterval;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSessionPresentation;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\InvalidSessionRequestException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptBinding;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutContextFingerprint;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutPreparationFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionCreator;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmission;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutUrlBuilder;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\InitiatingShippingSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\NewPurchase;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestBuilder;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestContextFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestCustomizer;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrderWriteLock;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderDataException;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailure;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\Exception\CheckoutSessionGatewayException;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\StripeApiCheckoutSessionGateway;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Stripe\StripeApiClientFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\CheckoutSubmissionFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\InitiatingShippingSnapshotFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\FakeCheckoutSessionGateway;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Util\ApiVersion;

final class CheckoutSessionCreatorTest extends KirbyTestCase
{
    private const ORDER_UUID = CheckoutSubmissionFactory::ORDER_UUID;

    private const SECOND_ORDER_UUID = 'checkoutorder002';

    /** @var Closure(array<mixed>, SessionRequestContext): array<mixed>|null */
    private ?Closure $requestFilter = null;

    private int $numberCalls = 0;

    private int $requestCalls = 0;

    private function registerTestHooks(): void
    {
        // Kirby binds hooks to App; capture test state without relying on $this.
        $requestCalls = &$this->requestCalls;
        $requestFilter = &$this->requestFilter;
        $this->kirby->extend(['hooks' => [
            SessionRequestCustomizer::FILTER => function (array $parameters, SessionRequestContext $context) use (&$requestCalls, &$requestFilter): array {
                $requestCalls++;

                return $requestFilter !== null
                    ? $requestFilter($parameters, $context)
                    : $parameters;
            },
        ]]);
    }

    #[DataProvider('creationScenarios')]
    public function testCreatesASessionAndPersistsItsInitiatingFacts(
        UiMode $uiMode,
        PriceSource $priceSource,
        CheckoutSource $checkoutSource,
        bool $requiresShipping,
        bool $mixed,
    ): void {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure($uiMode, priceSource: $priceSource);
        $checkoutContext = $this->checkoutContext(
            uiMode: $uiMode,
            priceSource: $priceSource,
            requiresShipping: $requiresShipping,
            checkoutSource: $checkoutSource,
            mixed: $mixed,
        );
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $presentation = $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);

        $this->assertPresentation($presentation, $uiMode, reused: false);
        $this->assertCount(1, $gateway->requests);
        $this->assertSame($sessionRequest->parameters(), $gateway->requests[0]->parameters());

        $store = new OrderPageStore($this->kirby);
        $data = $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order was not persisted.'));
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $this->assertSame(CheckoutStatus::Open->value, $data['checkoutStatus']);
        $this->assertSame($checkoutSessionRecord->id, $data['stripeCheckoutSessionId']);
        $this->assertSame($checkoutSource->value, $checkoutAttempt['source']);
        $this->assertSame($checkoutSource === CheckoutSource::Cart ? 'revision' : null, $checkoutAttempt['cartRevision']);
        $this->assertCount($mixed ? 2 : 1, OrderData::list($data['initiatingLineItems']));
        $this->assertSame($requiresShipping ? ['shr_test_option_0'] : [], $data['stripeShippingRateIds']);
    }

    #[DataProvider('uiModes')]
    public function testPersistsRetryEvidenceAndLifecycleEventsWithoutPresentationSecrets(UiMode $uiMode): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure($uiMode);
        $checkoutContext = $this->checkoutContext(uiMode: $uiMode);
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);

        $store = new OrderPageStore($this->kirby);
        $data = $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order was not persisted.'));
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $this->assertSame(['stripe-checkout/session/' . self::ORDER_UUID], $gateway->idempotencyKeys);
        $this->assertSame($gateway->requests[0]->parameters(), $checkoutAttempt['sessionRequest']);
        $this->assertSame($sessionRequest->fingerprint(), $checkoutAttempt['requestFingerprint']);
        $this->assertSame($checkoutSubmission->attempt()->bindingFingerprint(), $checkoutAttempt['bindingFingerprint']);
        $this->assertSame(ApiVersion::CURRENT, $checkoutAttempt['stripeApiVersion']);
        $this->assertSame('test', $checkoutAttempt['credentialMode']);
        $this->assertSame('https://kirby-stripe-checkout.test/complete', $checkoutAttempt['successUrl']);
        $this->assertSame($uiMode === UiMode::Hosted ? 'https://kirby-stripe-checkout.test/cart' : null, $checkoutAttempt['cancelUrl']);
        $this->assertSame($uiMode === UiMode::Embedded ? 'https://kirby-stripe-checkout.test/continue' : null, $checkoutAttempt['returnUrl']);
        $this->assertSame(
            hash_hmac('sha256', $orderCreationContext->pageUuid(), 'sk_test_checkout'),
            $checkoutAttempt['credentialFingerprint'],
        );
        $this->assertSame($gateway->idempotencyKeys[0], $checkoutAttempt['idempotencyKey']);
        $this->assertArrayNotHasKey('stripeShippingRateIds', $checkoutAttempt);
        $persisted = OrderData::json($data);
        $presentationSecret = $uiMode === UiMode::Hosted ? $checkoutSessionRecord->url : $checkoutSessionRecord->clientSecret;
        $this->assertNotNull($presentationSecret);
        $this->assertStringNotContainsString($presentationSecret, $persisted);
        $this->assertStringNotContainsString('sk_test_checkout', $persisted);

        $deliveries = OrderData::list($data['lifecycleDeliveries']);
        $types = array_map(
            static fn(mixed $entry): mixed => OrderData::map(OrderData::map($entry)['event'])['type'] ?? null,
            $deliveries,
        );
        $this->assertSame(['order.created', 'session.created'], $types);
    }

    public function testAssociatesExpandedShippingRatesAndResumesWithScalarReferences(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $parameters = $sessionRequest->parameters();
        $this->requestFilter = static function (array $parameters): array {
            $parameters['expand'] = ['shipping_options.shipping_rate'];

            return $parameters;
        };
        $session = [
            'id' => 'cs_test_expanded_shipping',
            'object' => 'checkout.session',
            'client_reference_id' => $orderCreationContext->pageUuid(),
            'client_secret' => null,
            'created' => $now->getTimestamp(),
            'currency' => 'eur',
            'expires_at' => $parameters['expires_at'],
            'integration_identifier' => $parameters['integration_identifier'],
            'livemode' => false,
            'metadata' => $parameters['metadata'],
            'mode' => 'payment',
            'payment_status' => 'unpaid',
            'status' => 'open',
            'ui_mode' => 'hosted_page',
            'url' => 'https://checkout.stripe.com/c/pay/cs_test_expanded_shipping',
        ];
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects($this->exactly(2))->method('request')->willReturnCallback(
            static function (string $method, string $url, array $headers, array $parameters) use ($session): array {
                if ($method === 'post') {
                    self::assertSame(['shipping_options.shipping_rate'], $parameters['expand'] ?? null);
                    $shippingRate = [
                        'id' => 'shr_standard',
                        'object' => 'shipping_rate',
                        'display_name' => 'Standard delivery',
                    ];
                } else {
                    self::assertSame('get', $method);
                    self::assertArrayNotHasKey('expand', $parameters);
                    $shippingRate = 'shr_standard';
                }

                $session['shipping_options'] = [['shipping_rate' => $shippingRate]];

                return [json_encode($session, JSON_THROW_ON_ERROR), 200, []];
            },
        );
        ApiRequestor::setHttpClient($httpClient);
        $gateway = new StripeApiCheckoutSessionGateway(
            (new StripeApiClientFactory())->create($configuration->stripe()),
        );
        $creator = $this->creator($configuration, $gateway);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $presentation = $creator->submit($checkoutSubmission, $now);
        $this->assertPresentation($presentation, UiMode::Hosted, reused: false);
        $store = new OrderPageStore($this->kirby);
        $page = $store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order was not persisted.');
        $data = $store->data($page);
        $this->assertSame(CheckoutStatus::Open->value, $data['checkoutStatus']);
        $this->assertSame('cs_test_expanded_shipping', $data['stripeCheckoutSessionId']);
        $this->assertSame(['shr_standard'], $data['stripeShippingRateIds']);

        $resumed = $creator->submit($checkoutSubmission, $now->add(new DateInterval('PT1M')));
        $this->assertPresentation($resumed, UiMode::Hosted, reused: true);
    }

    #[DataProvider('invalidSessionShippingOptions')]
    public function testRejectsInvalidSessionShippingOptions(mixed $shippingOptions): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
            now: $now,
            overrides: ['shippingOptions' => $shippingOptions],
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]))->submit($checkoutSubmission, $now);
            $this->fail('Expected invalid Session shipping options to be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_incompatible', $error->errorCode());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidSessionShippingOptions(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [[]];
        yield 'non-list' => [['option' => ['shipping_rate' => 'shr_test_option_0']]];
        yield 'empty reference' => [[['shipping_rate' => '']]];
        yield 'unnormalized reference' => [[['shipping_rate' => ['id' => 'shr_test_option_0']]]];
        yield 'unexpected extra option' => [[
            ['shipping_rate' => 'shr_test_option_0'],
            ['shipping_rate' => 'shr_test_option_1'],
        ]];
    }

    public function testRejectsDuplicateAndReorderedSessionShippingRates(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $snapshot = InitiatingShippingSnapshotFactory::fromCheckout(
            checkoutContext: $checkoutContext,
            options: [
                new ShippingOption('standard', 'Standard delivery', Money::of('5', 'EUR')),
                new ShippingOption('express', 'Express delivery', Money::of('10', 'EUR')),
            ],
        );
        $sessionRequest = $this->sessionRequest(
            checkoutContext: $checkoutContext,
            configuration: $configuration,
            now: $now,
            initiatingShippingSnapshot: $snapshot,
        );
        $duplicateRecord = $this->checkoutSessionRecord(
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
            now: $now,
            overrides: ['shippingOptions' => [
                ['shipping_rate' => 'shr_test_duplicate'],
                ['shipping_rate' => 'shr_test_duplicate'],
            ]],
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout(
            kirby: $this->kirby,
            checkoutContext: $checkoutContext,
            now: $now,
            initiatingShippingSnapshot: $snapshot,
        );

        try {
            $this->creator($configuration, new FakeCheckoutSessionGateway([$duplicateRecord]))->submit($checkoutSubmission, $now);
            $this->fail('Expected duplicate Session Shipping Rates to be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_incompatible', $error->errorCode());
        }

        $otherOrder = $this->orderCreationContext($checkoutContext, orderUuid: self::SECOND_ORDER_UUID);
        $otherSnapshot = InitiatingShippingSnapshotFactory::fromCheckout(
            checkoutContext: $checkoutContext,
            options: [
                new ShippingOption('standard', 'Standard delivery', Money::of('5', 'EUR')),
                new ShippingOption('express', 'Express delivery', Money::of('10', 'EUR')),
            ],
        );
        $otherRequest = $this->sessionRequest(
            checkoutContext: $checkoutContext,
            orderUuid: self::SECOND_ORDER_UUID,
            configuration: $configuration,
            now: $now,
            initiatingShippingSnapshot: $otherSnapshot,
        );
        $createdRecord = $this->checkoutSessionRecord(
            orderCreationContext: $otherOrder,
            sessionRequest: $otherRequest,
            now: $now,
        );
        $shippingOptions = $createdRecord->shippingOptions;

        if (is_array($shippingOptions) === false) {
            $this->fail('Expected provider shipping options.');
        }

        $retrievedRecord = $this->checkoutSessionRecord(
            orderCreationContext: $otherOrder,
            sessionRequest: $otherRequest,
            now: $now,
            overrides: ['shippingOptions' => array_reverse($shippingOptions)],
        );
        $gateway = new FakeCheckoutSessionGateway(
            results: [$createdRecord],
            retrievalResults: [$createdRecord->id => $retrievedRecord],
        );
        $creator = $this->creator($configuration, $gateway);
        $otherSubmission = CheckoutSubmissionFactory::fromCheckout(
            kirby: $this->kirby,
            checkoutContext: $checkoutContext,
            now: $now,
            orderUuid: self::SECOND_ORDER_UUID,
            initiatingShippingSnapshot: $otherSnapshot,
        );
        $creator->submit($otherSubmission, $now);

        try {
            $creator->submit($otherSubmission, $now->add(new DateInterval('PT1M')));
            $this->fail('Expected reordered Session Shipping Rates to be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_incompatible', $error->errorCode());
        }
    }

    public function testPersistedSessionShippingRateIdsCannotBeReplaced(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $store = new OrderPageStore($this->kirby);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]))->submit($checkoutSubmission, $now);

        $this->expectException(OrderDataException::class);
        $store->update($orderCreationContext->pageUuid(), static function (array $data): array {
            $data['stripeShippingRateIds'] = ['shr_replaced'];

            return $data;
        });
    }

    #[DataProvider('uiModesAndCheckoutSources')]
    public function testDuplicateTokenRetrievesTheSessionWithoutRepeatingPreparation(
        UiMode $uiMode,
        CheckoutSource $checkoutSource,
    ): void {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure($uiMode);
        $checkoutContext = $this->checkoutContext(uiMode: $uiMode, checkoutSource: $checkoutSource);
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway(
            results: [$checkoutSessionRecord],
            retrievalResults: [$checkoutSessionRecord->id => $checkoutSessionRecord],
        );
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator = $this->creator($configuration, $gateway);
        $first = $creator->submit($checkoutSubmission, $now);
        $this->requestFilter = static fn(): never => throw new RuntimeException('Reuse must not customize the request.');
        $second = $this->creator(
            configuration: $configuration,
            gateway: $gateway,
            numberFormatter: static fn(): never => throw new RuntimeException('Reuse must not format an order number.'),
        )->submit($checkoutSubmission, $now->add(new DateInterval('PT1M')));

        $this->assertPresentation($first, $uiMode, reused: false);
        $this->assertPresentation($second, $uiMode, reused: true);
        $this->assertSame($first->orderPageUuid(), $second->orderPageUuid());
        $this->assertSame(1, $this->requestCalls);
        $this->assertSame(1, $this->numberCalls);
        $this->assertCount(1, $gateway->requests);
        $this->assertSame([$checkoutSessionRecord->id], $gateway->retrievals);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame($orderCreationContext->pageUuid(), $first->orderPageUuid());
    }

    public function testAChangedNonceCannotReuseTheOrderUuid(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway(
            results: [$checkoutSessionRecord],
            retrievalResults: [$checkoutSessionRecord->id => $checkoutSessionRecord],
        );
        $creator = $this->creator($configuration, $gateway);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator->submit($checkoutSubmission, $now);
        $otherSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $creator->submit($otherSubmission, $now->add(new DateInterval('PT1M')));
            $this->fail('Expected another nonce for the same Order UUID to conflict.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertCount(1, $gateway->requests);
        $this->assertSame([], $gateway->retrievals);
        $this->assertCount(1, (new OrderPageStore($this->kirby))->orders());
    }

    public function testAnIncompatibleActorStopsBeforePreparation(): void
    {
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $gateway = new FakeCheckoutSessionGateway();
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        $incompatibleSubmission = new CheckoutSubmission($checkoutSubmission->attempt(), new NewPurchase(
            checkoutContext: $checkoutContext,
            destinations: CheckoutSubmissionFactory::destinations($checkoutContext->uiMode()),
            initiatingShippingSnapshot: InitiatingShippingSnapshotFactory::fromCheckout($checkoutContext),
            attemptBinding: AttemptBinding::direct(
                items: [$checkoutContext->items()[0]->productRequest()],
                contextFingerprint: CheckoutContextFingerprint::fromCheckout($checkoutContext),
                guestReference: 'another-browser',
            ),
        ));

        try {
            $this->creator($configuration, $gateway)->submit($incompatibleSubmission, $now);
            $this->fail('Expected an incompatible actor to conflict.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertSame(0, $this->numberCalls);
        $this->assertCount(0, $gateway->requests);
        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
    }

    public function testHousekeepingDeletesAnUncertainOrderWithoutContactingStripe(): void
    {
        $createdAt = new DateTimeImmutable('-15 days');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $gateway = new FakeCheckoutSessionGateway();
        $gateway->creationFailure = new CheckoutSessionGatewayException(
            new CheckoutSessionFailure(CheckoutSessionFailureType::Uncertain, true),
            new RuntimeException('PRIVATE_CREATION_ERROR'),
        );
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $createdAt);

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $createdAt);
            $this->fail('Expected uncertain creation.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
        }

        $pageUuid = OrderData::pageUuid(self::ORDER_UUID);
        $store = new OrderPageStore($this->kirby);
        $before = $store->data($store->order($pageUuid) ?? $this->fail('Missing uncertain order.'));
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $before['checkoutStatus']);
        $this->kirby->impersonate('kirby', fn() => (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'incompleteOrderRetentionDays' => '14',
        ]));
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->never())->method('request');
        ApiRequestor::setHttpClient($http);
        $runtimeFactory = new RuntimeFactory($this->kirby);

        $outcome = $runtimeFactory->housekeepingRunner()->run()->toArray();
        $this->assertSame(1, $outcome['deletedOrders']);
        $this->assertNull($store->order($pageUuid));
        $this->assertCount(1, $gateway->requests);
    }

    public function testAnUncertainFailurePersistsTheExactAttemptBeforeItCanBeRetried(): void
    {
        // A trailing newline added during YAML decoding would change the saved request fingerprint.
        $customText = ['submit' => ['message' => "Workshop registration\nTwo tickets"]];
        $this->requestFilter = static fn(array $parameters): array => [
            ...$parameters,
            'custom_text' => $customText,
        ];

        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $failure = new CheckoutSessionFailure(
            type: CheckoutSessionFailureType::Uncertain,
            retryable: true,
            requestId: 'req_uncertain',
            providerCode: 'api_connection_error',
            providerType: 'api_connection_error',
        );
        $firstGateway = new FakeCheckoutSessionGateway();
        $firstGateway->creationFailure = new CheckoutSessionGatewayException(
            failure: $failure,
            error: new RuntimeException('private'),
        );

        try {
            $this->creator($configuration, $firstGateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected an uncertain provider result.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
            $this->assertTrue($error->isRetryable());
        }

        $store = new OrderPageStore($this->kirby);
        $page = $store->order($orderCreationContext->pageUuid()) ?? $this->fail('Attempt was not persisted.');
        $data = $store->data($page);
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $data['checkoutStatus']);
        $this->assertSame('provider_uncertain', OrderData::map($checkoutAttempt['providerFailure'])['type']);
        $this->assertSame('2026-09-12T11:00:00Z', $checkoutAttempt['retryUntil']);
        $this->assertSame($firstGateway->requests[0]->parameters(), $checkoutAttempt['sessionRequest']);
        $this->assertSame($firstGateway->idempotencyKeys[0], $checkoutAttempt['idempotencyKey']);

        $sessionRequest = new SessionRequest(OrderData::map($checkoutAttempt['sessionRequest']));
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $retryGateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $this->requestFilter = static fn(): never => throw new RuntimeException('An existing request must not be rebuilt.');
        $presentation = $this->creator($configuration, $retryGateway)->submit($checkoutSubmission, $now->add(new DateInterval('PT1M')));

        $this->assertTrue($presentation->isReused());
        $this->assertSame(1, $this->requestCalls);
        $this->assertSame(1, $this->numberCalls);
        $retriedParameters = $retryGateway->requests[0]->parameters();
        $this->assertSame($customText, $retriedParameters['custom_text'] ?? null);
        $this->assertSame($checkoutAttempt['sessionRequest'], $retriedParameters);
        $this->assertSame([$checkoutAttempt['idempotencyKey']], $retryGateway->idempotencyKeys);
    }

    public function testRejectedProviderResultBecomesADurableCreationFailure(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $rejectedOrder = $this->orderCreationContext($checkoutContext);
        $rejectedGateway = new FakeCheckoutSessionGateway();
        $rejectedGateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(
                type: CheckoutSessionFailureType::Rejected,
                retryable: false,
                requestId: 'req_rejected',
                providerCode: 'parameter_invalid_integer',
                providerType: 'invalid_request_error',
            ),
            error: new RuntimeException('private'),
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, $rejectedGateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected a rejected provider result.');
        } catch (CheckoutSessionException $error) {
            $this->assertFalse($error->isRetryable());
        }

        $store = new OrderPageStore($this->kirby);
        $rejectedData = $store->data($store->order($rejectedOrder->pageUuid()) ?? $this->fail('Rejected order was not persisted.'));
        $this->assertSame(CheckoutStatus::CreationFailed->value, $rejectedData['checkoutStatus']);
    }

    /** @param array{clientReferenceId?: string, clientSecret?: string} $overrides */
    #[DataProvider('incompatibleProviderResults')]
    public function testIncompatibleProviderResultBecomesADurableUncertainAttempt(UiMode $uiMode, array $overrides): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure($uiMode);
        $checkoutContext = $this->checkoutContext(uiMode: $uiMode);
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
            now: $now,
            overrides: $overrides,
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]))->submit($checkoutSubmission, $now);
            $this->fail('Expected an incompatible provider result.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_incompatible', $error->errorCode());
        }

        $store = new OrderPageStore($this->kirby);
        $data = $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Incompatible order was not persisted.'));
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $data['checkoutStatus']);
        $this->assertArrayNotHasKey('stripeCheckoutSessionId', $data);
    }

    /** @return iterable<string, array{UiMode, array{clientReferenceId?: string, clientSecret?: string}}> */
    public static function incompatibleProviderResults(): iterable
    {
        yield 'wrong order reference' => [UiMode::Hosted, ['clientReferenceId' => 'page://wrong']];
        yield 'malformed presentation secret' => [UiMode::Embedded, ['clientSecret' => ' secret']];
    }

    #[DataProvider('retryDeadlineFailureTypes')]
    public function testRetryDeadlinePreservesUnresolvedCreationAndPreventsDeletion(
        CheckoutSessionFailureType $failureType,
        CheckoutStatus $checkoutStatus,
        string $errorCode,
    ): void {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $gateway = new FakeCheckoutSessionGateway();
        $gateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(type: $failureType, retryable: true),
            error: new RuntimeException('private'),
        );
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected the initial provider failure.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame($errorCode, $error->errorCode());
        }

        $store = new OrderPageStore($this->kirby);
        $page = $store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order was not persisted.');
        $before = $store->data($page);
        $this->assertSame($checkoutStatus->value, $before['checkoutStatus']);
        $retryGateway = new FakeCheckoutSessionGateway();

        try {
            $this->creator($configuration, $retryGateway)->submit($checkoutSubmission, $now->add(new DateInterval('PT23H')));
            $this->fail('Expected the retry deadline to prevent another mutation.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.attempt_retry_expired', $error->errorCode());
            $this->assertFalse($error->isRetryable());
        }

        $this->assertSame($before, $store->data($page));
        $this->assertSame([], $retryGateway->requests);
        $policy = new RetentionPolicy($configuration->settings());
        $this->assertFalse($store->deleteEligible($orderCreationContext->pageUuid(), $policy, $now->modify('+23 hours')));
        $this->assertFalse($store->deleteManually($orderCreationContext->pageUuid(), $now->modify('+7 days')));
        $this->assertTrue($store->deleteEligible($orderCreationContext->pageUuid(), $policy, $now->modify('+7 days')));
    }

    /** @return iterable<string, array{CheckoutSessionFailureType, CheckoutStatus, string}> */
    public static function retryDeadlineFailureTypes(): iterable
    {
        yield 'creating after unavailable provider' => [
            CheckoutSessionFailureType::Unavailable,
            CheckoutStatus::Creating,
            'checkout.session_unavailable',
        ];
        yield 'uncertain provider outcome' => [
            CheckoutSessionFailureType::Uncertain,
            CheckoutStatus::CreationUncertain,
            'checkout.session_uncertain',
        ];
    }

    public function testChangedSelectionCannotReuseAnExistingAttempt(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $creator = $this->creator($configuration, $gateway);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator->submit($checkoutSubmission, $now);

        // Keep the context fingerprint fixed to isolate the change in selected options.
        $changedCheckoutContext = $this->checkoutContext(selectedOption: 'changed');
        $changedSubmission = new CheckoutSubmission($checkoutSubmission->attempt(), new NewPurchase(
            checkoutContext: $changedCheckoutContext,
            destinations: CheckoutSubmissionFactory::destinations($changedCheckoutContext->uiMode()),
            initiatingShippingSnapshot: InitiatingShippingSnapshotFactory::fromCheckout($changedCheckoutContext),
            attemptBinding: AttemptBinding::direct(
                items: [$changedCheckoutContext->items()[0]->productRequest()],
                contextFingerprint: CheckoutContextFingerprint::fromCheckout($checkoutContext),
                guestReference: $checkoutSubmission->attempt()->context()->guestReference(),
            ),
        ));

        try {
            $creator->submit($changedSubmission, $now);
            $this->fail('Expected changed options to conflict with the original attempt.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertCount(1, $gateway->requests);
        $this->assertSame([], $gateway->retrievals);
    }

    public function testChangedStripeCredentialModeCannotReuseAnExistingAttempt(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $creator = $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]));
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator->submit($checkoutSubmission, $now);

        $retryGateway = new FakeCheckoutSessionGateway();

        try {
            $this->creator(
                configuration: $this->configure(UiMode::Hosted, secretKey: 'sk_live_checkout'),
                gateway: $retryGateway,
            )->submit($checkoutSubmission, $now);
            $this->fail('Expected live credentials to conflict with the test mode attempt.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertSame([], $retryGateway->requests);
        $this->assertSame([], $retryGateway->retrievals);
    }

    public function testChangedStripeCredentialCannotReuseAnExistingAttemptInTheSameMode(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted, secretKey: 'sk_test_first');
        $checkoutContext = $this->checkoutContext();
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->persistUncertainAttempt(
            configuration: $configuration,
            checkoutSubmission: $checkoutSubmission,
            now: $now,
            retryable: true,
        );

        $retryGateway = new FakeCheckoutSessionGateway();

        try {
            $this->creator(
                configuration: $this->configure(UiMode::Hosted, secretKey: 'sk_test_second'),
                gateway: $retryGateway,
            )->submit($checkoutSubmission, $now);
            $this->fail('Expected another Stripe credential to conflict with the attempt.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertSame([], $retryGateway->requests);
        $this->assertSame([], $retryGateway->retrievals);
    }

    public function testUnknownCredentialModeUsesStripeResponseAsTheAuthority(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted, secretKey: 'opaque_future_key');
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
            now: $now,
            overrides: ['liveMode' => true],
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator = $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]));
        $presentation = $creator->submit($checkoutSubmission, $now);

        $this->assertFalse($presentation->isReused());
    }

    public function testAWebhookObservationCanWinBeforeTheCreateResponseIsAttached(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $store = new OrderPageStore($this->kirby);
        $gateway->beforeCreate = static function () use ($store, $orderCreationContext, $checkoutSessionRecord, $now): void {
            $page = $store->order($orderCreationContext->pageUuid());

            if ($page === null) {
                throw new RuntimeException('The order must exist before the provider mutation.');
            }

            $store->update($orderCreationContext->pageUuid(), static function (array $data) use ($checkoutSessionRecord, $now): array {
                $data['stripeShippingRateIds'] = ['shr_test_option_0'];
                $data['stripeCheckoutSessionId'] = $checkoutSessionRecord->id;
                $data['checkoutStatus'] = CheckoutStatus::Open->value;
                $data['checkoutOpenedAt'] = OrderData::timestamp($now);
                $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

                return $data;
            });
        };

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $presentation = $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);

        $this->assertSame($orderCreationContext->pageUuid(), $presentation->orderPageUuid());
        $this->assertSame(CheckoutStatus::Open->value, $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order missing.'))['checkoutStatus']);
    }

    public function testAConcurrentSessionAssociationWinsOverALateCreationFailure(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $store = new OrderPageStore($this->kirby);
        $gateway = new FakeCheckoutSessionGateway(retrievalResults: [$checkoutSessionRecord->id => $checkoutSessionRecord]);
        $gateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(
                type: CheckoutSessionFailureType::Unavailable,
                retryable: true,
            ),
            error: new RuntimeException('private'),
        );
        $gateway->beforeCreate = static function () use ($store, $orderCreationContext, $checkoutSessionRecord, $now): void {
            $store->update($orderCreationContext->pageUuid(), static function (array $data) use ($checkoutSessionRecord, $now): array {
                $data['stripeShippingRateIds'] = ['shr_test_option_0'];
                $data['stripeCheckoutSessionId'] = $checkoutSessionRecord->id;
                $data['checkoutStatus'] = CheckoutStatus::Open->value;
                $data['checkoutOpenedAt'] = OrderData::timestamp($now);
                $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

                return $data;
            });
        };

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $presentation = $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);

        $this->assertTrue($presentation->isReused());
        $this->assertSame([$checkoutSessionRecord->id], $gateway->retrievals);
        $data = $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order missing.'));
        $this->assertSame(CheckoutStatus::Open->value, $data['checkoutStatus']);
        $this->assertNull(OrderData::map($data['checkoutAttempt'])['providerFailure']);
    }

    public function testEarlierSubmissionCanRecordARejectedReplayOnALaterOrder(): void
    {
        $acceptedAt = new DateTimeImmutable('-1 minute');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        // A later submission won the creation lock while the earlier one was still preparing the purchase.
        $createdAt = $acceptedAt->modify('+1 second');
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $acceptedAt);
        $this->persistUncertainAttempt($configuration, $checkoutSubmission, $createdAt, retryable: true);

        $checkoutSessionGateway = new FakeCheckoutSessionGateway();
        $checkoutSessionGateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(CheckoutSessionFailureType::Rejected, false),
            error: new RuntimeException('Rejected'),
        );
        $beforeReplay = new DateTimeImmutable();

        try {
            $this->creator($configuration, $checkoutSessionGateway)->submit($checkoutSubmission, $acceptedAt);
            $this->fail('Expected the replay to be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
            $this->assertFalse($error->isRetryable());
        }

        $orderPageStore = new OrderPageStore($this->kirby);
        $orderData = $orderPageStore->orderData(OrderData::pageUuid(self::ORDER_UUID)) ?? $this->fail('Order missing.');
        $checkoutAttempt = OrderData::map($orderData['checkoutAttempt']);
        $providerFailure = OrderData::map($checkoutAttempt['providerFailure']);
        $this->assertFalse($providerFailure['retryable']);
        $this->assertGreaterThanOrEqual(OrderData::timestamp($beforeReplay), $providerFailure['occurredAt']);
    }

    public function testEarlierSubmissionCanAttachASessionToALaterOrder(): void
    {
        $acceptedAt = new DateTimeImmutable('-1 minute');
        $createdAt = $acceptedAt->modify('+1 second');
        $configuration = $this->configure(UiMode::Embedded);
        $checkoutContext = $this->checkoutContext(uiMode: UiMode::Embedded);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $acceptedAt);
        $this->persistUncertainAttempt($configuration, $checkoutSubmission, $createdAt, retryable: true);

        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $createdAt);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $createdAt);
        $beforeReplay = new DateTimeImmutable();
        $creator = $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]));
        $checkoutSessionPresentation = $creator->submit($checkoutSubmission, $acceptedAt);

        $this->assertTrue($checkoutSessionPresentation->isReused());
        $orderPageStore = new OrderPageStore($this->kirby);
        $orderData = $orderPageStore->orderData($orderCreationContext->pageUuid()) ?? $this->fail('Order missing.');
        $this->assertSame($checkoutSessionRecord->id, $orderData['stripeCheckoutSessionId']);
        $this->assertGreaterThanOrEqual(OrderData::timestamp($beforeReplay), $orderData['checkoutOpenedAt']);
    }

    public function testLateTimeoutCannotUndoAConcurrentNoRetryDecision(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $gateway = new FakeCheckoutSessionGateway();
        $gateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(CheckoutSessionFailureType::Uncertain, true),
            error: new RuntimeException('Timeout'),
        );
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $gateway->beforeCreate = function () use ($configuration, $checkoutSubmission, $now): void {
            $this->persistUncertainAttempt($configuration, $checkoutSubmission, $now, retryable: false);
        };

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected the uncertain attempt to wait for reconciliation.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
            $this->assertFalse($error->isRetryable());
        }

        $store = new OrderPageStore($this->kirby);
        $data = $store->orderData(OrderData::pageUuid(self::ORDER_UUID)) ?? $this->fail('Order missing.');
        $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
        $this->assertFalse(OrderData::map($checkoutAttempt['providerFailure'])['retryable']);
    }

    public function testNonRetryableUncertainAttemptWaitsForReconciliation(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->persistUncertainAttempt(
            configuration: $configuration,
            checkoutSubmission: $checkoutSubmission,
            now: $now,
            retryable: false,
        );

        $retryGateway = new FakeCheckoutSessionGateway();

        try {
            $this->creator($configuration, $retryGateway)->submit($checkoutSubmission, $now->add(new DateInterval('PT1M')));
            $this->fail('Expected the uncertain attempt to wait for reconciliation.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
            $this->assertFalse($error->isRetryable());
        }

        $this->assertSame([], $retryGateway->requests);
    }

    public function testConcurrentTerminalObservationSuppressesAStalePresentation(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $store = new OrderPageStore($this->kirby);
        $gateway->beforeCreate = static function () use ($store, $orderCreationContext, $checkoutSessionRecord, $now): void {
            $store->update($orderCreationContext->pageUuid(), static function (array $data) use ($checkoutSessionRecord, $now): array {
                $data['stripeShippingRateIds'] = ['shr_test_option_0'];
                $data['stripeCheckoutSessionId'] = $checkoutSessionRecord->id;
                $data['checkoutStatus'] = CheckoutStatus::Expired->value;
                $data['checkoutExpiredAt'] = OrderData::timestamp($now);
                $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

                return $data;
            });
        };

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected the terminal observation to close the attempt.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.attempt_closed', $error->errorCode());
            $this->assertSame(CheckoutStatus::Expired, $error->checkoutStatus());
        }
    }

    public function testProviderMetadataOrderAndAdditionalCustomKeysDoNotAffectCorrelation(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $metadata = $sessionRequest->parameters()['metadata'] ?? [];

        if (is_array($metadata) === false) {
            $this->fail('Expected request metadata.');
        }

        $reorderedMetadata = ['custom_key' => 'value'];

        foreach (array_reverse($metadata, true) as $key => $value) {
            if (is_string($key) === false || is_string($value) === false) {
                $this->fail('Expected string request metadata.');
            }

            $reorderedMetadata[$key] = $value;
        }

        $checkoutSessionRecord = $this->checkoutSessionRecord(
            orderCreationContext: $orderCreationContext,
            sessionRequest: $sessionRequest,
            now: $now,
            overrides: ['metadata' => $reorderedMetadata],
        );

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator = $this->creator($configuration, new FakeCheckoutSessionGateway([$checkoutSessionRecord]));
        $presentation = $creator->submit($checkoutSubmission, $now);

        $this->assertFalse($presentation->isReused());
    }

    public function testRetrievalPreservesTheProviderFailureRetryPolicy(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $creator = $this->creator($configuration, $gateway);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $creator->submit($checkoutSubmission, $now);
        $gateway->retrievalFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(
                type: CheckoutSessionFailureType::Rejected,
                retryable: false,
            ),
            error: new RuntimeException('private'),
        );

        try {
            $creator->submit($checkoutSubmission, $now);
            $this->fail('Expected retrieval to fail.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_rejected', $error->errorCode());
            $this->assertFalse($error->isRetryable());
        }
    }

    public function testAConflictingSessionObservedBeforeTheResponseIsRejected(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $store = new OrderPageStore($this->kirby);
        $gateway->beforeCreate = static function () use ($store, $orderCreationContext, $now): void {
            $store->update($orderCreationContext->pageUuid(), static function (array $data) use ($now): array {
                $data['stripeShippingRateIds'] = ['shr_test_conflict'];
                $data['stripeCheckoutSessionId'] = 'cs_test_conflict';
                $data['checkoutStatus'] = CheckoutStatus::Open->value;
                $data['checkoutOpenedAt'] = OrderData::timestamp($now);
                $data['updatedAt'] = max($data['updatedAt'], OrderData::timestamp($now));

                return $data;
            });
        };

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected the conflicting Session identity to be rejected.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_incompatible', $error->errorCode());
        }

        $data = $store->data($store->order($orderCreationContext->pageUuid()) ?? $this->fail('Order missing.'));
        $this->assertSame('cs_test_conflict', $data['stripeCheckoutSessionId']);
    }

    public function testAValidatedProviderResponseStillReportsALocalAttachmentFailure(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $store = new OrderPageStore($this->kirby);
        $gateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $gateway->beforeCreate = static function () use ($store, $orderCreationContext): void {
            $page = $store->order($orderCreationContext->pageUuid());

            if ($page === null) {
                throw new RuntimeException('The order must exist before the provider mutation.');
            }

            unlink($page->root() . '/stripe-checkout-order.txt');
        };

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected local Session attachment to fail.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_attachment_failed', $error->errorCode());
            $this->assertTrue($error->isRetryable());
        }

        $this->assertCount(1, $gateway->requests);
    }

    public function testAValidationFailureCreatesNeitherAnOrderNorAProviderRequest(): void
    {
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $gateway = new FakeCheckoutSessionGateway();
        $this->requestFilter = static function (array $parameters): array {
            $parameters['mode'] = 'subscription';

            return $parameters;
        };
        $creator = $this->creator($configuration, $gateway);
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);

        try {
            $creator->submit($checkoutSubmission, $now);
            $this->fail('Expected request validation to fail.');
        } catch (InvalidSessionRequestException $error) {
            $this->assertSame('session_request.invariant_violation', $error->errorCode());
        }

        $this->assertCount(0, (new OrderPageStore($this->kirby))->orders());
        $this->assertSame([], $gateway->requests);
    }

    public function testANewCustomerAttemptCreatesANewOrderAndSession(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $firstOrder = $this->orderCreationContext($checkoutContext);
        $secondOrder = $this->orderCreationContext($checkoutContext, orderUuid: self::SECOND_ORDER_UUID);
        $firstRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $secondRequest = $this->sessionRequest(checkoutContext: $checkoutContext, orderUuid: self::SECOND_ORDER_UUID, configuration: $configuration, now: $now);
        $gateway = new FakeCheckoutSessionGateway(results: [
            $this->checkoutSessionRecord(orderCreationContext: $firstOrder, sessionRequest: $firstRequest, now: $now),
            $this->checkoutSessionRecord(orderCreationContext: $secondOrder, sessionRequest: $secondRequest, now: $now),
        ]);
        $creator = $this->creator($configuration, $gateway);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $first = $creator->submit($checkoutSubmission, $now);
        $secondSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now, self::SECOND_ORDER_UUID);
        $second = $creator->submit($secondSubmission, $now);

        $this->assertNotSame($first->orderPageUuid(), $second->orderPageUuid());
        $this->assertCount(2, $gateway->requests);
        $this->assertCount(2, (new OrderPageStore($this->kirby))->orders());
    }

    #[DataProvider('changedSubmissionContexts')]
    public function testChangedSubmissionContextCannotReuseAnAttempt(string $change): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $gateway = new FakeCheckoutSessionGateway([
            $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now),
        ]);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
        $changedCheckoutContext = new CheckoutContext(
            items: $change === 'currency' ? [ProductFixture::lineItem(new Product(
                reference: 'page://product',
                name: 'Product',
                requiresShipping: true,
                price: new Price(Money::of('16', 'USD')),
            ))] : $checkoutContext->items(),
            languageCode: $checkoutContext->languageCode(),
            locale: $checkoutContext->locale(),
            userUuid: $change === 'actor' ? 'user://other' : null,
            checkoutSource: $change === 'source' ? CheckoutSource::Cart : CheckoutSource::Direct,
            uiMode: $change === 'uiMode' ? UiMode::Embedded : UiMode::Hosted,
        );
        $attemptBinding = $change === 'contextFingerprint'
            ? AttemptBinding::direct(
                items: [new ProductRequest('page://product', 2, ['size' => 'large'])],
                contextFingerprint: hash('sha256', 'changed Checkout context'),
                guestReference: $checkoutSubmission->attempt()->context()->guestReference(),
            )
            : AttemptBinding::fromBrowserAttempt($checkoutSubmission->attempt());
        $changedSubmission = new CheckoutSubmission($checkoutSubmission->attempt(), new NewPurchase(
            checkoutContext: $changedCheckoutContext,
            destinations: CheckoutSubmissionFactory::destinations($changedCheckoutContext->uiMode()),
            initiatingShippingSnapshot: InitiatingShippingSnapshotFactory::fromCheckout($changedCheckoutContext),
            attemptBinding: $attemptBinding,
        ));

        try {
            $this->creator(
                configuration: $configuration,
                gateway: $gateway,
                stripeApiVersion: $change === 'apiVersion' ? 'changed-api-version' : ApiVersion::CURRENT,
            )->submit($changedSubmission, $now);
            $this->fail('Changed context must not reuse the attempt.');
        } catch (CheckoutInputException $error) {
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $this->assertSame([], $gateway->retrievals);
        $this->assertCount(1, $gateway->requests);
        $this->assertSame(1, $this->numberCalls);
        $this->assertSame(1, $this->requestCalls);
    }

    /** @return iterable<string, array{string}> */
    public static function changedSubmissionContexts(): iterable
    {
        $changes = ['currency', 'uiMode', 'actor', 'source', 'contextFingerprint', 'apiVersion'];

        foreach ($changes as $change) {
            yield $change => [$change];
        }
    }

    #[DataProvider('raceTokens')]
    public function testLockedRecheckAdoptsOnlyTheMatchingConcurrentAttempt(bool $sameToken): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $checkoutSessionRecord = $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now);
        $winnerGateway = new FakeCheckoutSessionGateway([$checkoutSessionRecord]);
        $winner = $this->creator($configuration, $winnerGateway);
        $loserGateway = new FakeCheckoutSessionGateway(retrievalResults: [$checkoutSessionRecord->id => $checkoutSessionRecord]);
        $winningSubmission = $sameToken
            ? $checkoutSubmission
            : CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $loser = $this->creator($configuration, $loserGateway);

        // Both submissions have prepared shipping before the first one wins the Order lock.
        $winner->submit($winningSubmission, $now);

        try {
            $presentation = $loser->submit($checkoutSubmission, $now);
            $this->assertTrue($sameToken, 'A different nonce must not adopt the concurrent order.');
            $this->assertTrue($presentation->isReused());
        } catch (CheckoutInputException $error) {
            $this->assertFalse($sameToken);
            $this->assertSame('checkout.attempt_conflict', $error->errorCode());
        }

        $store = new OrderPageStore($this->kirby);
        $page = $store->order($orderCreationContext->pageUuid()) ?? $this->fail('The winner must be persisted.');
        $this->assertCount(1, $store->orders());
        $this->assertSame($orderCreationContext->orderNumber(), $store->data($page)['orderNumber']);
        $this->assertCount(1, $winnerGateway->requests);
        $this->assertSame([], $loserGateway->requests);
        $this->assertCount($sameToken ? 1 : 0, $loserGateway->retrievals);
        $this->assertSame(1, $this->requestCalls);
        $this->assertSame(1, $this->numberCalls);
    }

    /** @return iterable<string, array{bool}> */
    public static function raceTokens(): iterable
    {
        yield 'same attempt' => [true];
        yield 'same UUID but different nonce' => [false];
    }

    public function testProviderAndLifecycleWorkRunOutsideWriteLocks(): void
    {
        $now = new DateTimeImmutable('2026-09-11T12:00:00Z');
        $configuration = $this->configure(UiMode::Hosted);
        $checkoutContext = $this->checkoutContext();
        $orderCreationContext = $this->orderCreationContext($checkoutContext);
        $sessionRequest = $this->sessionRequest(checkoutContext: $checkoutContext, configuration: $configuration, now: $now);
        $gateway = new FakeCheckoutSessionGateway([
            $this->checkoutSessionRecord(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest, now: $now),
        ]);
        $kirby = $this->kirby;
        // These locks reject reentrant acquisition, so a callback running inside either write boundary fails here
        // instead of silently passing the check.
        $checkLocks = static fn(): bool => OrderWriteLock::run(
            $kirby,
            'checkout-attempt:' . self::ORDER_UUID,
            static fn(): bool => OrderWriteLock::run(
                $kirby,
                OrderSchema::ORDERS_PAGE_ID . '/' . self::ORDER_UUID,
                static fn(): bool => true,
            ),
        );
        $observations = [];
        $gateway->beforeCreate = static function () use ($checkLocks, &$observations): void {
            $observations['provider'] = $checkLocks();
        };
        $this->kirby->extend(['hooks' => [
            'programmatordev.stripe-checkout.order.created' => function () use ($checkLocks, &$observations): void {
                $observations['order.created'] = $checkLocks();
            },
            'programmatordev.stripe-checkout.session.created' => function () use ($checkLocks, &$observations): void {
                $observations['session.created'] = $checkLocks();
            },
        ]]);

        $checkoutSubmission = CheckoutSubmissionFactory::fromCheckout($this->kirby, $checkoutContext, $now);
        $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);

        $this->assertSame([
            'order.created' => true,
            'provider' => true,
            'session.created' => true,
        ], $observations);
    }

    /** @return iterable<string, array{UiMode}> */
    public static function uiModes(): iterable
    {
        foreach (UiMode::cases() as $uiMode) {
            yield $uiMode->value => [$uiMode];
        }
    }

    /** @return iterable<string, array{UiMode, CheckoutSource}> */
    public static function uiModesAndCheckoutSources(): iterable
    {
        foreach (UiMode::cases() as $uiMode) {
            foreach (CheckoutSource::cases() as $checkoutSource) {
                yield "$uiMode->value $checkoutSource->value" => [$uiMode, $checkoutSource];
            }
        }
    }

    /** @return iterable<string, array{UiMode, PriceSource, CheckoutSource, bool, bool}> */
    public static function creationScenarios(): iterable
    {
        yield 'hosted direct digital purchase with Kirby price' => [
            UiMode::Hosted,
            PriceSource::Kirby,
            CheckoutSource::Direct,
            false,
            false,
        ];
        yield 'embedded cart purchase with shipping and Stripe price' => [
            UiMode::Embedded,
            PriceSource::Stripe,
            CheckoutSource::Cart,
            true,
            false,
        ];
        yield 'hosted direct mixed purchase' => [
            UiMode::Hosted,
            PriceSource::Kirby,
            CheckoutSource::Direct,
            true,
            true,
        ];
    }

    private function persistUncertainAttempt(
        Configuration $configuration,
        CheckoutSubmission $checkoutSubmission,
        DateTimeImmutable $now,
        bool $retryable,
    ): void {
        // Establish retry/reconciliation preconditions through the real creation path.
        // Fail here if setup did not reach the state the scenario requires.
        $gateway = new FakeCheckoutSessionGateway();
        $gateway->creationFailure = new CheckoutSessionGatewayException(
            failure: new CheckoutSessionFailure(
                type: CheckoutSessionFailureType::Uncertain,
                retryable: $retryable,
            ),
            error: new RuntimeException('private'),
        );

        try {
            $this->creator($configuration, $gateway)->submit($checkoutSubmission, $now);
            $this->fail('Expected an uncertain provider result during setup.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame('checkout.session_uncertain', $error->errorCode());
            $this->assertSame($retryable, $error->isRetryable());
        }

        $store = new OrderPageStore($this->kirby);
        $page = $store->order(OrderData::pageUuid(self::ORDER_UUID)) ?? $this->fail('Uncertain order was not persisted.');
        $this->assertSame(CheckoutStatus::CreationUncertain->value, $store->data($page)['checkoutStatus']);
        $this->assertCount(1, $gateway->requests);
    }

    private function configure(
        UiMode $uiMode,
        string $secretKey = 'sk_test_checkout',
        PriceSource $priceSource = PriceSource::Kirby,
    ): Configuration {
        // All collaborators read the same configuration.
        // Cloning retains the disposable site's roots, including orders used by credential-rotation tests.
        $this->kirby = $this->kirby->clone([
            'options' => [
                'programmatordev.stripe-checkout' => [
                    'settings' => [
                        'currency' => 'EUR',
                        'uiMode' => $uiMode->value,
                        'priceSource' => $priceSource->value,
                    ],
                    'stripe' => [
                        'secretKey' => $secretKey,
                    ],
                ],
            ],
        ]);
        $this->registerTestHooks();

        return (new RuntimeFactory($this->kirby))->checkoutConfiguration();
    }

    private function checkoutContext(
        UiMode $uiMode = UiMode::Hosted,
        PriceSource $priceSource = PriceSource::Kirby,
        string $selectedOption = 'large',
        bool $requiresShipping = true,
        CheckoutSource $checkoutSource = CheckoutSource::Direct,
        bool $mixed = false,
    ): CheckoutContext {
        $unitPrice = Money::of('16', 'EUR');
        $stripePrice = $priceSource === PriceSource::Stripe ? new StripePrice(
            priceId: 'price_checkouttest',
            productId: 'prod_checkouttest',
            name: 'Provider product',
            unitPrice: (new StripeCurrencyRegistry())->fromMoney($unitPrice),
            taxBehavior: \Stripe\Price::TAX_BEHAVIOR_UNSPECIFIED,
        ) : null;
        $price = $stripePrice === null ? new Price($unitPrice) : new StripePriceReference($stripePrice->priceId());
        $product = new Product(
            reference: 'page://product',
            name: 'T-shirt',
            requiresShipping: $requiresShipping,
            price: $price,
            productOptions: ProductFixture::singleVariant(
                options: [new SelectedOption(
                    optionId: 'size',
                    optionName: 'Size',
                    valueId: $selectedOption,
                    valueName: ucfirst($selectedOption),
                )],
                price: $price,
                requiresShipping: $requiresShipping,
                id: 'variant-' . $selectedOption,
            ),
        );
        $lineItems = [ProductFixture::lineItem(
            product: $product,
            quantity: 2,
            selectedOptions: ['size' => $selectedOption],
            stripePrice: $stripePrice,
        )];

        if ($mixed) {
            $lineItems[] = ProductFixture::lineItem(new Product(
                reference: 'page://digital',
                name: 'Digital product',
                requiresShipping: false,
                price: $price,
            ), stripePrice: $stripePrice);
        }

        return new CheckoutContext(
            items: $lineItems,
            languageCode: null,
            locale: 'en_US',
            userUuid: null,
            checkoutSource: $checkoutSource,
            uiMode: $uiMode,
        );
    }

    private function orderCreationContext(CheckoutContext $checkoutContext, string $orderUuid = self::ORDER_UUID): OrderCreationContext
    {
        return new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: (new OrderNumberFormatter())->format($orderUuid),
            lineItems: array_map(InitiatingLineItemSnapshot::fromCheckoutLineItem(...), $checkoutContext->items()),
            currency: 'EUR',
            checkoutSource: $checkoutContext->checkoutSource(),
            cartRevision: $checkoutContext->checkoutSource() === CheckoutSource::Cart ? 'revision' : null,
            userUuid: $checkoutContext->userUuid(),
            languageCode: $checkoutContext->languageCode(),
            uiMode: $checkoutContext->uiMode(),
        );
    }

    private function sessionRequest(
        CheckoutContext $checkoutContext,
        Configuration $configuration,
        DateTimeImmutable $now,
        ?InitiatingShippingSnapshot $initiatingShippingSnapshot = null,
        string $orderUuid = self::ORDER_UUID,
    ): SessionRequest {
        // Build a compatible request for the offline provider fixture.
        // Exact payload mappings are tested separately in SessionRequestBuilderTest.
        $sessionRequestContext = (new SessionRequestContextFactory($this->kirby))->create(
            orderCreationContext: $this->orderCreationContext($checkoutContext, $orderUuid),
            checkoutSettings: $configuration->settings()->checkoutSettings(),
            createdAt: $now,
            destinations: CheckoutSubmissionFactory::destinations($checkoutContext->uiMode()),
            initiatingUrl: 'https://kirby-stripe-checkout.test/product',
        );

        return (new SessionRequestBuilder(
            kirby: $this->kirby,
            settings: $configuration->settings(),
            checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
        ))->build(
            $sessionRequestContext,
            $initiatingShippingSnapshot ?? ($checkoutContext->shippableItems() !== []
                ? InitiatingShippingSnapshotFactory::fromCheckout($checkoutContext)
                : null),
        );
    }

    /** @param array{clientReferenceId?: string, clientSecret?: string, metadata?: array<string, string>, liveMode?: bool, shippingOptions?: mixed} $overrides */
    private function checkoutSessionRecord(
        OrderCreationContext $orderCreationContext,
        SessionRequest $sessionRequest,
        DateTimeImmutable $now,
        array $overrides = [],
    ): CheckoutSessionRecord {
        $parameters = $sessionRequest->parameters();
        $uiMode = $orderCreationContext->uiMode();
        $metadata = $parameters['metadata'] ?? null;

        if (is_array($metadata) === false || array_is_list($metadata)) {
            throw new RuntimeException('The test Session request requires metadata.');
        }

        /** @var array<string, mixed> $metadata */
        $shippingOptions = array_key_exists('shippingOptions', $overrides)
            ? $overrides['shippingOptions']
            : $this->providerShippingOptions($parameters);

        return new CheckoutSessionRecord(
            id: 'cs_test_' . $orderCreationContext->uuid(),
            createdAt: $now->getTimestamp(),
            expiresAt: is_int($parameters['expires_at']) ? $parameters['expires_at'] : null,
            status: 'open',
            paymentStatus: 'unpaid',
            liveMode: $overrides['liveMode'] ?? false,
            mode: 'payment',
            uiMode: is_string($parameters['ui_mode']) ? $parameters['ui_mode'] : null,
            currency: 'eur',
            clientReferenceId: $overrides['clientReferenceId'] ?? $orderCreationContext->pageUuid(),
            integrationIdentifier: is_string($parameters['integration_identifier']) ? $parameters['integration_identifier'] : null,
            metadata: $overrides['metadata'] ?? $metadata,
            requestId: 'req_' . $orderCreationContext->uuid(),
            url: $uiMode === UiMode::Hosted ? 'https://checkout.stripe.com/c/pay/' . $orderCreationContext->uuid() : null,
            clientSecret: $overrides['clientSecret'] ?? ($uiMode === UiMode::Embedded ? 'cs_test_secret_' . $orderCreationContext->uuid() : null),
            shippingOptions: $shippingOptions,
        );
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<array{shipping_amount: int, shipping_rate: string}>
     */
    private function providerShippingOptions(array $parameters): array
    {
        $requestOptions = $parameters['shipping_options'] ?? [];

        if (is_array($requestOptions) === false || array_is_list($requestOptions) === false) {
            throw new RuntimeException('The test Session request contains invalid shipping options.');
        }

        return array_map(
            static fn(int $index): array => [
                'shipping_amount' => 500 + $index,
                'shipping_rate' => 'shr_test_option_' . $index,
            ],
            array_keys($requestOptions),
        );
    }

    /** @param Closure(string): string|null $numberFormatter */
    private function creator(
        Configuration $configuration,
        CheckoutSessionGatewayInterface $gateway,
        string $stripeApiVersion = ApiVersion::CURRENT,
        ?Closure $numberFormatter = null,
    ): CheckoutSessionCreator {
        $checkoutPreparationFactory = new CheckoutPreparationFactory(
            checkoutResolver: (new RuntimeFactory($this->kirby))->checkoutResolver(),
            orderNumberFormatter: new OrderNumberFormatter(function (string $orderPageUuid) use ($numberFormatter): string {
                $this->numberCalls++;

                return $numberFormatter !== null
                    ? $numberFormatter($orderPageUuid)
                    : (new OrderNumberFormatter())->format(OrderData::text((new \Kirby\Uuid\Uri($orderPageUuid))->host()));
            }),
            sessionRequestBuilder: new SessionRequestBuilder(
                kirby: $this->kirby,
                settings: $configuration->settings(),
                checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
            ),
            sessionRequestCustomizer: new SessionRequestCustomizer($this->kirby),
        );

        return new CheckoutSessionCreator(
            checkoutSettings: $configuration->settings()->checkoutSettings(),
            stripeConfiguration: $configuration->stripe(),
            sessionRequestContextFactory: new SessionRequestContextFactory($this->kirby),
            orderPageStore: new OrderPageStore($this->kirby),
            browserAttemptStore: new BrowserAttemptStore($this->kirby->session()),
            sessionGateway: $gateway,
            checkoutPreparationFactory: static fn(): CheckoutPreparationFactory => $checkoutPreparationFactory,
            stripeApiVersion: $stripeApiVersion,
        );
    }

    private function assertPresentation(
        CheckoutSessionPresentation $presentation,
        UiMode $uiMode,
        bool $reused,
    ): void {
        $this->assertSame($uiMode, $presentation->uiMode());
        $this->assertSame($reused, $presentation->isReused());

        if ($uiMode === UiMode::Hosted) {
            $this->assertNotNull($presentation->redirectUrl());
            $this->assertNull($presentation->clientSecret());
        } else {
            $this->assertNull($presentation->redirectUrl());
            $this->assertNotNull($presentation->clientSecret());
        }
    }
}
