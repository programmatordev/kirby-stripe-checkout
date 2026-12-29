<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Development;

use Brick\Money\Money;
use Closure;
use DateInterval;
use DateTimeImmutable;
use Generator;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptBinding;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\AttemptToken;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutAttempt;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Collection\CustomFieldType;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\DisputeSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\Internal\PaymentSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundCollection;
use ProgrammatorDev\StripeCheckout\Order\Internal\RefundSnapshot;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Order\Payment;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionFailureType;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Checkout\Session;
use Stripe\Dispute;
use Stripe\Event;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\ShippingRate;

/** Development-only, deterministic Order catalogue for visual Panel review. */
final class OrderPanelFixtureSeeder
{
    private const CURRENCY = 'EUR';

    private const MEMBER_ORDER_UUID = 'panelorder000022';

    private const ORDER_NUMBERS = [
        'panelorder000001' => 'ORD-FIX-CREATING',
        'panelorder000002' => 'ORD-FIX-UNCERTAIN',
        'panelorder000003' => 'ORD-FIX-CREATION-FAILED',
        'panelorder000004' => 'ORD-FIX-OPEN',
        'panelorder000005' => 'ORD-FIX-EXPIRED',
        'panelorder000006' => 'ORD-FIX-PAID-DIGITAL',
        'panelorder000007' => 'ORD-FIX-PAID-PHYSICAL',
        'panelorder000008' => 'ORD-FIX-PAID-RICH',
        'panelorder000009' => 'ORD-FIX-PAYMENT-PENDING',
        'panelorder000010' => 'ORD-FIX-PAYMENT-FAILED',
        'panelorder000011' => 'ORD-FIX-NO-PAYMENT',
        'panelorder000012' => 'ORD-FIX-REFUND-PENDING',
        'panelorder000013' => 'ORD-FIX-REFUND-PARTIAL',
        'panelorder000014' => 'ORD-FIX-REFUND-FULL',
        'panelorder000015' => 'ORD-FIX-REFUND-FAILED',
        'panelorder000016' => 'ORD-FIX-DISPUTE-RESPONSE',
        'panelorder000017' => 'ORD-FIX-DISPUTE-REVIEW',
        'panelorder000018' => 'ORD-FIX-DISPUTE-LOST',
        'panelorder000019' => 'ORD-FIX-DISPUTE-WON',
        'panelorder000020' => 'ORD-FIX-FINANCIAL-MIXED',
        'panelorder000021' => 'ORD-FIX-REFUND-ACTION',
        self::MEMBER_ORDER_UUID => 'ORD-FIX-MEMBER',
        'panelorder000023' => 'ORD-FIX-PREVIOUS-PAID',
        'panelorder000024' => 'ORD-FIX-PREVIOUS-REFUND',
    ];

    private readonly OrderPageStore $orderPageStore;

    public function __construct(private readonly App $kirby)
    {
        $this->orderPageStore = new OrderPageStore($kirby);
    }

    /** @return Generator<string, bool> Order number to whether it was created. */
    public function seed(): Generator
    {
        foreach ($this->fixtures() as $orderUuid => $seed) {
            $orderPageUuid = OrderData::pageUuid($orderUuid);
            $existing = $this->orderPageStore->order($orderPageUuid);

            if ($existing !== null) {
                $existingData = $this->orderPageStore->data($existing);
                $orderNumber = OrderData::string($existingData['orderNumber']);
                $checkoutAttempt = OrderData::map($existingData['checkoutAttempt']);
                $userUuid = $orderUuid === self::MEMBER_ORDER_UUID
                    ? OrderData::nullableString($existingData['userUuid'] ?? null)
                    : null;
                $guestReference = $userUuid === null ? 'fixture-' . $orderUuid : null;

                if (
                    $orderNumber !== self::ORDER_NUMBERS[$orderUuid]
                    || ($existingData['userUuid'] ?? null) !== $userUuid
                    || $checkoutAttempt['guestReference'] !== $guestReference
                ) {
                    throw new \LogicException('The deterministic fixture UUID is already owned by another Order.');
                }
            }

            // Multi-step scenarios may have stopped after their initial Page creation.
            // Resume only a recognized fixture so reruns repair that partial state without replacing unrelated Orders.
            $orderPage = $seed($existing);
            yield OrderData::string($this->orderPageStore->data($orderPage)['orderNumber']) => $existing === null;
        }
    }

    /** @return array<string, Closure(?OrderPage): OrderPage> */
    private function fixtures(): array
    {
        // Stable dates keep the catalogue ordering predictable; rerunning the command recreates fixtures removed by housekeeping.
        $createdAt = new DateTimeImmutable('2026-11-01T09:00:00Z');

        $fixtures = [
            'panelorder000001' => fn(?OrderPage $orderPage): OrderPage => $this->fixtureOrder(
                orderPage: $orderPage,
                orderUuid: 'panelorder000001',
                createdAt: $createdAt,
            ),
            'panelorder000002' => fn(?OrderPage $orderPage): OrderPage => $this->creationUncertain(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000002',
                    createdAt: $createdAt->modify('+1 day'),
                ),
            ),
            'panelorder000003' => fn(?OrderPage $orderPage): OrderPage => $this->creationFailed(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000003',
                    createdAt: $createdAt->modify('+2 days'),
                ),
            ),
            'panelorder000004' => fn(?OrderPage $orderPage): OrderPage => $this->open(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000004',
                    createdAt: $createdAt->modify('+3 days'),
                    initiatingLineItems: [$this->initiatingLineItem('Canvas tote', '24.00', requiresShipping: true)],
                ),
            ),
            'panelorder000005' => fn(?OrderPage $orderPage): OrderPage => $this->expired(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000005',
                    createdAt: $createdAt->modify('+4 days'),
                ),
            ),
            'panelorder000006' => fn(?OrderPage $orderPage): OrderPage => $this->withEmailOnlyCustomer(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000006',
                        createdAt: $createdAt->modify('+5 days'),
                        checkoutSource: CheckoutSource::Direct,
                        initiatingLineItems: [$this->initiatingLineItem('Digital guide', '18.00')],
                    ),
                    PaymentStatus::Paid,
                ),
            ),
            'panelorder000007' => fn(?OrderPage $orderPage): OrderPage => $this->withShipping(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000007',
                        createdAt: $createdAt->modify('+6 days'),
                        initiatingLineItems: [$this->initiatingLineItem(
                            name: 'Limited print',
                            price: '42.00',
                            requiresShipping: true,
                            priceSource: PriceSource::Stripe,
                        )],
                    ),
                    PaymentStatus::Paid,
                ),
                '7.50',
            ),
            'panelorder000008' => fn(?OrderPage $orderPage): OrderPage => $this->withRichDetails(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000008',
                        createdAt: $createdAt->modify('+7 days'),
                        initiatingLineItems: [
                            $this->initiatingLineItem(
                                name: 'Studio shirt',
                                price: '24.00',
                                quantity: 2,
                                requiresShipping: true,
                                options: [[
                                    'optionId' => 'size',
                                    'optionName' => 'Size',
                                    'valueId' => 'large',
                                    'valueName' => 'Large',
                                ]],
                            ),
                            $this->initiatingLineItem('Ceramic mug', '20.00', requiresShipping: true),
                        ],
                    ),
                    PaymentStatus::Paid,
                ),
            ),
            'panelorder000009' => fn(?OrderPage $orderPage): OrderPage => $this->ensureComplete(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000009',
                    createdAt: $createdAt->modify('+8 days'),
                ),
                PaymentStatus::Pending,
            ),
            'panelorder000010' => fn(?OrderPage $orderPage): OrderPage => $this->ensureComplete(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000010',
                    createdAt: $createdAt->modify('+9 days'),
                ),
                PaymentStatus::Failed,
            ),
            'panelorder000011' => fn(?OrderPage $orderPage): OrderPage => $this->ensureComplete(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000011',
                    createdAt: $createdAt->modify('+10 days'),
                    initiatingLineItems: [$this->initiatingLineItem('Complimentary download', '0.00')],
                ),
                PaymentStatus::NoPaymentRequired,
            ),
            'panelorder000012' => fn(?OrderPage $orderPage): OrderPage => $this->withRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000012',
                        createdAt: $createdAt->modify('+11 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Refund::STATUS_PENDING,
                '16.00',
            ),
            'panelorder000013' => fn(?OrderPage $orderPage): OrderPage => $this->withRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000013',
                        createdAt: $createdAt->modify('+12 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Refund::STATUS_SUCCEEDED,
                '16.00',
            ),
            'panelorder000014' => fn(?OrderPage $orderPage): OrderPage => $this->withFullRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000014',
                        createdAt: $createdAt->modify('+13 days'),
                    ),
                    PaymentStatus::Paid,
                ),
            ),
            'panelorder000015' => fn(?OrderPage $orderPage): OrderPage => $this->withRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000015',
                        createdAt: $createdAt->modify('+14 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Refund::STATUS_FAILED,
                '16.00',
            ),
            'panelorder000016' => fn(?OrderPage $orderPage): OrderPage => $this->withDispute(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000016',
                        createdAt: $createdAt->modify('+15 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Dispute::STATUS_NEEDS_RESPONSE,
            ),
            'panelorder000017' => fn(?OrderPage $orderPage): OrderPage => $this->withDispute(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000017',
                        createdAt: $createdAt->modify('+16 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Dispute::STATUS_UNDER_REVIEW,
            ),
            'panelorder000018' => fn(?OrderPage $orderPage): OrderPage => $this->withDispute(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000018',
                        createdAt: $createdAt->modify('+17 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Dispute::STATUS_LOST,
            ),
            'panelorder000019' => fn(?OrderPage $orderPage): OrderPage => $this->withDispute(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000019',
                        createdAt: $createdAt->modify('+18 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Dispute::STATUS_WON,
            ),
            'panelorder000020' => fn(?OrderPage $orderPage): OrderPage => $this->withMixedDisputes(
                $this->withRefund(
                    $this->ensureComplete(
                        $this->fixtureOrder(
                            orderPage: $orderPage,
                            orderUuid: 'panelorder000020',
                            createdAt: $createdAt->modify('+19 days'),
                        ),
                        PaymentStatus::Paid,
                    ),
                    Refund::STATUS_SUCCEEDED,
                    '16.00',
                ),
            ),
            'panelorder000021' => fn(?OrderPage $orderPage): OrderPage => $this->withRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000021',
                        createdAt: $createdAt->modify('+20 days'),
                    ),
                    PaymentStatus::Paid,
                ),
                Refund::STATUS_REQUIRES_ACTION,
                '16.00',
            ),
            // These orders give the previous period a higher paid total and matching refunds on the documented review date.
            'panelorder000023' => fn(?OrderPage $orderPage): OrderPage => $this->ensureComplete(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: 'panelorder000023',
                    createdAt: $createdAt->modify('-4 days'),
                    initiatingLineItems: [$this->initiatingLineItem('Studio print set', '300.00')],
                ),
                PaymentStatus::Paid,
            ),
            'panelorder000024' => fn(?OrderPage $orderPage): OrderPage => $this->withRefund(
                $this->ensureComplete(
                    $this->fixtureOrder(
                        orderPage: $orderPage,
                        orderUuid: 'panelorder000024',
                        createdAt: $createdAt->modify('-2 days'),
                        initiatingLineItems: [$this->initiatingLineItem('Ceramic dinnerware set', '280.00')],
                    ),
                    PaymentStatus::Paid,
                ),
                Refund::STATUS_SUCCEEDED,
                '64.00',
            ),
        ];
        $memberOrderPage = $this->orderPageStore->order(OrderData::pageUuid(self::MEMBER_ORDER_UUID));
        $memberUserUuid = $memberOrderPage === null
            ? $this->kirby->users()->first()?->uuid()->toString()
            : OrderData::nullableString($this->orderPageStore->data($memberOrderPage)['userUuid'] ?? null);

        // A member fixture is useful only when it can demonstrate a real Kirby account.
        // Once created, retain its original association rather than following user sort order.
        if ($memberOrderPage !== null || $memberUserUuid !== null) {
            $fixtures[self::MEMBER_ORDER_UUID] = fn(?OrderPage $orderPage): OrderPage => $this->ensureComplete(
                $this->fixtureOrder(
                    orderPage: $orderPage,
                    orderUuid: self::MEMBER_ORDER_UUID,
                    createdAt: $createdAt->modify('+21 days'),
                    userUuid: $memberUserUuid,
                ),
                PaymentStatus::Paid,
            );
        }

        return $fixtures;
    }

    /** @param list<InitiatingLineItemSnapshot>|null $initiatingLineItems */
    private function fixtureOrder(
        ?OrderPage $orderPage,
        string $orderUuid,
        DateTimeImmutable $createdAt,
        CheckoutSource $checkoutSource = CheckoutSource::Cart,
        ?array $initiatingLineItems = null,
        ?string $userUuid = null,
    ): OrderPage {
        return $orderPage ?? $this->createOrder(
            orderUuid: $orderUuid,
            createdAt: $createdAt,
            checkoutSource: $checkoutSource,
            initiatingLineItems: $initiatingLineItems,
            userUuid: $userUuid,
        );
    }

    /** @param list<InitiatingLineItemSnapshot>|null $initiatingLineItems */
    private function createOrder(
        string $orderUuid,
        DateTimeImmutable $createdAt,
        CheckoutSource $checkoutSource = CheckoutSource::Cart,
        ?array $initiatingLineItems = null,
        ?string $userUuid = null,
    ): OrderPage {
        $initiatingLineItems ??= [$this->initiatingLineItem('Everyday shirt', '32.00', options: [[
            'optionId' => 'colour',
            'optionName' => 'Colour',
            'valueId' => 'navy',
            'valueName' => 'Navy',
        ]])];
        $cartRevision = $checkoutSource === CheckoutSource::Cart ? 'revision-' . $orderUuid : null;
        $orderCreationContext = new OrderCreationContext(
            uuid: $orderUuid,
            orderNumber: self::ORDER_NUMBERS[$orderUuid],
            checkoutSource: $checkoutSource,
            cartRevision: $cartRevision,
            userUuid: $userUuid,
            languageCode: 'en',
            uiMode: UiMode::Hosted,
            currency: self::CURRENCY,
            lineItems: $initiatingLineItems,
        );

        return $this->orderPageStore->create(
            orderCreationContext: $orderCreationContext,
            checkoutAttempt: $this->checkoutAttempt($orderCreationContext, $createdAt),
            createdAt: $createdAt,
        );
    }

    /** @param list<array<string, string>> $options */
    private function initiatingLineItem(
        string $name,
        string $price,
        int $quantity = 1,
        bool $requiresShipping = false,
        PriceSource $priceSource = PriceSource::Kirby,
        array $options = [],
    ): InitiatingLineItemSnapshot {
        $slug = strtolower(str_replace(' ', '-', $name));
        $priceMoney = Money::of($price, self::CURRENCY);
        $subtotal = $priceMoney->multipliedBy($quantity);
        $stripeCurrencyRegistry = new StripeCurrencyRegistry();

        return InitiatingLineItemSnapshot::fromArray([
            'reference' => 'page://' . str_replace('-', '', $slug),
            'quantity' => $quantity,
            'variantId' => $options === [] ? null : $slug . '-variant',
            'name' => $name,
            'description' => 'Development fixture product for Order Panel review.',
            'images' => ['https://example.test/' . $slug . '.jpg'],
            'sku' => strtoupper(substr(str_replace('-', '', $slug), 0, 10)),
            'requiresShipping' => $requiresShipping,
            'options' => $options,
            'metadata' => [
                'fixture' => true,
            ],
            'priceSource' => $priceSource->value,
            'stripePriceId' => $priceSource === PriceSource::Stripe ? 'price_fixture_' . $slug : null,
            'stripeProductId' => $priceSource === PriceSource::Stripe ? 'prod_fixture_' . $slug : null,
            'taxCode' => $priceSource === PriceSource::Kirby ? 'txcd_fixture' : null,
            'currency' => self::CURRENCY,
            'price' => (string) $priceMoney->getAmount(),
            'subtotal' => (string) $subtotal->getAmount(),
            'providerAmounts' => [
                'price' => $stripeCurrencyRegistry->fromMoney($priceMoney)->minorAmount(),
                'subtotal' => $stripeCurrencyRegistry->fromMoney($subtotal)->minorAmount(),
            ],
        ]);
    }

    private function checkoutAttempt(OrderCreationContext $orderCreationContext, DateTimeImmutable $createdAt): CheckoutAttempt
    {
        $expiresAt = $createdAt->add(new DateInterval(CheckoutAttempt::SESSION_LIFETIME));
        $requestParameters = [
            'client_reference_id' => $orderCreationContext->pageUuid(),
            'currency' => strtolower($orderCreationContext->currency()),
            'expires_at' => $expiresAt->getTimestamp(),
            'mode' => Session::MODE_PAYMENT,
        ];

        if ($orderCreationContext->requiresShipping()) {
            $requestParameters['shipping_options'] = [[
                'shipping_rate' => $this->shippingRateId($orderCreationContext->uuid()),
            ]];
        }

        $sessionRequest = new SessionRequest($requestParameters);
        $sessionRequestContext = new SessionRequestContext(
            order: $orderCreationContext,
            locale: 'en',
            expiresAt: $expiresAt,
            initiatingUrl: 'https://kirby-stripe-checkout.ddev.site/products',
            successDestination: 'https://kirby-stripe-checkout.ddev.site/checkout-success',
            cancelDestination: 'https://kirby-stripe-checkout.ddev.site/cart',
            returnDestination: 'https://kirby-stripe-checkout.ddev.site/stripe-checkout/return',
        );
        $productRequests = array_map(
            static fn(InitiatingLineItemSnapshot $initiatingLineItemSnapshot): ProductRequest => new ProductRequest(
                $initiatingLineItemSnapshot->productReference(),
                $initiatingLineItemSnapshot->quantity(),
            ),
            $orderCreationContext->lineItems(),
        );
        $userUuid = $orderCreationContext->userUuid();
        $guestReference = $userUuid === null ? 'fixture-' . $orderCreationContext->uuid() : null;
        $attemptBinding = $orderCreationContext->checkoutSource() === CheckoutSource::Cart
            ? AttemptBinding::cart(
                cart: new CartSnapshot(
                    id: 'cart-' . $orderCreationContext->uuid(),
                    revision: $orderCreationContext->cartRevision() ?? throw new \LogicException('Fixture cart revision missing.'),
                    entries: array_map(
                        static fn(int $index, ProductRequest $productRequest): CartEntry => new CartEntry(
                            'item-' . $index,
                            $productRequest,
                        ),
                        array_keys($productRequests),
                        $productRequests,
                    ),
                    createdAt: $createdAt->getTimestamp(),
                    updatedAt: $createdAt->getTimestamp(),
                ),
                contextFingerprint: hash('sha256', 'fixture-context-' . $orderCreationContext->uuid()),
                userUuid: $userUuid,
                guestReference: $guestReference,
            )
            : AttemptBinding::direct(
                items: $productRequests,
                contextFingerprint: hash('sha256', 'fixture-context-' . $orderCreationContext->uuid()),
                userUuid: $userUuid,
                guestReference: $guestReference,
            );

        return new CheckoutAttempt(
            orderCreationContext: $orderCreationContext,
            sessionRequestContext: $sessionRequestContext,
            sessionRequest: $sessionRequest,
            attemptBinding: $attemptBinding,
            attemptToken: AttemptToken::forOrder(
                $orderCreationContext->uuid(),
                static fn(int $length): string => str_repeat('f', $length),
            ),
            guestReference: $guestReference,
            stripeApiVersion: '2026-09-30.endive',
            credentialMode: CredentialMode::Test,
            credentialFingerprint: hash('sha256', 'fixture-credential'),
            createdAt: $createdAt,
        );
    }

    private function creationUncertain(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), static function (array $data): array {
            $observedAt = OrderData::date($data['createdAt'])->modify('+2 minutes');
            $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
            $checkoutAttempt['providerFailure'] = [
                'type' => CheckoutSessionFailureType::Uncertain->value,
                'requestId' => 'req_fixture_uncertain',
                'providerCode' => null,
                'providerType' => 'api_connection_error',
                'retryable' => true,
                'occurredAt' => OrderData::timestamp($observedAt),
            ];

            return [
                ...$data,
                'checkoutAttempt' => $checkoutAttempt,
                'checkoutStatus' => CheckoutStatus::CreationUncertain->value,
                'creationUncertainAt' => OrderData::timestamp($observedAt),
            ];
        });
    }

    private function creationFailed(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), static function (array $data): array {
            $observedAt = OrderData::date($data['createdAt'])->modify('+2 minutes');
            $checkoutAttempt = OrderData::map($data['checkoutAttempt']);
            $checkoutAttempt['providerFailure'] = [
                'type' => CheckoutSessionFailureType::Rejected->value,
                'requestId' => 'req_fixture_failed',
                'providerCode' => 'parameter_invalid',
                'providerType' => 'invalid_request_error',
                'retryable' => false,
                'occurredAt' => OrderData::timestamp($observedAt),
            ];

            return [
                ...$data,
                'checkoutAttempt' => $checkoutAttempt,
                'checkoutStatus' => CheckoutStatus::CreationFailed->value,
                'creationFailedAt' => OrderData::timestamp($observedAt),
            ];
        });
    }

    private function open(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), fn(array $data): array => [
            ...$data,
            'checkoutStatus' => CheckoutStatus::Open->value,
            'stripeCheckoutSessionId' => $this->sessionId($orderPage),
            'stripeShippingRateIds' => $this->shippingRateIds($data),
            'checkoutOpenedAt' => OrderData::timestamp(OrderData::date($data['createdAt'])->modify('+2 minutes')),
        ]);
    }

    private function expired(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), fn(array $data): array => [
            ...$data,
            'checkoutStatus' => CheckoutStatus::Expired->value,
            'stripeCheckoutSessionId' => $this->sessionId($orderPage),
            'stripeShippingRateIds' => $this->shippingRateIds($data),
            'checkoutExpiredAt' => $data['checkoutExpiresAt'],
        ]);
    }

    private function complete(
        OrderPage $orderPage,
        PaymentStatus $paymentStatus,
    ): OrderPage {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), function (array $data) use ($orderPage, $paymentStatus): array {
            $completedAt = OrderData::date($data['createdAt'])->modify('+5 minutes');
            $subtotal = Money::of(OrderData::string($data['subtotal']), self::CURRENCY);
            $totalValue = $paymentStatus === PaymentStatus::NoPaymentRequired
                ? '0'
                : (string) $subtotal->getAmount();
            $facts = [
                ...$data,
                'checkoutStatus' => CheckoutStatus::Complete->value,
                'paymentStatus' => $paymentStatus->value,
                'stripeCheckoutSessionId' => $this->sessionId($orderPage),
                'stripeShippingRateIds' => $this->shippingRateIds($data),
                'checkoutCompletedAt' => OrderData::timestamp($completedAt),
                'discountTotal' => '0',
                'shippingTotal' => '0',
                'taxTotal' => '0',
                'total' => $totalValue,
                'customFields' => [],
                'discounts' => [],
                'lineItems' => $this->finalLineItems(
                    OrderData::list($data['initiatingLineItems']),
                    $paymentStatus === PaymentStatus::NoPaymentRequired,
                ),
                'customer' => $this->customer($orderPage->slug()),
                'billingAddress' => $this->address('Billing recipient'),
                ...$this->paymentFacts($orderPage->slug(), $paymentStatus, $totalValue, $completedAt),
            ];

            return $facts;
        });
    }

    private function ensureComplete(OrderPage $orderPage, PaymentStatus $paymentStatus): OrderPage
    {
        $data = $this->orderPageStore->data($orderPage);

        // Refresh the base payment projection without rebuilding the completed order or discarding later refund and dispute snapshots.
        if (
            $data['checkoutStatus'] === CheckoutStatus::Complete->value
            && $data['paymentStatus'] === $paymentStatus->value
        ) {
            return $this->orderPageStore->update($orderPage->uuid()->toString(), fn(array $data): array => [
                ...$data,
                ...$this->paymentFacts(
                    orderUuid: $orderPage->slug(),
                    paymentStatus: $paymentStatus,
                    total: OrderData::string($data['total']),
                    createdAt: OrderData::date($data['checkoutCompletedAt']),
                ),
            ]);
        }

        return $this->complete($orderPage, $paymentStatus);
    }

    private function withEmailOnlyCustomer(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), static function (array $data) use ($orderPage): array {
            $data['customer'] = [
                'email' => 'fixture+' . $orderPage->slug() . '@example.test',
                'individualName' => null,
                'businessName' => null,
                'phone' => null,
                'taxIds' => [],
            ];
            unset($data['billingAddress']);

            return $data;
        });
    }

    private function withShipping(OrderPage $orderPage, string $shippingTotal): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), function (array $data) use ($orderPage, $shippingTotal): array {
            $subtotal = Money::of(OrderData::string($data['subtotal']), self::CURRENCY);
            $total = $subtotal->plus(Money::of($shippingTotal, self::CURRENCY));
            $totalValue = (string) $total->getAmount();
            $payment = $this->payment(
                orderUuid: $orderPage->slug(),
                paymentStatus: PaymentStatus::Paid,
                total: $totalValue,
                createdAt: OrderData::date($data['checkoutCompletedAt']),
            );

            return [
                ...$data,
                'shippingTotal' => $shippingTotal,
                'total' => $totalValue,
                'stripeShippingRateId' => $this->shippingRateId($orderPage->slug()),
                'shippingAddress' => $this->address('Shipping recipient'),
                'shipping' => $this->shipping($shippingTotal, $orderPage->slug()),
                'payment' => $payment->toArray(),
            ];
        });
    }

    private function withRichDetails(OrderPage $orderPage): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), function (array $data) use ($orderPage): array {
            $completedAt = OrderData::date($data['createdAt'])->modify('+5 minutes');
            $lastEventAt = $completedAt->modify('+15 minutes');
            $discount = $this->discount();
            $total = '80.76';

            return [
                ...$data,
                'checkoutStatus' => CheckoutStatus::Complete->value,
                'paymentStatus' => PaymentStatus::Paid->value,
                'stripeCheckoutSessionId' => $this->sessionId($orderPage),
                'stripeCustomerId' => 'cus_fixture_rich',
                'stripePaymentIntentId' => 'pi_fixture_' . $orderPage->slug(),
                'stripeChargeId' => 'ch_fixture_' . $orderPage->slug(),
                'stripeShippingRateIds' => $this->shippingRateIds($data),
                'stripeShippingRateId' => $this->shippingRateId($orderPage->slug()),
                'checkoutCompletedAt' => OrderData::timestamp($completedAt),
                'paidAt' => OrderData::timestamp($completedAt),
                'lastEventAt' => OrderData::timestamp($lastEventAt),
                'discountTotal' => '5.00',
                'shippingTotal' => '7.50',
                'taxTotal' => '10.26',
                'total' => $total,
                'customFields' => [
                    [
                        'key' => 'giftmessage',
                        'type' => CustomFieldType::Text->value,
                        'label' => 'Gift message',
                        'required' => false,
                        'configured' => true,
                        'answered' => true,
                        'value' => 'Happy birthday!',
                    ],
                    [
                        'key' => 'deliveryslot',
                        'type' => CustomFieldType::Dropdown->value,
                        'label' => 'Delivery slot',
                        'required' => true,
                        'configured' => true,
                        'answered' => true,
                        'value' => 'morning',
                    ],
                ],
                'consent' => [
                    'termsOfService' => 'accepted',
                    'promotions' => 'opt_in',
                ],
                'discounts' => [$discount],
                'lineItems' => $this->richFinalLineItems(OrderData::list($data['initiatingLineItems']), $discount),
                'customer' => [
                    'email' => 'purchasing@example.test',
                    'individualName' => 'Alex Morgan',
                    'businessName' => 'Fixture Studio Ltd',
                    'phone' => '+351 210 000 008',
                    'taxIds' => [[
                        'type' => 'eu_vat',
                        'value' => 'PT500000008',
                    ]],
                ],
                'billingAddress' => $this->address('Fixture Studio Ltd'),
                'shippingAddress' => $this->address('Alex Morgan'),
                'payment' => $this->payment(
                    orderUuid: $orderPage->slug(),
                    paymentStatus: PaymentStatus::Paid,
                    total: $total,
                    createdAt: $completedAt,
                )->toArray(),
                'shipping' => $this->shipping('7.50', $orderPage->slug()),
                'tax' => [
                    'automaticTaxEnabled' => true,
                    'calculationStatus' => 'complete',
                    'provider' => 'stripe',
                    'currency' => self::CURRENCY,
                    'amount' => '10.26',
                    'providerAmount' => 1026,
                    'breakdown' => [[
                        'target' => 'order',
                        'targetId' => null,
                        'amount' => '10.26',
                        'providerAmount' => 1026,
                        'currency' => self::CURRENCY,
                        'taxableAmount' => '70.50',
                        'providerTaxableAmount' => 7050,
                        'rateId' => 'txr_fixture_standard',
                        'inclusive' => false,
                        'percentage' => '14.5532',
                        'effectivePercentage' => '14.5532',
                        'jurisdiction' => 'Portugal',
                        'jurisdictionLevel' => 'country',
                        'country' => 'PT',
                        'state' => null,
                        'taxType' => 'vat',
                        'rateType' => 'percentage',
                        'displayName' => 'VAT',
                        'taxabilityReason' => 'standard_rated',
                    ]],
                ],
                'events' => [
                    [
                        'id' => 'evt_fixture_processed_' . $orderPage->slug(),
                        'type' => Event::CHECKOUT_SESSION_COMPLETED,
                        'createdAt' => $completedAt->getTimestamp(),
                        'resourceId' => $this->sessionId($orderPage),
                        'status' => 'processed',
                        'attempts' => 1,
                        'lastAttemptAt' => OrderData::timestamp($completedAt->modify('+1 minute')),
                        'errorCode' => null,
                    ],
                    [
                        'id' => 'evt_fixture_failed_' . $orderPage->slug(),
                        'type' => Event::CHECKOUT_SESSION_ASYNC_PAYMENT_SUCCEEDED,
                        'createdAt' => $completedAt->modify('+10 minutes')->getTimestamp(),
                        'resourceId' => $this->sessionId($orderPage),
                        'status' => 'failed',
                        'attempts' => 2,
                        'lastAttemptAt' => OrderData::timestamp($lastEventAt),
                        'errorCode' => CheckoutErrorCode::RECONCILIATION_CONFLICT,
                    ],
                ],
            ];
        });
    }

    private function withRefund(OrderPage $orderPage, string $refundStatus, string $amount): OrderPage
    {
        return $this->withRefunds($orderPage, [
            $this->refund($orderPage, 'primary', $refundStatus, $amount),
        ]);
    }

    private function withFullRefund(OrderPage $orderPage): OrderPage
    {
        return $this->withRefunds($orderPage, [
            $this->refund($orderPage, 'first', Refund::STATUS_SUCCEEDED, '12.00'),
            $this->refund($orderPage, 'second', Refund::STATUS_SUCCEEDED, '20.00'),
        ]);
    }

    /** @param list<RefundSnapshot> $refunds */
    private function withRefunds(OrderPage $orderPage, array $refunds): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), static function (array $data) use ($refunds): array {
            $observedAt = OrderData::date($data['checkoutCompletedAt'])->modify('+1 hour');
            $payment = Payment::fromArray(OrderData::map($data['payment']));
            $paymentIntentId = $payment->stripePaymentIntentId() ?? throw new \LogicException('Fixture payment intent missing.');
            $paymentAmount = $payment->amount() ?? throw new \LogicException('Fixture payment amount missing.');
            $collection = RefundCollection::fromSnapshots($refunds, $paymentIntentId, $paymentAmount)->observed(null, $observedAt);
            $refundedTotal = $collection->refundedTotal();

            return [
                ...$data,
                'refundStatus' => $collection->refundStatus()->value,
                'refundHasActive' => $collection->refundHasActive(),
                'refundRequiresAction' => $collection->refundRequiresAction(),
                'refundHasFailed' => $collection->refundHasFailed(),
                'refundedTotal' => $refundedTotal->isZero() ? '0' : (string) $refundedTotal->getAmount(),
                'refundUpdatedAt' => OrderData::timestamp($observedAt),
                'refunds' => $collection->toArray(),
            ];
        });
    }

    private function refund(OrderPage $orderPage, string $suffix, string $refundStatus, string $amount): RefundSnapshot
    {
        $data = $this->orderPageStore->data($orderPage);
        $createdAt = OrderData::date($data['checkoutCompletedAt']);
        $paymentIntentId = OrderData::string($data['stripePaymentIntentId']);

        return RefundSnapshot::fromStripe([
            'id' => 're_fixture_' . $suffix . '_' . $orderPage->slug(),
            'object' => Refund::OBJECT_NAME,
            'amount' => Money::of($amount, self::CURRENCY)->getMinorAmount()->toInt(),
            'currency' => strtolower(self::CURRENCY),
            'payment_intent' => $paymentIntentId,
            'charge' => $data['stripeChargeId'],
            'created' => $createdAt->modify('+30 minutes')->getTimestamp(),
            'status' => $refundStatus,
            'reason' => Refund::REASON_REQUESTED_BY_CUSTOMER,
            // Stripe documents additional failure reasons that stripe-php does not expose as constants.
            // https://docs.stripe.com/api/refunds/object#refund_object-failure_reason
            'failure_reason' => $refundStatus === Refund::STATUS_FAILED ? 'declined' : null,
            'pending_reason' => $refundStatus === Refund::STATUS_PENDING
                ? Refund::PENDING_REASON_PROCESSING
                : null,
        ], $paymentIntentId);
    }

    private function withDispute(OrderPage $orderPage, string $disputeStatus): OrderPage
    {
        return $this->withDisputes($orderPage, [
            $this->dispute($orderPage, 'primary', $disputeStatus),
        ]);
    }

    private function withMixedDisputes(OrderPage $orderPage): OrderPage
    {
        return $this->withDisputes($orderPage, [
            $this->dispute($orderPage, 'lost', Dispute::STATUS_LOST),
            $this->dispute($orderPage, 'won', Dispute::STATUS_WON),
        ]);
    }

    /** @param list<DisputeSnapshot> $disputes */
    private function withDisputes(OrderPage $orderPage, array $disputes): OrderPage
    {
        return $this->orderPageStore->update($orderPage->uuid()->toString(), static function (array $data) use ($disputes): array {
            $observedAt = OrderData::date($data['checkoutCompletedAt'])->modify('+2 hours');
            $payment = Payment::fromArray(OrderData::map($data['payment']));
            $paymentIntentId = $payment->stripePaymentIntentId() ?? throw new \LogicException('Fixture payment intent missing.');
            $paymentAmount = $payment->amount() ?? throw new \LogicException('Fixture payment amount missing.');
            $collection = DisputeCollection::fromSnapshots($disputes, $paymentIntentId, $paymentAmount)->observed(null, $observedAt);

            return [
                ...$data,
                'disputeStatus' => $collection->disputeStatus()->value,
                'disputeRequiresResponse' => $collection->disputeRequiresResponse(),
                'disputeHasLost' => $collection->disputeHasLost(),
                'disputeUpdatedAt' => OrderData::timestamp($observedAt),
                'disputes' => $collection->toArray(),
            ];
        });
    }

    private function dispute(OrderPage $orderPage, string $suffix, string $disputeStatus): DisputeSnapshot
    {
        $data = $this->orderPageStore->data($orderPage);
        $observedAt = OrderData::date($data['checkoutCompletedAt'])->modify('+2 hours');
        $paymentIntentId = OrderData::string($data['stripePaymentIntentId']);

        $balanceTransactions = in_array($disputeStatus, [Dispute::STATUS_LOST, Dispute::STATUS_WON], true)
            ? [[
                'id' => 'txn_fixture_' . $suffix . '_' . $orderPage->slug(),
                'object' => BalanceTransaction::OBJECT_NAME,
                'currency' => strtolower(self::CURRENCY),
                'amount' => $disputeStatus === Dispute::STATUS_WON ? 1600 : -1600,
                'fee' => 0,
                'net' => $disputeStatus === Dispute::STATUS_WON ? 1600 : -1600,
                'created' => $observedAt->getTimestamp(),
            ]]
            : [];

        return DisputeSnapshot::fromStripe([
            'id' => 'dp_fixture_' . $suffix . '_' . $orderPage->slug(),
            'object' => Dispute::OBJECT_NAME,
            'amount' => 1600,
            'currency' => strtolower(self::CURRENCY),
            'payment_intent' => $paymentIntentId,
            'charge' => $data['stripeChargeId'],
            'created' => $observedAt->getTimestamp(),
            'status' => $disputeStatus,
            'reason' => 'fraudulent',
            'evidence_details' => [
                'due_by' => $disputeStatus === Dispute::STATUS_NEEDS_RESPONSE
                    ? $observedAt->modify('+7 days')->getTimestamp()
                    : null,
                'has_evidence' => $disputeStatus !== Dispute::STATUS_NEEDS_RESPONSE,
                'past_due' => false,
                'submission_count' => $disputeStatus === Dispute::STATUS_NEEDS_RESPONSE ? 0 : 1,
            ],
            'balance_transactions' => $balanceTransactions,
        ], $paymentIntentId);
    }

    /**
     * @param list<mixed> $initiatingLineItems
     * @return list<array<string, mixed>>
     */
    private function finalLineItems(array $initiatingLineItems, bool $isFree): array
    {
        $finalLineItems = [];

        foreach ($initiatingLineItems as $index => $value) {
            $initiatingLineItem = OrderData::map($value);
            $finalLineItems[] = [
                'stripeLineItemId' => 'li_fixture_' . $index,
                'initiatingIndex' => $index,
                'stripePriceId' => $initiatingLineItem['stripePriceId'] ?? 'price_fixture_' . $index,
                'stripeProductId' => $initiatingLineItem['stripeProductId'] ?? 'prod_fixture_' . $index,
                'quantity' => $initiatingLineItem['quantity'],
                'description' => $initiatingLineItem['description'],
                'currency' => self::CURRENCY,
                'price' => $initiatingLineItem['price'],
                'subtotal' => $initiatingLineItem['subtotal'],
                'discount' => '0',
                'tax' => '0',
                'total' => $isFree ? '0' : $initiatingLineItem['subtotal'],
                'discounts' => [],
            ];
        }

        return $finalLineItems;
    }

    /**
     * @param list<mixed> $initiatingLineItems
     * @param array<string, mixed> $discount
     * @return list<array<string, mixed>>
     */
    private function richFinalLineItems(array $initiatingLineItems, array $discount): array
    {
        $finalLineItems = [];
        // Explicit provider allocations keep the fixture's line totals, discount, tax, shipping and 80.76 order total correlated.
        $totals = [
            [
                'discount' => '5.00',
                'tax' => '7.74',
                'total' => '50.74',
                'discounts' => [$discount],
            ],
            [
                'discount' => '0',
                'tax' => '2.52',
                'total' => '22.52',
                'discounts' => [],
            ],
        ];

        foreach ($initiatingLineItems as $index => $value) {
            $initiatingLineItem = OrderData::map($value);
            $lineTotal = $totals[$index];
            $finalLineItems[] = [
                'stripeLineItemId' => 'li_fixture_rich_' . $index,
                'initiatingIndex' => $index,
                'stripePriceId' => 'price_fixture_rich_' . $index,
                'stripeProductId' => 'prod_fixture_rich_' . $index,
                'quantity' => $initiatingLineItem['quantity'],
                'description' => $initiatingLineItem['description'],
                'currency' => self::CURRENCY,
                'price' => $initiatingLineItem['price'],
                'subtotal' => $initiatingLineItem['subtotal'],
                ...$lineTotal,
            ];
        }

        return $finalLineItems;
    }

    /** @return array<string, mixed> */
    private function paymentFacts(
        string $orderUuid,
        PaymentStatus $paymentStatus,
        string $total,
        DateTimeImmutable $createdAt,
    ): array {
        $facts = [];

        if ($paymentStatus !== PaymentStatus::NoPaymentRequired) {
            $payment = $this->payment($orderUuid, $paymentStatus, $total, $createdAt);
            $facts = [
                'stripePaymentIntentId' => $payment->stripePaymentIntentId(),
                'stripeChargeId' => $payment->stripeChargeId(),
                'payment' => $payment->toArray(),
            ];
        }

        if (in_array($paymentStatus, [PaymentStatus::Paid, PaymentStatus::NoPaymentRequired], true)) {
            $facts['paidAt'] = OrderData::timestamp($createdAt);
        }

        if ($paymentStatus === PaymentStatus::Failed) {
            $facts['paymentFailedAt'] = OrderData::timestamp($createdAt);
        }

        return $facts;
    }

    private function payment(
        string $orderUuid,
        PaymentStatus $paymentStatus,
        string $total,
        DateTimeImmutable $createdAt,
    ): Payment {
        $paid = $paymentStatus === PaymentStatus::Paid;
        $failed = $paymentStatus === PaymentStatus::Failed;
        $amount = Money::of($total, self::CURRENCY);

        return Payment::fromSnapshot(new PaymentSnapshot(
            amount: $amount,
            amountReceived: $paid ? $amount : Money::zero(self::CURRENCY),
            stripePaymentIntentId: 'pi_fixture_' . $orderUuid,
            stripeChargeId: $paid || $failed ? 'ch_fixture_' . $orderUuid : null,
            stripePaymentMethodId: 'pm_fixture_' . $orderUuid,
            paymentIntentStatus: match ($paymentStatus) {
                PaymentStatus::Paid => PaymentIntent::STATUS_SUCCEEDED,
                PaymentStatus::Pending => PaymentIntent::STATUS_PROCESSING,
                PaymentStatus::Failed => PaymentIntent::STATUS_REQUIRES_PAYMENT_METHOD,
                default => null,
            },
            chargeStatus: $paid ? Charge::STATUS_SUCCEEDED : ($failed ? Charge::STATUS_FAILED : null),
            methodType: $paymentStatus === PaymentStatus::Pending ? 'sepa_debit' : 'card',
            createdAt: $createdAt->getTimestamp(),
            chargeCreatedAt: $paid || $failed ? $createdAt->getTimestamp() : null,
            chargePaid: $paid || $failed ? $paid : null,
            chargeCaptured: $paid || $failed ? $paid : null,
            amountCaptured: $paid ? $amount : ($failed ? Money::zero(self::CURRENCY) : null),
            failureCode: $failed ? 'card_declined' : null,
            failureMessage: $failed ? 'The card was declined.' : null,
        ), $paymentStatus, self::CURRENCY);
    }

    /** @return array<string, mixed> */
    private function customer(string $orderUuid): array
    {
        return [
            'email' => 'fixture+' . $orderUuid . '@example.test',
            'individualName' => 'Fixture Customer',
            'businessName' => null,
            'phone' => null,
            'taxIds' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function address(string $name): array
    {
        return [
            'name' => $name,
            'line1' => '8 Fixture Avenue',
            'line2' => 'Floor 2',
            'postalCode' => '1000-008',
            'city' => 'Lisbon',
            'state' => 'Lisbon',
            'country' => 'PT',
        ];
    }

    /** @return array<string, mixed> */
    private function shipping(string $total, string $orderUuid): array
    {
        $providerTotal = Money::of($total, self::CURRENCY)->getMinorAmount()->toInt();

        return [
            'optionKey' => 'standard',
            'quoteFingerprint' => hash('sha256', 'fixture-shipping-' . $orderUuid),
            'label' => 'Standard delivery',
            'currency' => self::CURRENCY,
            'subtotal' => $total,
            'providerSubtotal' => $providerTotal,
            'tax' => '0.00',
            'providerTax' => 0,
            'total' => $total,
            'providerTotal' => $providerTotal,
            'deliveryEstimate' => [
                'minimum' => 2,
                'maximum' => 4,
                'unit' => 'business_day',
            ],
            'taxBehavior' => ShippingRate::TAX_BEHAVIOR_EXCLUSIVE,
            'taxCode' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function discount(): array
    {
        return [
            'discountId' => 'di_fixture_welcome',
            'couponId' => 'coupon_fixture_welcome',
            'promotionCodeId' => 'promo_fixture_welcome',
            'couponName' => 'Welcome offer',
            'promotionCode' => 'WELCOME5',
            'amount' => '5.00',
            'currency' => self::CURRENCY,
            'providerAmount' => 500,
            'percentOff' => null,
            'appliesToProducts' => [],
            'firstTimeTransaction' => true,
            'minimumAmount' => null,
            'minimumAmountCurrency' => null,
            'providerMinimumAmount' => null,
        ];
    }

    private function sessionId(OrderPage $orderPage): string
    {
        return 'cs_test_fixture_' . $orderPage->slug();
    }

    /**
     * @param array<string, mixed> $data
     * @return list<string>
     */
    private function shippingRateIds(array $data): array
    {
        foreach (OrderData::list($data['initiatingLineItems']) as $initiatingLineItem) {
            if (OrderData::map($initiatingLineItem)['requiresShipping'] === true) {
                return [$this->shippingRateId(OrderData::string($data['uuid']))];
            }
        }

        return [];
    }

    private function shippingRateId(string $orderUuid): string
    {
        return 'shr_fixture_' . $orderUuid;
    }
}
