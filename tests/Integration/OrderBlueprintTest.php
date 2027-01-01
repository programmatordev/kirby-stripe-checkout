<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Blueprint\Blueprint;
use Kirby\Blueprint\PageBlueprint;
use Kirby\Cms\Page;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPagePanel;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;

final class OrderBlueprintTest extends KirbyTestCase
{
    public function testBundledFieldsAreReservedAndReadOnly(): void
    {
        $blueprint = $this->blueprint();
        $this->assertSame(
            ['stripeCheckoutOrderSync', 'stripeCheckoutOrderRetryLifecycleDelivery', 'stripeCheckoutOrderOpenInStripe', 'stripeCheckoutOrderDelete'],
            $blueprint->buttons(),
        );

        // Kirby turns a duplicate placement into an error field with a new name.
        $declaredFields = self::members(Blueprint::load('pages/' . OrderSchema::ORDER_PAGE_TEMPLATE));
        $fieldNames = array_keys($blueprint->fields());
        $this->assertEqualsCanonicalizing(array_keys($declaredFields), $fieldNames);

        foreach ($fieldNames as $name) {
            $this->assertTrue(is_string($name) && OrderSchema::isReserved($name), "Unexpected Order field: $name");
        }

        $this->assertTrue($blueprint->field('uuid')['disabled'] ?? false);
        $this->assertSame('text', $blueprint->field('orderViewFormattedUpdatedAt')['type'] ?? null);
    }

    public function testProjectFieldsExtendExistingTabsWithoutReplacingBundledFields(): void
    {
        $this->environment->workspace()->writePageBlueprint('stripe-checkout-order', [
            'extends' => 'programmatordev/stripe-checkout/pages/order',
            'fields' => [
                'packingNote' => ['type' => 'text'],
                'accountingCode' => ['type' => 'text'],
            ],
            'tabs' => [
                'overview' => ['columns' => ['details' => ['fields' => ['packingNote']]]],
                'payment' => ['fields' => ['accountingCode']],
                'technical' => ['fields' => ['externalId' => ['type' => 'text']]],
            ],
        ]);

        $blueprint = $this->blueprint();
        $overview = self::tabFields($blueprint, 'overview');
        $payment = self::tabFields($blueprint, 'payment');
        $technical = self::tabFields($blueprint, 'technical');

        $this->assertSame('structure', $overview['orderViewOrderItems']['type'] ?? null);
        $this->assertSame('text', $overview['packingNote']['type'] ?? null);
        $this->assertSame('text', $payment['orderViewPaymentMethod']['type'] ?? null);
        $this->assertSame('text', $payment['accountingCode']['type'] ?? null);
        $this->assertSame('text', $technical['stripeCheckoutSessionId']['type'] ?? null);
        $this->assertSame('text', $technical['externalId']['type'] ?? null);
    }

    public function testPresentsOneOperatorItemCollectionWithoutReplacingCanonicalSnapshots(): void
    {
        $blueprint = $this->blueprint();
        $fields = self::tabFields($blueprint, 'overview');
        $orderItems = $fields[OrderPagePanel::handle('orderItems')];
        $this->assertSame('structure', $orderItems['type'] ?? null);
        $this->assertTrue($orderItems['disabled'] ?? false);
        $fields = self::members($orderItems);
        $this->assertEqualsCanonicalizing([
            'name',
            'description',
            'optionSummary',
            'sku',
            'quantity',
            'requiresShipping',
            'currency',
            'price',
            'subtotal',
            'discount',
            'tax',
            'total',
        ], array_keys($fields));
        $this->assertSame('tags', $fields['optionSummary']['type'] ?? null);
        $this->assertFalse($fields['name']['disabled'] ?? false);

        $technicalFields = self::tabFields($blueprint, 'technical');
        $this->assertSame('structure', $technicalFields['lineItems']['type'] ?? null);
        $this->assertSame('structure', $technicalFields['initiatingLineItems']['type'] ?? null);
    }

    public function testPaymentTabSeparatesOperatorFactsFromCanonicalSnapshots(): void
    {
        $blueprint = $this->blueprint();
        $paymentFields = self::tabFields($blueprint, 'payment');

        $financialStatuses = $paymentFields[OrderPagePanel::handle('financialStatusReports')];
        $this->assertSame('stripe-checkout-order-status', $financialStatuses['type'] ?? null);
        $this->assertSame('page.panel.financialStatusReports', $financialStatuses['reports'] ?? null);
        $this->assertSame(
            ['paymentStatus' => 'no_payment_required'],
            $paymentFields[OrderPagePanel::handle('paymentNotRequiredInfo')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'unpaid'],
            $paymentFields[OrderPagePanel::handle('paymentUnavailableInfo')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'paid'],
            $paymentFields[OrderPagePanel::handle('paymentPaidAt')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'failed'],
            $paymentFields[OrderPagePanel::handle('paymentFailedAt')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'failed'],
            $paymentFields[OrderPagePanel::handle('paymentFailureMessage')]['when'] ?? null,
        );
        $this->assertArrayNotHasKey('payment', $paymentFields);

        $refundSummaries = $paymentFields[OrderPagePanel::handle('refundSummaries')];
        $this->assertSame('structure', $refundSummaries['type'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['amount', 'status', 'reason', 'createdAt', 'updatedAt'],
            array_keys(self::members($refundSummaries)),
        );
        $this->assertSame(
            [OrderPagePanel::handle('hasRefunds') => true],
            $refundSummaries['when'] ?? null,
        );
        $this->assertArrayNotHasKey('refunds', $paymentFields);

        $disputeSummaries = $paymentFields[OrderPagePanel::handle('disputeSummaries')];
        $this->assertSame('structure', $disputeSummaries['type'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['amount', 'status', 'reason', 'evidenceDueBy', 'createdAt', 'updatedAt'],
            array_keys(self::members($disputeSummaries)),
        );
        $this->assertSame(
            [OrderPagePanel::handle('hasDisputes') => true],
            $disputeSummaries['when'] ?? null,
        );
        $this->assertArrayNotHasKey('disputes', $paymentFields);

        $technicalFields = self::tabFields($blueprint, 'technical');
        $this->assertSame('object', $technicalFields['payment']['type'] ?? null);
        $this->assertSame('structure', $technicalFields['refunds']['type'] ?? null);
        $this->assertSame('structure', $technicalFields['disputes']['type'] ?? null);
    }

    public function testIncompleteCheckoutFactsUseNativeStateAwarePresentation(): void
    {
        $blueprint = $this->blueprint();
        $fields = self::tabFields($blueprint, 'overview');
        $stateInfoFields = [
            'checkoutCreatingInfo' => [
                'checkoutStatus' => 'creating',
                'theme' => 'info',
            ],
            'checkoutCreationUncertainInfo' => [
                'checkoutStatus' => 'creation_uncertain',
                'theme' => 'warning',
            ],
            'checkoutCreationFailedInfo' => [
                'checkoutStatus' => 'creation_failed',
                'theme' => 'negative',
            ],
            'checkoutOpenInfo' => [
                'checkoutStatus' => 'open',
                'theme' => 'info',
            ],
            'checkoutExpiredInfo' => [
                'checkoutStatus' => 'expired',
                'theme' => 'warning',
            ],
        ];

        foreach ($stateInfoFields as $name => $expected) {
            $stateInfo = $fields[OrderPagePanel::handle($name)];
            $this->assertSame('info', $stateInfo['type'] ?? null);
            $this->assertSame($expected['theme'], $stateInfo['theme'] ?? null);
            $this->assertSame(
                ['checkoutStatus' => $expected['checkoutStatus']],
                $stateInfo['when'] ?? null,
            );
        }

        $attentionInfoFields = [
            'refundRequiresActionInfo' => [
                'when' => ['refundRequiresAction' => true],
                'theme' => 'warning',
            ],
            'refundFailureInfo' => [
                'when' => ['refundHasFailed' => true],
                'theme' => 'negative',
            ],
            'disputeResponseInfo' => [
                'when' => ['disputeRequiresResponse' => true],
                'theme' => 'negative',
            ],
        ];

        foreach ($attentionInfoFields as $name => $expected) {
            $attentionInfo = $fields[OrderPagePanel::handle($name)];
            $this->assertSame('info', $attentionInfo['type'] ?? null);
            $this->assertSame($expected['theme'], $attentionInfo['theme'] ?? null);
            $this->assertSame($expected['when'], $attentionInfo['when'] ?? null);
        }

        $this->assertSame(
            ['checkoutStatus' => 'complete'],
            $fields[OrderPagePanel::handle('formattedCheckoutCompletedAt')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'paid'],
            $fields[OrderPagePanel::handle('formattedPaidAt')]['when'] ?? null,
        );
        $this->assertSame(
            ['paymentStatus' => 'failed'],
            $fields[OrderPagePanel::handle('formattedPaymentFailedAt')]['when'] ?? null,
        );
    }

    public function testOverviewExposesConditionalFinancialAndFulfillmentFacts(): void
    {
        $blueprint = $this->blueprint();
        $fields = self::tabFields($blueprint, 'overview');

        $completeCondition = ['checkoutStatus' => 'complete'];

        $statuses = $fields[OrderPagePanel::handle('statusReports')];
        $this->assertSame('stripe-checkout-order-status', $statuses['type'] ?? null);
        $this->assertSame('page.panel.statusReports', $statuses['reports'] ?? null);

        foreach (['formattedSubtotal', 'formattedDiscountTotal', 'formattedShippingTotal', 'formattedTaxTotal'] as $name) {
            $amount = $fields[OrderPagePanel::handle($name)];
            $this->assertSame($completeCondition, $amount['when'] ?? null);
        }

        $total = $fields[OrderPagePanel::handle('formattedTotal')];
        $this->assertSame($completeCondition, $total['when'] ?? null);
        $refundedTotal = $fields[OrderPagePanel::handle('formattedRefundedTotal')];
        $this->assertSame([
            'checkoutStatus' => 'complete',
            OrderPagePanel::handle('hasRefundedAmount') => true,
        ], $refundedTotal['when'] ?? null);

        $hasDiscounts = [OrderPagePanel::handle('hasDiscounts') => true];
        $this->assertSame(
            $hasDiscounts,
            $fields[OrderPagePanel::handle('discountsHeadline')]['when'] ?? null,
        );
        $orderDiscounts = $fields[OrderPagePanel::handle('orderDiscounts')];
        $this->assertSame($hasDiscounts, $orderDiscounts['when'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['couponName', 'promotionCode', 'amount', 'percentOff'],
            array_keys(self::members($orderDiscounts)),
        );

        $checkoutCustomFields = $fields[OrderPagePanel::handle('checkoutCustomFields')];
        $this->assertSame('structure', $checkoutCustomFields['type'] ?? null);
        $this->assertEqualsCanonicalizing(
            ['label', 'value'],
            array_keys(self::members($checkoutCustomFields)),
        );
        $this->assertSame(
            [OrderPagePanel::handle('hasCheckoutCustomFields') => true],
            $checkoutCustomFields['when'] ?? null,
        );

        $customerSummary = $fields[OrderPagePanel::handle('customerSummary')];
        $customerSummaryFields = self::members($customerSummary);
        $this->assertSame('object', $customerSummary['type'] ?? null);
        $this->assertSame('email', $customerSummaryFields['email']['type'] ?? null);
        $this->assertSame('tel', $customerSummaryFields['phone']['type'] ?? null);
        $this->assertTrue($customerSummary['disabled'] ?? false);
        $customerAccount = $fields[OrderPagePanel::handle('customerAccount')];
        $this->assertSame('userpicker', $customerAccount['type'] ?? null);
        $this->assertSame(1, $customerAccount['max'] ?? null);
        $this->assertSame(
            [OrderPagePanel::handle('hasCustomerAccount') => true],
            $customerAccount['when'] ?? null,
        );

        $billingAddress = $fields[OrderPagePanel::handle('billingAddressSummary')];
        $billingAddressFields = self::members($billingAddress);
        $this->assertSame('object', $billingAddress['type'] ?? null);
        $this->assertArrayHasKey('country', $billingAddressFields);
        $this->assertArrayHasKey('postalCode', $billingAddressFields);
        $this->assertTrue($billingAddress['disabled'] ?? false);

        $billingTaxIdType = $fields[OrderPagePanel::handle('billingTaxIdType')];
        $billingTaxId = $fields[OrderPagePanel::handle('billingTaxId')];
        $this->assertSame('text', $billingTaxIdType['type'] ?? null);
        $this->assertSame('text', $billingTaxId['type'] ?? null);
        $this->assertTrue($billingTaxIdType['disabled'] ?? false);
        $this->assertTrue($billingTaxId['disabled'] ?? false);

        $deliveryCondition = [
            'checkoutStatus' => 'complete',
            OrderPagePanel::handle('requiresShipping') => true,
        ];

        foreach (['shippingMethod', 'deliveryEstimate', 'shippingAddressSummary'] as $name) {
            $this->assertSame(
                $deliveryCondition,
                $fields[OrderPagePanel::handle($name)]['when'] ?? null,
            );
        }

        $notRequired = $fields[OrderPagePanel::handle('shippingNotRequiredInfo')];
        $this->assertSame('info', $notRequired['type'] ?? null);
        $this->assertSame([
            'checkoutStatus' => 'complete',
            OrderPagePanel::handle('requiresShipping') => false,
        ], $notRequired['when'] ?? null);
        $this->assertArrayHasKey(OrderPagePanel::handle('formattedCreatedAt'), $fields);
    }

    public function testKeepsDetailedInitiatingShippingAndTaxFactsInTechnicalDetails(): void
    {
        $blueprint = $this->blueprint();
        $technicalFields = self::tabFields($blueprint, 'technical');
        $initiatingLineItems = $technicalFields['initiatingLineItems'];
        $initiatingFields = self::members($initiatingLineItems);
        $this->assertEqualsCanonicalizing([
            'reference',
            'name',
            'description',
            'quantity',
            'images',
            'metadata',
            'selectedOptions',
            'sku',
            'variantId',
            'requiresShipping',
            'priceSource',
            'stripePriceId',
            'stripeProductId',
            'taxCode',
            'currency',
            'price',
            'providerPrice',
            'subtotal',
            'providerSubtotal',
        ], array_keys($initiatingFields));
        $options = $initiatingFields['selectedOptions'];
        $optionFields = self::members($options);
        $this->assertEqualsCanonicalizing(['optionId', 'optionName', 'valueId', 'valueName'], array_keys($optionFields));

        $shipping = $technicalFields['shipping'];
        $shippingFields = self::members($shipping);
        $this->assertArrayHasKey('deliveryEstimateMinimum', $shippingFields);
        $this->assertArrayHasKey('deliveryEstimateMaximum', $shippingFields);
        $this->assertArrayHasKey('deliveryEstimateUnit', $shippingFields);
        $this->assertArrayHasKey('providerSubtotal', $shippingFields);
        $tax = $technicalFields['tax'];
        $taxFields = self::members($tax);
        $this->assertArrayNotHasKey('breakdown', $taxFields);
        $technicalBreakdown = $technicalFields[OrderPagePanel::handle('taxBreakdown')];
        $technicalBreakdownFields = self::members($technicalBreakdown);
        $this->assertArrayHasKey('providerAmount', $technicalBreakdownFields);
        $this->assertArrayHasKey('providerTaxableAmount', $technicalBreakdownFields);
        $this->assertArrayHasKey('rateId', $technicalBreakdownFields);

        foreach (['initiatingUrl', 'successUrl', 'cancelUrl', 'returnUrl'] as $name) {
            $url = $technicalFields[OrderPagePanel::handle('checkoutAttempt' . ucfirst($name))];
            $this->assertSame('url', $url['type'] ?? null);
        }
    }

    public function testPresentsOperationalCollectionsAsNativeStructures(): void
    {
        $blueprint = $this->blueprint();
        $fields = self::tabFields($blueprint, 'technical');
        $this->assertSame('structure', $fields['events']['type'] ?? null);
        $lifecycleDeliveries = $fields[OrderPagePanel::handle('lifecycleDeliveries')];
        $this->assertSame('structure', $lifecycleDeliveries['type'] ?? null);
        $deliveryFields = self::members($lifecycleDeliveries);
        $this->assertSame('toggle', $deliveryFields['payloadRetained']['type'] ?? null);
        $this->assertArrayHasKey('nextActionType', $deliveryFields);
        $this->assertArrayNotHasKey('payload', $deliveryFields);

        foreach (['occurredAt', 'createdAt', 'expiresAt', 'payloadPrunedAt', 'lastAttemptAt'] as $dateField) {
            $this->assertSame('text', $deliveryFields[$dateField]['type'] ?? null);
        }

        $this->assertArrayHasKey(OrderPagePanel::handle('checkoutAttemptTokenHash'), $fields);
        $request = $fields[OrderPagePanel::handle('checkoutSessionRequest')];
        $this->assertSame('structure', $request['type'] ?? null);
    }

    private function blueprint(): PageBlueprint
    {
        return Page::factory([
            'slug' => 'test-order',
            'template' => OrderSchema::ORDER_PAGE_TEMPLATE,
        ])->blueprint();
    }

    /** @return array<array-key, array<array-key, mixed>> */
    private static function tabFields(PageBlueprint $blueprint, string $name): array
    {
        $tab = $blueprint->tab($name);
        self::assertNotNull($tab);

        $fields = [];

        foreach ($tab->columns() as $column) {
            $fields += self::members($column);
        }

        return $fields;
    }

    /**
     * @param array<array-key, mixed> $field
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function members(array $field): array
    {
        self::assertIsArray($field['fields'] ?? null);
        self::assertContainsOnlyArray($field['fields']);

        return $field['fields'];
    }
}
