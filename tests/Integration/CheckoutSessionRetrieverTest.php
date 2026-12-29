<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutErrorCode;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutSessionException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\CredentialMode;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
use ProgrammatorDev\StripeCheckout\Order\Internal\CheckoutSessionAssociation;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderData;
use ProgrammatorDev\StripeCheckout\Order\OrderCreationContext;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionObservation;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\StripeApiCheckoutSessionGateway;
use ProgrammatorDev\StripeCheckout\Stripe\StripeApiClientFactory;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\OrderFixture;
use RuntimeException;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

final class CheckoutSessionRetrieverTest extends KirbyTestCase
{
    /** @var list<array<string, mixed>> */
    private array $requests = [];

    public function testReadsOpaqueLinePriceAndProductIdentitiesFromTheSdk(): void
    {
        $lineItemId = 'line.reference-' . str_repeat('l', 3000);
        $priceId = 'price.reference-' . str_repeat('p', 3000);
        $productId = 'product.reference-' . str_repeat('r', 3000);
        $line = $this->line(0);
        $line['id'] = $lineItemId;
        $price = $line['price'];
        $this->assertIsArray($price);
        $price['id'] = $priceId;
        $price['product'] = $productId;
        $line['price'] = $price;
        $this->responses([$this->session(), $this->page([$line, $this->line(1)])]);

        $checkoutSessionObservation = $this->read();
        $lineItem = $checkoutSessionObservation->lineItems()[0];
        $this->assertSame($lineItemId, $lineItem->stripeLineItemId());
        $this->assertSame($priceId, $lineItem->toArray()['stripePriceId']);
        $this->assertSame($productId, $lineItem->toArray()['stripeProductId']);
    }

    public function testReadsAllPagesAndRestoresInitiatingOrderWithoutPresentationOrStorefrontReads(): void
    {
        $session = $this->session();
        $session['customer_details'] = [
            'email' => 'buyer@example.test',
            'address' => null,
            'individual_name' => 'Buyer',
            'tax_ids' => [],
        ];
        $session['custom_fields'] = [[
            'key' => 'deliverynote',
            'type' => 'text',
            'label' => [
                'type' => 'custom',
                'custom' => 'Delivery note',
            ],
            'optional' => true,
            'text' => ['value' => 'Leave by the door'],
        ]];
        $session['line_items'] = [
            'data' => [],
            'has_more' => true,
        ];
        $this->responses([
            $session,
            $this->page([$this->line(1)], true),
            $this->page([$this->line(0)], false),
        ]);

        $checkoutSessionObservation = $this->read();

        $this->assertSame('complete', $checkoutSessionObservation->status());
        $this->assertSame('unpaid', $checkoutSessionObservation->paymentStatus());
        $this->assertSame('64.00', (string) $checkoutSessionObservation->subtotal()->getAmount());
        $this->assertSame('64.00', (string) $checkoutSessionObservation->total()->getAmount());
        $this->assertSame(['li_0', 'li_1'], array_map(static fn($line): string => $line->stripeLineItemId(), $checkoutSessionObservation->lineItems()));
        $this->assertSame([0, 1], array_map(static fn($line): int => $line->initiatingIndex(), $checkoutSessionObservation->lineItems()));
        $this->assertSame('16.00', (string) $checkoutSessionObservation->lineItems()[0]->price()->getAmount());
        $this->assertSame('buyer@example.test', $checkoutSessionObservation->snapshot()->customer()?->toArray()['email']);
        $this->assertSame('Leave by the door', $checkoutSessionObservation->snapshot()->customFields()[0]->toArray()['value']);
        $this->assertSame('multibanco', $checkoutSessionObservation->payment()->methodType());
        $this->assertNull($checkoutSessionObservation->payment()->stripeChargeId());
        $this->assertCount(3, $this->requests);
        $this->assertSame('li_1', $this->requests[2]['starting_after']);
        $this->assertSame(100, $this->requests[1]['limit']);
    }

    public function testGatewayKeepsLightweightReadsSeparateFromCompleteReconciliationReads(): void
    {
        $session = $this->session();
        $session['payment_intent'] = 'pi_current';
        $this->responses([$session]);
        $gateway = new StripeApiCheckoutSessionGateway(
            (new StripeApiClientFactory())->create(new StripeConfiguration('sk_test_retrieval', null, null)),
        );

        $sessionRecord = $gateway->retrieve('cs_current');

        $this->assertSame('cs_current', $sessionRecord->id);
        $this->assertCount(1, $this->requests);
        $this->assertSame([], $this->requests[0]);

        $this->responses([
            $this->session(),
            $this->page([$this->line(0)], true),
            $this->page([$this->line(1)]),
        ]);

        $reconciliationRecord = $gateway->retrieveForReconciliation('cs_current');

        $this->assertSame('cs_current', $reconciliationRecord->session->id);
        $this->assertSame(['li_0', 'li_1'], array_column($reconciliationRecord->lineItems, 'id'));
        $this->assertSame('pi_current', $reconciliationRecord->paymentSource['id'] ?? null);
        $this->assertSame([
            'payment_intent.latest_charge',
            'payment_intent.payment_method',
            'shipping_cost.shipping_rate',
            'shipping_cost.taxes',
            'total_details.breakdown',
        ], $this->requests[0]['expand']);
        $this->assertCount(3, $this->requests);
    }

    public function testPreservesAutomaticAsyncCaptureFactsWithoutInventingACompletedCapture(): void
    {
        $session = $this->session();
        $payment = $this->payment();
        $session['payment_status'] = 'paid';
        $payment['status'] = 'succeeded';
        $payment['amount_received'] = 6400;
        $payment['capture_method'] = 'automatic_async';
        $payment['next_action'] = null;
        $payment['payment_method'] = [
            'id' => 'pm_card',
            'object' => 'payment_method',
            'type' => 'card',
            'card' => ['fingerprint' => 'EXCLUDED_CARD'],
        ];
        $payment['latest_charge'] = [
            'id' => 'ch_current',
            'object' => 'charge',
            'amount' => 6400,
            'amount_captured' => 0,
            'captured' => false,
            'created' => 1001,
            'currency' => 'eur',
            'livemode' => false,
            'paid' => true,
            'payment_intent' => 'pi_current',
            'payment_method' => 'pm_card',
            'payment_method_details' => [
                'type' => 'card',
                'card' => ['last4' => 'EXCLUDED_CARD'],
            ],
            'status' => 'succeeded',
        ];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $paymentSnapshot = $this->read()->payment();

        $this->assertSame('card', $paymentSnapshot->methodType());
        $this->assertSame('ch_current', $paymentSnapshot->stripeChargeId());
        $this->assertSame('64.00', (string) $paymentSnapshot->amountReceived()?->getAmount());
        $this->assertFalse($paymentSnapshot->chargeCaptured());
        $this->assertSame('0.00', (string) $paymentSnapshot->amountCaptured()?->getAmount());
        $this->assertNull($paymentSnapshot->nextAction());

        $payment['latest_charge']['payment_intent'] = 'pi_other';
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read();
    }

    public function testKeepsTheCurrentPaymentMethodWhenTheLatestChargeBelongsToAPreviousAttempt(): void
    {
        $session = $this->session();
        $session['status'] = 'open';
        $payment = $this->payment();
        $payment['status'] = 'requires_confirmation';
        $payment['next_action'] = null;
        $payment['payment_method'] = [
            'id' => 'pm_next',
            'object' => 'payment_method',
            'type' => 'mb_way',
        ];
        $payment['latest_charge'] = [
            'id' => 'ch_previous',
            'object' => 'charge',
            'amount' => 6400,
            'amount_captured' => 0,
            'captured' => false,
            'created' => 1001,
            'currency' => 'eur',
            'livemode' => false,
            'paid' => false,
            'payment_intent' => 'pi_current',
            'payment_method' => 'pm_previous',
            'payment_method_details' => ['type' => 'card'],
            'status' => 'failed',
            'failure_code' => 'card_declined',
            'failure_message' => 'The card was declined.',
        ];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $paymentSnapshot = $this->read()->payment();

        $this->assertSame('pm_next', $paymentSnapshot->stripePaymentMethodId());
        $this->assertSame('mb_way', $paymentSnapshot->methodType());
        $this->assertSame('requires_confirmation', $paymentSnapshot->paymentIntentStatus());
        $this->assertSame('ch_previous', $paymentSnapshot->stripeChargeId());
        $this->assertSame('failed', $paymentSnapshot->chargeStatus());
        $this->assertFalse($paymentSnapshot->chargePaid());
        $this->assertSame('The card was declined.', $paymentSnapshot->failureMessage());

        $payment['payment_method'] = null;
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $paymentSnapshot = $this->read()->payment();

        $this->assertSame('pm_previous', $paymentSnapshot->stripePaymentMethodId());
        $this->assertSame('card', $paymentSnapshot->methodType());
    }

    public function testPreservesTheProviderPaymentFailureDescription(): void
    {
        $session = $this->session();
        $payment = $this->payment();
        $payment['status'] = 'requires_payment_method';
        $payment['next_action'] = null;
        $payment['last_payment_error'] = [
            'code' => 'card_declined',
            'message' => 'Your card was declined.',
        ];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $paymentSnapshot = $this->read()->payment();

        $this->assertSame('card_declined', $paymentSnapshot->failureCode());
        $this->assertSame('Your card was declined.', $paymentSnapshot->failureMessage());
    }

    public function testKeepsPaymentIntentFailureDetailsFromOneAttempt(): void
    {
        $session = $this->session();
        $payment = $this->payment();
        $payment['status'] = 'requires_payment_method';
        $payment['next_action'] = null;
        $payment['last_payment_error'] = [
            'message' => 'The current payment method could not be used.',
        ];
        $payment['latest_charge'] = [
            'id' => 'ch_previous',
            'object' => 'charge',
            'amount' => 6400,
            'amount_captured' => 0,
            'captured' => false,
            'created' => 1001,
            'currency' => 'eur',
            'livemode' => false,
            'paid' => false,
            'payment_intent' => 'pi_current',
            'payment_method' => 'pm_previous',
            'payment_method_details' => ['type' => 'card'],
            'status' => 'failed',
            'failure_code' => 'card_declined',
            'failure_message' => 'The previous card was declined.',
        ];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $paymentSnapshot = $this->read()->payment();

        $this->assertNull($paymentSnapshot->failureCode());
        $this->assertSame('The current payment method could not be used.', $paymentSnapshot->failureMessage());
    }

    #[DataProvider('descriptions')]
    public function testPreservesReturnedDescriptionsWithoutIdentifierConstraints(string $description): void
    {
        $line = $this->line(0);
        $line['description'] = $description;
        $this->responses([$this->session(), $this->page([$line, $this->line(1)])]);

        $this->assertSame($description, $this->read()->lineItems()[0]->description());
    }

    /** @return iterable<string, array{string}> */
    public static function descriptions(): iterable
    {
        yield 'multiline text with surrounding whitespace' => ["  First line\nSecond line  "];
        yield 'text longer than the identifier boundary' => [str_repeat('x', 2049)];
    }

    public function testReadsArchivedStripePricesInEmbeddedModeUsingFrozenEvidence(): void
    {
        $lines = [];

        for ($index = 0; $index < 2; $index++) {
            $line = OrderFixture::lineItemData();
            $line['requiresShipping'] = false;
            $line['priceSource'] = 'stripe';
            $line['stripePriceId'] = 'price_' . $index;
            $line['stripeProductId'] = 'prod_archived';
            $lines[] = InitiatingLineItemSnapshot::fromArray($line);
        }

        $orderCreationContext = new OrderCreationContext(
            uuid: 'Abc123def456GHI7',
            orderNumber: 'ORD-ABC123DEF456GHI7',
            checkoutSource: $this->order()->checkoutSource(),
            cartRevision: 'revision',
            userUuid: null,
            languageCode: 'en',
            uiMode: UiMode::Embedded,
            currency: 'EUR',
            lineItems: $lines,
        );
        $session = $this->session();
        $session['ui_mode'] = 'embedded_page';
        $parameters = $this->sessionRequest()->parameters();
        $parameters['line_items'] = [
            [
                'quantity' => 2,
                'metadata' => $this->metadata(0),
                'price' => 'price_0',
            ],
            [
                'quantity' => 2,
                'metadata' => $this->metadata(1),
                'price' => 'price_1',
            ],
        ];
        $sessionRequest = new SessionRequest($parameters);
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $checkoutSessionObservation = $this->read(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest);

        $this->assertSame('price_0', $checkoutSessionObservation->lineItems()[0]->stripePriceId());
        $this->assertSame('prod_archived', $checkoutSessionObservation->lineItems()[0]->stripeProductId());
        $this->assertSame('16.00', (string) $checkoutSessionObservation->lineItems()[0]->price()->getAmount());

        $wrongLine = $this->line(0);
        $wrongLine['price'] = array_replace(OrderData::map($wrongLine['price']), ['id' => 'price_unrelated']);
        $this->responses([$session, $this->page([$wrongLine, $this->line(1)])]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read(orderCreationContext: $orderCreationContext, sessionRequest: $sessionRequest);
    }

    public function testUsesReturnedDiscountAndTaxAllocationsWithoutChangingTheFrozenPrice(): void
    {
        $discount = [
            'amount' => 200,
            'discount' => [
                'id' => 'di_sale',
                'source' => ['coupon' => ['id' => 'coupon_sale']],
            ],
        ];
        $tax = [
            'amount' => 100,
            'taxable_amount' => 3000,
            'rate' => [
                'id' => 'txr_one',
                'inclusive' => false,
            ],
        ];
        $line = $this->line(0);
        $line['amount_discount'] = 200;
        $line['amount_tax'] = 100;
        $line['amount_total'] = 3100;
        $line['discounts'] = [$discount];
        $line['taxes'] = [$tax];
        $session = $this->session();
        $session['amount_total'] = 6300;
        $session['payment_intent'] = array_replace($this->payment(), ['amount' => 6300]);
        $session['total_details'] = [
            'amount_discount' => 200,
            'amount_shipping' => 0,
            'amount_tax' => 100,
            'breakdown' => [
                'discounts' => [$discount],
                'taxes' => [$tax],
            ],
        ];
        $this->responses([$session, $this->page([$line, $this->line(1)])]);

        $checkoutSessionObservation = $this->read();
        $lineItem = $checkoutSessionObservation->lineItems()[0];

        $this->assertSame('16.00', (string) $lineItem->price()->getAmount());
        $this->assertSame('31.00', (string) $lineItem->total()->getAmount());
        $this->assertSame('2.00', (string) $lineItem->discount()->getAmount());
        $this->assertSame('1.00', (string) $lineItem->tax()->getAmount());
        $this->assertSame('di_sale', $lineItem->discounts()[0]->toArray()['discountId']);
        $this->assertSame('2.00', $checkoutSessionObservation->snapshot()->discountTotal());
        $this->assertSame('1.00', $checkoutSessionObservation->snapshot()->taxTotal());
        $this->assertSame('63.00', (string) $checkoutSessionObservation->total()->getAmount());
    }

    public function testCorrelatesSelectedShippingAgainstSavedRateAndQuoteEvidence(): void
    {
        $metadata = $this->metadata() + [
            PluginMetadata::SHIPPING_OPTION_KEY => 'standard',
            PluginMetadata::SHIPPING_QUOTE_KEY => str_repeat('a', 64),
        ];
        $parameters = $this->sessionRequest()->parameters();
        $parameters['shipping_options'] = [['shipping_rate_data' => [
            'metadata' => $metadata,
            'fixed_amount' => [
                'amount' => 500,
                'currency' => 'eur',
            ],
        ]]];
        $parameters['shipping_address_collection'] = ['allowed_countries' => ['PT']];
        $sessionRequest = new SessionRequest($parameters);
        $savedAssociation = new CheckoutSessionAssociation('cs_current', ['shr_standard'], $sessionRequest);
        $session = $this->session();
        $session['amount_total'] = 7015;
        $session['payment_intent'] = array_replace($this->payment(), ['amount' => 7015]);
        $session['total_details'] = [
            'amount_discount' => 0,
            'amount_shipping' => 500,
            'amount_tax' => 115,
            'breakdown' => [
                'discounts' => [],
                'taxes' => [[
                    'amount' => 115,
                    'taxable_amount' => 500,
                    'rate' => [
                        'id' => 'txr_portugal',
                        'inclusive' => false,
                        'percentage' => 23,
                    ],
                ]],
            ],
        ];
        $session['shipping_options'] = [['shipping_rate' => 'shr_standard']];
        $session['collected_information'] = ['shipping_details' => [
            'name' => 'Buyer',
            'address' => [
                'country' => 'PT',
                'line1' => 'Rua Um, 1',
                'city' => 'Porto',
                'postal_code' => '4000-001',
            ],
        ]];
        $session['shipping_cost'] = [
            'amount_subtotal' => 500,
            'amount_tax' => 115,
            'amount_total' => 615,
            'taxes' => [[
                'amount' => 115,
                'taxable_amount' => 500,
                'rate' => [
                    'id' => 'txr_portugal',
                    'inclusive' => false,
                    'percentage' => 23,
                ],
            ]],
            'shipping_rate' => [
                'id' => 'shr_standard',
                'object' => 'shipping_rate',
                'type' => 'fixed_amount',
                'metadata' => $metadata,
                'display_name' => 'Standard delivery',
                'fixed_amount' => [
                    'currency' => 'eur',
                    'amount' => 500,
                    'currency_options' => null,
                ],
                'tax_behavior' => 'exclusive',
            ],
        ];
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $checkoutSessionObservation = $this->read(savedAssociation: $savedAssociation, sessionRequest: $sessionRequest);

        $this->assertSame('shr_standard', $checkoutSessionObservation->snapshot()->stripeShippingRateId());
        $this->assertSame('6.15', $checkoutSessionObservation->snapshot()->shippingTotal());
        $this->assertSame('70.15', (string) $checkoutSessionObservation->total()->getAmount());
        $expansions = $this->requests[0]['expand'];
        $this->assertIsArray($expansions);
        $this->assertContains('shipping_cost.taxes', $expansions);
        $taxBreakdown = $checkoutSessionObservation->snapshot()->tax()?->toArray()['breakdown'];
        $this->assertIsArray($taxBreakdown);
        $this->assertSame(['order', 'shipping'], array_column($taxBreakdown, 'target'));
        $shippingAllocation = $taxBreakdown[1];
        $this->assertIsArray($shippingAllocation);
        $this->assertSame('shr_standard', $shippingAllocation['targetId']);
        $this->assertSame('txr_portugal', $shippingAllocation['rateId']);
        $this->assertSame('1.15', $shippingAllocation['amount']);

        $session['shipping_cost']['shipping_rate']['metadata'][PluginMetadata::SHIPPING_QUOTE_KEY] = str_repeat('b', 64);
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read(savedAssociation: $savedAssociation, sessionRequest: $sessionRequest);
    }

    public function testRejectsACompletedShippingCheckoutWithoutTheSelectedRate(): void
    {
        $parameters = $this->sessionRequest()->parameters();
        $parameters['shipping_options'] = [['shipping_rate_data' => ['fixed_amount' => [
            'amount' => 0,
            'currency' => 'eur',
        ]]]];
        $session = $this->session();
        $session['shipping_options'] = [['shipping_rate' => 'shr_free']];
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read(sessionRequest: new SessionRequest($parameters));
    }

    public function testPreservesGenericPaymentActionsWithIndependentSdkReadProjections(): void
    {
        $actionType = 'future_action';
        $action = [
            'type' => $actionType,
            $actionType => [
                'provider_detail' => [
                    'new_field' => 'NEW_VALUE',
                    'fraction' => 0.75,
                ],
            ],
        ];
        $session = $this->session();
        $payment = $this->payment();
        $payment['next_action'] = $action + ['unrelated' => ['client_secret' => 'EXCLUDED_SECRET']];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $checkoutSessionObservation = $this->read();
        $paymentAction = $checkoutSessionObservation->payment()->nextAction();
        $this->assertNotNull($paymentAction);
        $firstProjection = $paymentAction->toPaymentIntent();
        $firstProjection['next_action'] = null;
        $details = $paymentAction->details();
        $details['mutated'] = true;

        $this->assertSame($actionType, $paymentAction->type());
        $this->assertSame($actionType, $checkoutSessionObservation->payment()->nextActionType());
        $this->assertEquals($action, $paymentAction->toArray());
        $this->assertEquals($action, $paymentAction->toPaymentIntent()->next_action?->toArray());
        $this->assertEquals($action[$actionType], $paymentAction->details()->toArray());
        $this->assertNull($paymentAction->toPaymentIntent()->id ?? null);
        $this->assertStringNotContainsString('EXCLUDED', json_encode($paymentAction->toArray(), JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('next_action', $checkoutSessionObservation->snapshot()->toArray());
        $this->assertStringNotContainsString($paymentAction->type(), json_encode($checkoutSessionObservation->snapshot()->toArray(), JSON_THROW_ON_ERROR));
    }

    public function testExposesTransientAuthenticationActionWithoutAddingItToTheCanonicalSnapshot(): void
    {
        $actionType = 'use_stripe_sdk';
        $session = $this->session();
        $payment = $this->payment();
        $payment['payment_method'] = array_replace(OrderData::map($payment['payment_method']), ['type' => 'future_method']);
        $payment['next_action'] = [
            'type' => $actionType,
            $actionType => ['client_secret' => 'EXCLUDED_SECRET'],
        ];
        $session['payment_intent'] = $payment;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $checkoutSessionObservation = $this->read();
        $paymentSnapshot = $checkoutSessionObservation->payment();

        $this->assertSame('future_method', $paymentSnapshot->methodType());
        $this->assertSame($actionType, $paymentSnapshot->nextActionType());
        $this->assertSame('EXCLUDED_SECRET', $paymentSnapshot->nextAction()?->details()['client_secret']);
        $this->assertStringNotContainsString('EXCLUDED_SECRET', json_encode($checkoutSessionObservation->snapshot()->toArray(), JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('next_action', $checkoutSessionObservation->snapshot()->toArray());
    }

    public function testReadsNoCostAndExpiredSessionsWithoutInventingPaymentObjects(): void
    {
        $session = $this->session();
        $session['payment_intent'] = null;
        $session['payment_status'] = 'no_payment_required';
        $session['amount_total'] = 0;
        $session['amount_subtotal'] = 0;
        $lines = [$this->line(0), $this->line(1)];

        foreach ($lines as &$line) {
            $line['price'] = array_replace(OrderData::map($line['price']), ['unit_amount' => 0]);
            $line['amount_total'] = 0;
            $line['amount_subtotal'] = 0;
        }

        unset($line);
        $this->responses([$session, $this->page($lines)]);
        $freeLine = OrderFixture::lineItemData();
        $freeLine['price'] = '0';
        $freeLine['subtotal'] = '0';
        $freeLine['providerAmounts'] = [
            'price' => 0,
            'subtotal' => 0,
        ];
        $freeLine['requiresShipping'] = false;
        $orderCreationContext = OrderFixture::context([InitiatingLineItemSnapshot::fromArray($freeLine), InitiatingLineItemSnapshot::fromArray($freeLine)]);
        $checkoutSessionObservation = $this->read(orderCreationContext: $orderCreationContext);

        $this->assertTrue($checkoutSessionObservation->total()->isZero());
        $this->assertNull($checkoutSessionObservation->payment()->stripePaymentIntentId());
        $this->assertNull($checkoutSessionObservation->payment()->amount());
        $this->assertNull($checkoutSessionObservation->payment()->methodType());

        $session = $this->session();
        $session['status'] = 'expired';
        $session['payment_intent'] = null;
        $this->responses([$session, $this->page([$this->line(0), $this->line(1)])]);

        $checkoutSessionObservation = $this->read();

        $this->assertSame('expired', $checkoutSessionObservation->status());
        $this->assertNull($checkoutSessionObservation->payment()->amount());
    }

    #[DataProvider('contradictions')]
    public function testRejectsContradictoryOrIncompleteProviderFacts(string $target, string $key, mixed $value): void
    {
        $session = $this->session();
        $lines = [$this->line(0), $this->line(1)];

        if ($target === 'session') {
            $session[$key] = $value;
        } elseif ($target === 'payment') {
            $payment = $this->payment();
            $payment[$key] = $value;
            $session['payment_intent'] = $payment;
        } else {
            $lines[0][$key] = $value;
        }

        $this->responses([$session, $this->page($lines)]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read();
    }

    /** @return iterable<string, array{string, string, mixed}> */
    public static function contradictions(): iterable
    {
        yield 'different Session' => ['session', 'id', 'cs_other'];
        yield 'foreign owner' => ['session', 'metadata', []];
        yield 'different order reference' => ['session', 'client_reference_id', 'page://other'];
        yield 'wrong mode' => ['session', 'livemode', true];
        yield 'different currency' => ['session', 'currency', 'usd'];
        yield 'incomplete total' => ['session', 'amount_total', null];
        yield 'uncorrelated line' => ['line', 'metadata', []];
        yield 'changed quantity' => ['line', 'quantity', 1];
        yield 'wrong subtotal' => ['line', 'amount_subtotal', 1];
        yield 'incomplete allocation' => ['line', 'amount_tax', null];
        yield 'description is not text' => ['line', 'description', 123];
        yield 'foreign PaymentIntent' => ['payment', 'metadata', []];
        yield 'wrong PaymentIntent amount' => ['payment', 'amount', 1];
        yield 'unexpanded PaymentIntent' => ['session', 'payment_intent', 'pi_current'];
        yield 'missing completed payment' => ['session', 'payment_intent', null];
        yield 'missing action discriminator' => ['payment', 'next_action', ['future_action' => []]];
        yield 'missing active action branch' => ['payment', 'next_action', ['type' => 'future_action']];
        yield 'action branch is a list' => ['payment', 'next_action', [
            'type' => 'future_action',
            'future_action' => ['not an object'],
        ]];
    }

    public function testRejectsRepeatedAndTruncatedPaginationInsteadOfReturningACompletePrefix(): void
    {
        $this->responses([$this->session(), $this->page([$this->line(0)], true), $this->page([$this->line(0)])]);

        try {
            $this->read();
            $this->fail('A repeated line must not be accepted as another page.');
        } catch (CheckoutSessionException $error) {
            $this->assertSame(CheckoutErrorCode::SESSION_INCOMPATIBLE, $error->errorCode());
        }

        $this->responses([$this->session(), $this->page([], true)]);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_INCOMPATIBLE);
        $this->read();
    }

    public function testReturnsNoObservationWhenALaterProviderReadFails(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(3))->method('request')->willReturnOnConsecutiveCalls(
            [json_encode($this->session(), JSON_THROW_ON_ERROR), 200, []],
            [json_encode($this->page([$this->line(0)], true), JSON_THROW_ON_ERROR), 200, []],
            $this->throwException(new RuntimeException('EXCLUDED PROVIDER MESSAGE')),
        );
        ApiRequestor::setHttpClient($client);
        $this->expectException(CheckoutSessionException::class);
        $this->expectExceptionMessage(CheckoutErrorCode::SESSION_UNAVAILABLE);
        $this->read();
    }

    private function read(
        ?OrderCreationContext $orderCreationContext = null,
        ?CheckoutSessionAssociation $savedAssociation = null,
        ?SessionRequest $sessionRequest = null,
    ): CheckoutSessionObservation {
        $gateway = new StripeApiCheckoutSessionGateway((new StripeApiClientFactory())->create(new StripeConfiguration('sk_test_retrieval', null, null)));

        return (new CheckoutSessionRetriever($gateway))->retrieve(
            sessionId: 'cs_current',
            orderCreationContext: $orderCreationContext ?? $this->order(),
            sessionRequest: $sessionRequest ?? $this->sessionRequest(),
            credentialMode: CredentialMode::Test,
            savedAssociation: $savedAssociation,
        );
    }

    private function order(): OrderCreationContext
    {
        $line = OrderFixture::lineItemData();
        $line['requiresShipping'] = false;

        return OrderFixture::context([InitiatingLineItemSnapshot::fromArray($line), InitiatingLineItemSnapshot::fromArray($line)]);
    }

    private function sessionRequest(): SessionRequest
    {
        return new SessionRequest([
            'mode' => 'payment',
            'expires_at' => 87400,
            'integration_identifier' => 'kirby_stripe_checkout_abcdefgh',
            'metadata' => $this->metadata(),
            'payment_intent_data' => ['metadata' => $this->metadata()],
            'line_items' => [
                [
                    'quantity' => 2,
                    'metadata' => $this->metadata(0),
                ],
                [
                    'quantity' => 2,
                    'metadata' => $this->metadata(1),
                ],
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private function session(): array
    {
        return [
            'id' => 'cs_current',
            'object' => 'checkout.session',
            'created' => 1000,
            'expires_at' => 87400,
            'currency' => 'eur',
            'mode' => 'payment',
            'ui_mode' => 'hosted_page',
            'status' => 'complete',
            'payment_status' => 'unpaid',
            'livemode' => false,
            'client_reference_id' => 'page://Abc123def456GHI7',
            'integration_identifier' => 'kirby_stripe_checkout_abcdefgh',
            'metadata' => $this->metadata(),
            'amount_subtotal' => 6400,
            'amount_total' => 6400,
            'automatic_tax' => [
                'enabled' => false,
                'status' => null,
            ],
            'total_details' => [
                'amount_discount' => 0,
                'amount_shipping' => 0,
                'amount_tax' => 0,
                'breakdown' => ['discounts' => []],
            ],
            'shipping_options' => [],
            'payment_intent' => $this->payment(),
            'invoice' => 'in_current',
        ];
    }

    /** @return array<string, mixed> */
    private function payment(): array
    {
        return [
            'id' => 'pi_current',
            'object' => 'payment_intent',
            'created' => 1000,
            'livemode' => false,
            'metadata' => $this->metadata(),
            'currency' => 'eur',
            'amount' => 6400,
            'amount_received' => 0,
            'capture_method' => 'automatic',
            'status' => 'requires_action',
            'client_secret' => 'EXCLUDED_SECRET',
            'payment_method_types' => ['card', 'multibanco'],
            'payment_method' => [
                'id' => 'pm_current',
                'object' => 'payment_method',
                'type' => 'multibanco',
            ],
            'latest_charge' => null,
            'next_action' => [
                'type' => 'multibanco_display_details',
                'multibanco_display_details' => [
                    'entity' => '12345',
                    'reference' => '123456789',
                    'expires_at' => 90000,
                    'hosted_voucher_url' => 'https://payments.stripe.com/test/voucher',
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function line(int $index): array
    {
        return [
            'id' => 'li_' . $index,
            'object' => 'item',
            'metadata' => $this->metadata($index),
            'quantity' => 2,
            'currency' => 'eur',
            'description' => 'Archived product name',
            'amount_subtotal' => 3200,
            'amount_discount' => 0,
            'amount_tax' => 0,
            'amount_total' => 3200,
            'price' => [
                'id' => 'price_' . $index,
                'object' => 'price',
                'active' => false,
                'currency' => 'eur',
                'unit_amount' => 1600,
                'product' => 'prod_archived',
                'billing_scheme' => 'per_unit',
                'type' => 'one_time',
            ],
            'discounts' => [],
            'taxes' => [],
        ];
    }

    /** @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private function page(array $lines, bool $hasMore = false): array
    {
        return [
            'object' => 'list',
            'data' => $lines,
            'has_more' => $hasMore,
            'url' => '/v1/checkout/sessions/cs_current/line_items',
        ];
    }

    /** @return array<string, string> */
    private function metadata(?int $index = null): array
    {
        $metadata = [
            PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
            PluginMetadata::ORDER_KEY => 'page://Abc123def456GHI7',
        ];

        if ($index !== null) {
            $metadata[PluginMetadata::LINE_KEY] = 'line_' . $index;
        }

        return $metadata;
    }

    /** @param list<array<string, mixed>> $responses */
    private function responses(array $responses): void
    {
        $requests = &$this->requests;
        $requests = [];
        $client = $this->createMock(ClientInterface::class);
        $client->method('request')->willReturnCallback(static function (...$arguments) use (&$responses, &$requests): array {
            $requests[] = OrderData::map($arguments[3]);
            $response = array_shift($responses) ?? throw new RuntimeException('Unexpected provider call.');

            return [json_encode($response, JSON_THROW_ON_ERROR), 200, []];
        });
        ApiRequestor::setHttpClient($client);
    }
}
