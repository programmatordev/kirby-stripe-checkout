<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use BackedEnum;
use ProgrammatorDev\StripeCheckout\Order\CheckoutStatus;
use ProgrammatorDev\StripeCheckout\Order\DisputeStatus;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Order\PaymentStatus;
use ProgrammatorDev\StripeCheckout\Order\RefundStatus;

/** @internal Default, extendable native editor for the canonical order projection. */
final class OrderBlueprint
{
    /** @return array<string, mixed> */
    public static function load(): array
    {
        $paymentSections = [
            'payment' => [
                OrderPagePanel::handle('financialStatusReports'),
                self::headline('payment'),
                OrderPagePanel::handle('paymentNotRequiredInfo'),
                OrderPagePanel::handle('paymentUnavailableInfo'),
                OrderPagePanel::handle('formattedPaymentAmount'),
                OrderPagePanel::handle('formattedPaymentAmountReceived'),
                OrderPagePanel::handle('formattedPaymentAmountCaptured'),
                OrderPagePanel::handle('paymentMethod'),
                OrderPagePanel::handle('paymentPaidAt'),
                OrderPagePanel::handle('paymentFailedAt'),
                OrderPagePanel::handle('paymentFailureMessage'),
                OrderPagePanel::handle('hasPaymentAmount'),
                OrderPagePanel::handle('hasPaymentAmountReceived'),
                OrderPagePanel::handle('hasPaymentAmountCaptured'),
                OrderPagePanel::handle('hasPaymentMethod'),
            ],
            'refunds' => [
                self::headline('refunds'),
                OrderPagePanel::handle('refundsEmptyInfo'),
                OrderPagePanel::handle('refundSummaries'),
                OrderPagePanel::handle('hasRefunds'),
            ],
            'disputes' => [
                self::headline('disputes'),
                OrderPagePanel::handle('disputesEmptyInfo'),
                OrderPagePanel::handle('disputeSummaries'),
                OrderPagePanel::handle('hasDisputes'),
            ],
        ];
        $tabs = [
            'overview' => self::overviewTab(),
            'payment' => self::paymentTab($paymentSections),
            'technical' => self::technicalTab(),
        ];

        return [
            'title' => 'programmatordev.stripe-checkout.orders.order',
            'icon' => 'cart',
            'buttons' => ['stripeCheckoutOrderSync', 'stripeCheckoutOrderRetryLifecycleDelivery', 'stripeCheckoutOrderOpenInStripe', 'stripeCheckoutOrderDelete'],
            'options' => array_fill_keys(['create', 'changeSlug', 'changeStatus', 'changeTemplate', 'changeTitle', 'delete', 'duplicate', 'move', 'sort', 'preview'], false),
            'tabs' => $tabs,
        ];
    }

    /** @return array<string, mixed> */
    private static function field(string $handle): array
    {
        $checkoutStateInfoFields = self::checkoutStateInfoFields();
        $checkoutStatus = $checkoutStateInfoFields[$handle] ?? null;

        if ($checkoutStatus !== null) {
            return [
                'label' => false,
                'type' => 'info',
                'text' => 'programmatordev.stripe-checkout.orders.checkoutAvailability.' . $checkoutStatus->value,
                'theme' => match ($checkoutStatus) {
                    CheckoutStatus::CreationUncertain, CheckoutStatus::Expired => 'warning',
                    CheckoutStatus::CreationFailed => 'negative',
                    default => 'info',
                },
                'when' => ['checkoutStatus' => $checkoutStatus->value],
            ];
        }

        if (($sectionName = self::headlineName($handle)) !== null) {
            $field = [
                'label' => 'programmatordev.stripe-checkout.orders.sections.' . $sectionName,
                'numbered' => false,
                'type' => 'headline',
            ];

            $field['when'] = match ($sectionName) {
                'discounts' => [OrderPagePanel::handle('hasDiscounts') => true],
                'additionalInformation' => [OrderPagePanel::handle('hasAdditionalInformation') => true],
                'checkoutFailure' => [OrderPagePanel::handle('hasCheckoutFailure') => true],
                'customerSummary', 'billingAddressSummary' => [
                    'checkoutStatus' => CheckoutStatus::Complete->value,
                ],
                'deliverySummary' => [
                    'checkoutStatus' => CheckoutStatus::Complete->value,
                ],
                default => null,
            };

            if ($field['when'] === null) {
                unset($field['when']);
            }

            return $field;
        }

        $field = self::presentationField($handle) ?? match ($handle) {
            'checkoutStatus' => self::statusField(CheckoutStatus::cases(), 'checkout'),
            'paymentStatus' => self::statusField(PaymentStatus::cases(), 'payment'),
            'refundStatus' => self::statusField(RefundStatus::cases(), 'refundFilter'),
            'disputeStatus' => self::statusField(DisputeStatus::cases(), 'disputeFilter'),
            'lineItems' => self::lineItemsField(),
            'customer' => self::customerField(),
            'billingAddress', 'shippingAddress' => self::addressField(),
            'customFields' => self::customFieldsField(),
            'consent' => self::consentField(),
            'discounts' => self::discountsField(),
            'tax' => self::taxField(),
            'shipping' => self::shippingField(),
            'payment' => self::paymentField(),
            'refunds', 'disputes' => self::collectionField($handle),
            'stripeCheckout' => self::objectField(['owner', 'schemaVersion']),
            'initiatingLineItems' => self::initiatingLineItemsField(),
            'stripeShippingRateIds' => ['type' => 'tags'],
            'events' => self::eventsField(),
            default => [
                'type' => in_array($handle, OrderSchema::SNAPSHOTS, true) ? 'textarea' : 'text',
            ],
        };
        $label = self::presentationLabel($handle) ?? $handle;
        $field = [
            'label' => 'programmatordev.stripe-checkout.orders.fields.' . $label,
            'disabled' => true,
            'translate' => false,
            ...$field,
        ];

        if (($help = self::help($handle)) !== null && isset($field['help']) === false) {
            $field['help'] = $help;
        }

        $width = match (true) {
            in_array($handle, [
                'createdAt',
                'updatedAt',
                'checkoutCompletedAt',
                'paidAt',
                'paymentFailedAt',
            ], true) => '1/4',
            default => null,
        };

        if ($width !== null) {
            $field['width'] = $width;
        }

        $when = match ($handle) {
            OrderPagePanel::handle('customerSummary') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
            ],
            OrderPagePanel::handle('customerAccount') => [
                OrderPagePanel::handle('hasCustomerAccount') => true,
            ],
            OrderPagePanel::handle('billingAddressSummary') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('hasBillingAddress') => true,
            ],
            OrderPagePanel::handle('billingTaxIdType'),
            OrderPagePanel::handle('billingTaxId') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('hasBillingTaxId') => true,
            ],
            OrderPagePanel::handle('billingInformationUnavailableInfo') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('hasBillingInformation') => false,
            ],
            OrderPagePanel::handle('termsOfServiceConsent') => [
                OrderPagePanel::handle('hasTermsOfServiceConsent') => true,
            ],
            OrderPagePanel::handle('promotionalEmailConsent') => [
                OrderPagePanel::handle('hasPromotionalEmailConsent') => true,
            ],
            OrderPagePanel::handle('formattedPaymentAmount') => [
                OrderPagePanel::handle('hasPaymentAmount') => true,
            ],
            OrderPagePanel::handle('formattedPaymentAmountReceived') => [
                OrderPagePanel::handle('hasPaymentAmountReceived') => true,
            ],
            OrderPagePanel::handle('formattedPaymentAmountCaptured') => [
                OrderPagePanel::handle('hasPaymentAmountCaptured') => true,
            ],
            OrderPagePanel::handle('paymentMethod') => [
                OrderPagePanel::handle('hasPaymentMethod') => true,
            ],
            OrderPagePanel::handle('paymentFailureMessage') => [
                'paymentStatus' => PaymentStatus::Failed->value,
            ],
            OrderPagePanel::handle('paymentPaidAt') => [
                'paymentStatus' => PaymentStatus::Paid->value,
            ],
            OrderPagePanel::handle('paymentFailedAt') => [
                'paymentStatus' => PaymentStatus::Failed->value,
            ],
            OrderPagePanel::handle('checkoutFailureType'),
            OrderPagePanel::handle('checkoutFailureRequestId'),
            OrderPagePanel::handle('checkoutFailureProviderCode'),
            OrderPagePanel::handle('checkoutFailureProviderType'),
            OrderPagePanel::handle('checkoutFailureRetryable'),
            OrderPagePanel::handle('checkoutFailureOccurredAt') => [
                OrderPagePanel::handle('hasCheckoutFailure') => true,
            ],
            OrderPagePanel::handle('refundsEmptyInfo') => [
                OrderPagePanel::handle('hasRefunds') => false,
            ],
            OrderPagePanel::handle('refundSummaries') => [
                OrderPagePanel::handle('hasRefunds') => true,
            ],
            OrderPagePanel::handle('disputesEmptyInfo') => [
                OrderPagePanel::handle('hasDisputes') => false,
            ],
            OrderPagePanel::handle('disputeSummaries') => [
                OrderPagePanel::handle('hasDisputes') => true,
            ],
            'refunds' => [OrderPagePanel::handle('hasRefunds') => true],
            'disputes' => [OrderPagePanel::handle('hasDisputes') => true],
            OrderPagePanel::handle('shippingMethod'),
            OrderPagePanel::handle('deliveryEstimate'),
            OrderPagePanel::handle('shippingAddressSummary') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('requiresShipping') => true,
            ],
            OrderPagePanel::handle('shippingNotRequiredInfo') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('requiresShipping') => false,
            ],
            OrderPagePanel::handle('orderDiscounts') => [OrderPagePanel::handle('hasDiscounts') => true],
            OrderPagePanel::handle('checkoutCustomFields') => [OrderPagePanel::handle('hasCheckoutCustomFields') => true],
            OrderPagePanel::handle('refundRequiresActionInfo') => ['refundRequiresAction' => true],
            OrderPagePanel::handle('refundFailureInfo') => ['refundHasFailed' => true],
            OrderPagePanel::handle('disputeResponseInfo') => ['disputeRequiresResponse' => true],
            OrderPagePanel::handle('formattedSubtotal'),
            OrderPagePanel::handle('formattedDiscountTotal'),
            OrderPagePanel::handle('formattedShippingTotal'),
            OrderPagePanel::handle('formattedTaxTotal'),
            OrderPagePanel::handle('formattedTotal') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
            ],
            OrderPagePanel::handle('formattedRefundedTotal') => [
                'checkoutStatus' => CheckoutStatus::Complete->value,
                OrderPagePanel::handle('hasRefundedAmount') => true,
            ],
            OrderPagePanel::handle('formattedCheckoutCompletedAt') => ['checkoutStatus' => CheckoutStatus::Complete->value],
            OrderPagePanel::handle('formattedPaidAt') => ['paymentStatus' => PaymentStatus::Paid->value],
            OrderPagePanel::handle('formattedPaymentFailedAt') => ['paymentStatus' => PaymentStatus::Failed->value],
            default => null,
        };

        if ($when !== null) {
            $field['when'] = $when;
        }

        if (in_array($handle, OrderSchema::TIMESTAMPS, true)) {
            $field = [...$field, ...self::dateProperties()];
        }

        if (in_array($handle, OrderSchema::FLAGS, true)) {
            $field['type'] = 'toggle';
        }

        return $field;
    }

    /** @return array<string, mixed>|null */
    private static function presentationField(string $handle): ?array
    {
        return match (OrderPagePanel::name($handle)) {
            'financialStatusReports' => [
                'label' => false,
                'reports' => 'page.panel.financialStatusReports',
                'size' => 'medium',
                'type' => 'stripe-checkout-order-status',
                'width' => '1/1',
            ],
            'orderItems' => self::orderItemsField(),
            'orderDiscounts' => self::orderDiscountsField(),
            'lifecycleDeliveries' => self::lifecycleDeliveriesField(),
            'taxBreakdown' => self::taxBreakdownField(),
            'checkoutCustomFields' => self::checkoutCustomFieldsField(),
            'customerSummary' => self::customerSummaryField(),
            'customerAccount' => [
                'max' => 1,
                'type' => 'users',
            ],
            'billingAddressSummary' => self::billingAddressSummaryField(),
            'shippingAddressSummary' => self::addressSummaryField(),
            'hasDiscounts',
            'hasAdditionalInformation',
            'hasBillingAddress',
            'hasBillingInformation',
            'hasBillingTaxId',
            'hasCheckoutCustomFields',
            'hasCustomerAccount',
            'hasRefundedAmount',
            'hasTermsOfServiceConsent',
            'hasPromotionalEmailConsent',
            'hasPaymentAmount',
            'hasPaymentAmountReceived',
            'hasPaymentAmountCaptured',
            'hasPaymentMethod',
            'hasCheckoutFailure',
            'hasRefunds',
            'hasDisputes',
            'requiresShipping' => [
                'label' => false,
                'type' => 'hidden',
            ],
            'paymentNotRequiredInfo' => [
                'label' => false,
                'text' => 'programmatordev.stripe-checkout.orders.paymentNotRequired',
                'theme' => 'info',
                'type' => 'info',
                'when' => ['paymentStatus' => PaymentStatus::NoPaymentRequired->value],
                'width' => '1/1',
            ],
            'paymentUnavailableInfo' => [
                'label' => false,
                'text' => 'programmatordev.stripe-checkout.orders.paymentUnavailable',
                'theme' => 'info',
                'type' => 'info',
                'when' => ['paymentStatus' => PaymentStatus::Unpaid->value],
                'width' => '1/1',
            ],
            'formattedPaymentAmount' => [
                'type' => 'text',
                'width' => '1/3',
            ],
            'formattedPaymentAmountReceived' => [
                'help' => 'programmatordev.stripe-checkout.orders.amountReceivedHelp',
                'type' => 'text',
                'width' => '1/3',
            ],
            'formattedPaymentAmountCaptured' => [
                'help' => 'programmatordev.stripe-checkout.orders.amountCapturedHelp',
                'type' => 'text',
                'width' => '1/3',
            ],
            'paymentMethod' => [
                'type' => 'text',
                'width' => '1/2',
            ],
            'paymentPaidAt' => [
                'type' => 'text',
                'width' => '1/2',
            ],
            'paymentFailedAt' => [
                'type' => 'text',
                'width' => '1/2',
            ],
            'paymentFailureMessage' => [
                'type' => 'textarea',
                'width' => '1/1',
            ],
            'refundsEmptyInfo' => [
                'label' => false,
                'text' => 'programmatordev.stripe-checkout.orders.refundsEmpty',
                'theme' => 'info',
                'type' => 'info',
                'width' => '1/1',
            ],
            'refundSummaries' => self::refundSummariesField(),
            'disputesEmptyInfo' => [
                'label' => false,
                'text' => 'programmatordev.stripe-checkout.orders.disputesEmpty',
                'theme' => 'info',
                'type' => 'info',
                'width' => '1/1',
            ],
            'disputeSummaries' => self::disputeSummariesField(),
            'refundRequiresActionInfo' => [
                'label' => false,
                'type' => 'info',
                'text' => '{{ page.panel.refundRequiresActionNotice }}',
                'theme' => 'warning',
            ],
            'refundFailureInfo' => [
                'label' => false,
                'type' => 'info',
                'text' => '{{ page.panel.refundFailureNotice }}',
                'theme' => 'negative',
            ],
            'disputeResponseInfo' => [
                'label' => false,
                'type' => 'info',
                'text' => '{{ page.panel.disputeResponseNotice }}',
                'theme' => 'negative',
            ],
            'shippingNotRequiredInfo' => [
                'label' => false,
                'type' => 'info',
                'text' => 'programmatordev.stripe-checkout.orders.shippingNotRequired',
                'theme' => 'info',
            ],
            'billingInformationUnavailableInfo' => [
                'label' => false,
                'type' => 'info',
                'text' => 'programmatordev.stripe-checkout.orders.billingInformationUnavailable',
                'theme' => 'info',
            ],
            'checkoutSessionRequest' => self::factsField(),
            'checkoutFailureRetryable' => ['type' => 'toggle'],
            'checkoutFailureOccurredAt', 'checkoutAttemptRetryUntil' => ['type' => 'text'],
            'checkoutAttemptInitiatingUrl',
            'checkoutAttemptSuccessUrl',
            'checkoutAttemptCancelUrl',
            'checkoutAttemptReturnUrl' => ['type' => 'url'],
            null => null,
            default => ['type' => 'text'],
        };
    }

    private static function presentationLabel(string $handle): ?string
    {
        $name = OrderPagePanel::name($handle);

        if ($name === null) {
            return null;
        }

        $labels = [
            'billingTaxIdType' => 'taxIdType',
            'billingTaxId' => 'taxId',
            'termsOfServiceConsent' => 'termsOfService',
            'promotionalEmailConsent' => 'promotionalEmails',
            'formattedPaymentAmount' => 'amount',
            'formattedPaymentAmountReceived' => 'amountReceived',
            'formattedPaymentAmountCaptured' => 'amountCaptured',
            'paymentMethod' => 'methodType',
            'paymentFailureMessage' => 'paymentFailure',
            'paymentPaidAt' => 'paidAt',
            'paymentFailedAt' => 'paymentFailedAt',
            'checkoutSessionRequest' => 'sessionRequest',
            'checkoutAttemptInitiatingUrl' => 'initiatingPage',
            'checkoutAttemptSuccessUrl' => 'successDestination',
            'checkoutAttemptCancelUrl' => 'hostedCancelDestination',
            'checkoutAttemptReturnUrl' => 'embeddedReturnDestination',
            'checkoutFailureType' => 'failureType',
            'checkoutFailureRequestId' => 'requestId',
            'checkoutFailureProviderCode' => 'providerCode',
            'checkoutFailureProviderType' => 'providerType',
            'checkoutFailureRetryable' => 'retryable',
            'checkoutFailureOccurredAt' => 'occurredAt',
            'shippingMethod' => 'shippingMethod',
            'deliveryEstimate' => 'deliveryEstimate',
            'shippingAddressSummary' => 'shippingAddress',
        ];

        if (isset($labels[$name])) {
            return $labels[$name];
        }

        if (str_starts_with($name, 'checkoutAttempt')) {
            return lcfirst(substr($name, strlen('checkoutAttempt')));
        }

        foreach (['billingAddress', 'shippingAddress', 'formatted'] as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return lcfirst(substr($name, strlen($prefix)));
            }
        }

        return $name;
    }

    private static function help(string $handle): ?string
    {
        $help = match ($handle) {
            OrderPagePanel::handle('checkoutAttemptTokenHash') => 'tokenHash',
            OrderPagePanel::handle('checkoutAttemptBindingFingerprint') => 'bindingFingerprint',
            OrderPagePanel::handle('checkoutAttemptRequestFingerprint') => 'requestFingerprint',
            OrderPagePanel::handle('checkoutAttemptIdempotencyKey') => 'idempotencyKey',
            OrderPagePanel::handle('checkoutAttemptCredentialFingerprint') => 'credentialFingerprint',
            OrderPagePanel::handle('checkoutAttemptRetryUntil') => 'retryUntil',
            OrderPagePanel::handle('checkoutAttemptGuestReference') => 'guestReference',
            OrderPagePanel::handle('checkoutSessionRequest') => 'sessionRequest',
            OrderPagePanel::handle('lifecycleDeliveries') => 'lifecycleDeliveries',
            'events' => 'events',
            default => null,
        };

        return $help === null
            ? null
            : 'programmatordev.stripe-checkout.orders.help.' . $help;
    }

    private static function headline(string $sectionName): string
    {
        return OrderPagePanel::handle($sectionName . 'Headline');
    }

    /**
     * Kirby field conditions cannot express an OR across status values, so
     * each incomplete Checkout state needs its own conditional info field.
     *
     * @return array<string, CheckoutStatus>
     */
    private static function checkoutStateInfoFields(): array
    {
        return [
            OrderPagePanel::handle('checkoutCreatingInfo') => CheckoutStatus::Creating,
            OrderPagePanel::handle('checkoutCreationUncertainInfo') => CheckoutStatus::CreationUncertain,
            OrderPagePanel::handle('checkoutCreationFailedInfo') => CheckoutStatus::CreationFailed,
            OrderPagePanel::handle('checkoutOpenInfo') => CheckoutStatus::Open,
            OrderPagePanel::handle('checkoutExpiredInfo') => CheckoutStatus::Expired,
        ];
    }

    private static function headlineName(string $handle): ?string
    {
        $name = OrderPagePanel::name($handle);

        if ($name === null || str_ends_with($name, 'Headline') === false) {
            return null;
        }

        return substr($name, 0, -strlen('Headline'));
    }

    /** @return array<string, mixed> */
    private static function overviewTab(): array
    {
        return [
            'label' => 'programmatordev.stripe-checkout.orders.tabs.overview',
            'columns' => [
                'details' => [
                    'width' => '1/1',
                    'fields' => self::overviewFields(),
                ],
            ],
        ];
    }

    /**
     * One native field section preserves Kirby's spacing between the Payment,
     * Refunds and Disputes headline fields.
     *
     * @param array<string, list<string>> $sections
     * @return array<string, mixed>
     */
    private static function paymentTab(array $sections): array
    {
        $handles = [];

        foreach ($sections as $sectionHandles) {
            $handles = [...$handles, ...$sectionHandles];
        }

        return [
            'label' => 'programmatordev.stripe-checkout.orders.tabs.payment',
            'sections' => [
                'details' => [
                    'type' => 'fields',
                    'fields' => self::fields($handles),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function technicalTab(): array
    {
        return [
            'label' => 'programmatordev.stripe-checkout.orders.tabs.technical',
            'sections' => [
                'technicalDetails' => [
                    'type' => 'fields',
                    'fields' => self::technicalFields(),
                ],
            ],
        ];
    }

    /**
     * One full-width grid preserves native headline spacing while allowing
     * related scalar fields to share rows.
     *
     * @return array<string, mixed>
     */
    private static function technicalFields(): array
    {
        $fields = [];

        $references = self::headline('references');
        $fields[$references] = self::fieldAtWidth($references, '1/1');

        $referenceWidths = [
            'stripeCheckoutSessionId' => '1/1',
            'stripePaymentIntentId' => '1/2',
            'stripeChargeId' => '1/2',
            'stripeCustomerId' => '1/3',
            'stripeInvoiceId' => '1/3',
            'stripeShippingRateId' => '1/3',
        ];

        foreach ($referenceWidths as $handle => $width) {
            $fields[$handle] = self::fieldAtWidth($handle, $width);
        }

        $orderRecord = self::headline('orderRecord');
        $fields[$orderRecord] = self::fieldAtWidth($orderRecord, '1/1');

        $recordWidths = [
            'uuid' => '1/2',
            'userUuid' => '1/2',
            'languageCode' => '1/4',
            'stripeCheckout' => '1/2',
        ];

        foreach ($recordWidths as $handle => $width) {
            $fields[$handle] = self::fieldAtWidth($handle, $width);
        }

        $formattedUpdatedAt = OrderPagePanel::handle('formattedUpdatedAt');
        $fields[$formattedUpdatedAt] = self::fieldAtWidth($formattedUpdatedAt, '1/4');

        $checkoutFailure = self::headline('checkoutFailure');
        $fields[$checkoutFailure] = self::fieldAtWidth($checkoutFailure, '1/1');

        $checkoutFailureWidths = [
            'checkoutFailureType' => '1/3',
            'checkoutFailureProviderType' => '1/3',
            'checkoutFailureRetryable' => '1/3',
            'checkoutFailureRequestId' => '1/1',
            'checkoutFailureProviderCode' => '1/2',
            'checkoutFailureOccurredAt' => '1/2',
        ];

        foreach ($checkoutFailureWidths as $name => $width) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, $width);
        }

        $hasCheckoutFailure = OrderPagePanel::handle('hasCheckoutFailure');
        $fields[$hasCheckoutFailure] = self::field($hasCheckoutFailure);

        $checkoutRequest = self::headline('checkoutRequest');
        $fields[$checkoutRequest] = self::fieldAtWidth($checkoutRequest, '1/1');

        $checkoutAttemptWidths = [
            'tokenHash' => '1/2',
            'bindingFingerprint' => '1/2',
            'requestFingerprint' => '1/2',
            'idempotencyKey' => '1/2',
            'stripeApiVersion' => '1/3',
            'credentialMode' => '1/3',
            'uiMode' => '1/3',
            'source' => '1/3',
            'operation' => '2/3',
            'credentialFingerprint' => '1/1',
            'retryUntil' => '1/3',
            'cartRevision' => '1/3',
            'guestReference' => '1/3',
        ];

        foreach ($checkoutAttemptWidths as $name => $width) {
            $handle = OrderPagePanel::handle('checkoutAttempt' . ucfirst($name));
            $fields[$handle] = self::fieldAtWidth($handle, $width);
        }

        $checkoutSessionRequest = OrderPagePanel::handle('checkoutSessionRequest');
        $fields[$checkoutSessionRequest] = self::fieldAtWidth($checkoutSessionRequest, '1/1');

        $checkoutDestinations = self::headline('checkoutDestinations');
        $fields[$checkoutDestinations] = self::fieldAtWidth($checkoutDestinations, '1/1');

        foreach (['initiatingUrl', 'successUrl', 'cancelUrl', 'returnUrl'] as $name) {
            $handle = OrderPagePanel::handle('checkoutAttempt' . ucfirst($name));
            $fields[$handle] = self::fieldAtWidth($handle, '1/2');
        }

        $fullWidthGroups = [
            'checkoutData' => [
                'initiatingLineItems',
                'lineItems',
                'customFields',
            ],
            'pricingAndDelivery' => [
                'discounts',
                'tax',
                OrderPagePanel::handle('taxBreakdown'),
                'shipping',
                'stripeShippingRateIds',
            ],
            'stripePaymentRecords' => [
                'payment',
                'refunds',
                'disputes',
            ],
        ];

        foreach ($fullWidthGroups as $sectionName => $handles) {
            $headline = self::headline($sectionName);
            $fields[$headline] = self::fieldAtWidth($headline, '1/1');

            foreach ($handles as $handle) {
                $fields[$handle] = self::fieldAtWidth($handle, '1/1');
            }
        }

        $orderTimeline = self::headline('orderTimeline');
        $fields[$orderTimeline] = self::fieldAtWidth($orderTimeline, '1/1');

        foreach ([
            'checkoutExpiresAt',
            'checkoutOpenedAt',
        ] as $name) {
            $handle = OrderPagePanel::handle('formatted' . ucfirst($name));
            $fields[$handle] = self::fieldAtWidth($handle, '1/2');
        }

        foreach ([
            'creationUncertainAt',
            'creationFailedAt',
            'checkoutExpiredAt',
            'refundUpdatedAt',
            'disputeUpdatedAt',
            'lastEventAt',
        ] as $name) {
            $handle = OrderPagePanel::handle('formatted' . ucfirst($name));
            $fields[$handle] = self::fieldAtWidth($handle, '1/3');
        }

        $processingHistory = self::headline('processingHistory');
        $fields[$processingHistory] = self::fieldAtWidth($processingHistory, '1/1');
        $fields['events'] = self::fieldAtWidth('events', '1/1');

        $lifecycleDeliveries = OrderPagePanel::handle('lifecycleDeliveries');
        $fields[$lifecycleDeliveries] = self::fieldAtWidth($lifecycleDeliveries, '1/1');

        return $fields;
    }

    /**
     * A single field grid lets Kirby collapse conditional order sections.
     *
     * @return array<string, mixed>
     */
    private static function overviewFields(): array
    {
        $fields = [];

        $fields[OrderPagePanel::handle('statusReports')] = [
            'type' => 'stripe-checkout-order-status',
            'reports' => 'page.panel.statusReports',
            'size' => 'medium',
            'width' => '1/1',
        ];

        foreach (self::checkoutStateInfoFields() as $handle => $checkoutStatus) {
            $fields[$handle] = self::fieldAtWidth($handle, '1/1');
        }

        foreach (['refundRequiresActionInfo', 'refundFailureInfo', 'disputeResponseInfo'] as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, '1/1');
        }

        $fields[self::headline('items')] = self::fieldAtWidth(self::headline('items'), '1/1');
        $fields[OrderPagePanel::handle('orderItems')] = self::fieldAtWidth(
            OrderPagePanel::handle('orderItems'),
            '1/1',
        );

        foreach ([
            'formattedSubtotal',
            'formattedDiscountTotal',
            'formattedShippingTotal',
            'formattedTaxTotal',
        ] as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, '1/4');
        }

        $fields[OrderPagePanel::handle('formattedTotal')] = self::fieldAtWidth(
            OrderPagePanel::handle('formattedTotal'),
            '1/1',
        );
        $fields[OrderPagePanel::handle('formattedRefundedTotal')] = self::fieldAtWidth(
            OrderPagePanel::handle('formattedRefundedTotal'),
            '1/1',
        );
        $fields[self::headline('discounts')] = self::fieldAtWidth(self::headline('discounts'), '1/1');
        $fields[OrderPagePanel::handle('orderDiscounts')] = self::fieldAtWidth(
            OrderPagePanel::handle('orderDiscounts'),
            '1/1',
        );

        $fields[self::headline('customerSummary')] = self::fieldAtWidth(self::headline('customerSummary'), '1/1');
        $fields[OrderPagePanel::handle('customerSummary')] = self::fieldAtWidth(
            OrderPagePanel::handle('customerSummary'),
            '1/1',
        );
        $fields[OrderPagePanel::handle('customerAccount')] = self::fieldAtWidth(
            OrderPagePanel::handle('customerAccount'),
            '1/1',
        );

        $fields[self::headline('billingAddressSummary')] = self::fieldAtWidth(self::headline('billingAddressSummary'), '1/1');
        $fields[OrderPagePanel::handle('billingAddressSummary')] = self::fieldAtWidth(
            OrderPagePanel::handle('billingAddressSummary'),
            '1/1',
        );

        $billingTaxFields = ['billingTaxIdType', 'billingTaxId'];

        foreach ($billingTaxFields as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, '1/2');
        }

        $fields[OrderPagePanel::handle('billingInformationUnavailableInfo')] = self::fieldAtWidth(
            OrderPagePanel::handle('billingInformationUnavailableInfo'),
            '1/1',
        );

        $fields[self::headline('deliverySummary')] = self::fieldAtWidth(self::headline('deliverySummary'), '1/1');
        $fields[OrderPagePanel::handle('shippingMethod')] = self::fieldAtWidth(
            OrderPagePanel::handle('shippingMethod'),
            '1/2',
        );
        $fields[OrderPagePanel::handle('deliveryEstimate')] = self::fieldAtWidth(
            OrderPagePanel::handle('deliveryEstimate'),
            '1/2',
        );
        $fields[OrderPagePanel::handle('shippingAddressSummary')] = self::fieldAtWidth(
            OrderPagePanel::handle('shippingAddressSummary'),
            '1/1',
        );
        $fields[OrderPagePanel::handle('shippingNotRequiredInfo')] = self::fieldAtWidth(
            OrderPagePanel::handle('shippingNotRequiredInfo'),
            '1/1',
        );

        $fields[self::headline('additionalInformation')] = self::fieldAtWidth(self::headline('additionalInformation'), '1/1');
        $fields[OrderPagePanel::handle('checkoutCustomFields')] = self::fieldAtWidth(
            OrderPagePanel::handle('checkoutCustomFields'),
            '1/1',
        );

        foreach (['termsOfServiceConsent', 'promotionalEmailConsent'] as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, '1/2');
        }

        $fields[self::headline('keyDates')] = self::fieldAtWidth(self::headline('keyDates'), '1/1');

        foreach ([
            'formattedCreatedAt',
            'formattedCheckoutCompletedAt',
            'formattedPaidAt',
            'formattedPaymentFailedAt',
        ] as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::fieldAtWidth($handle, '1/3');
        }

        foreach ([
            'hasDiscounts',
            'hasAdditionalInformation',
            'hasBillingAddress',
            'hasBillingInformation',
            'hasBillingTaxId',
            'hasCheckoutCustomFields',
            'hasCustomerAccount',
            'hasRefundedAmount',
            'hasTermsOfServiceConsent',
            'hasPromotionalEmailConsent',
            'requiresShipping',
        ] as $name) {
            $handle = OrderPagePanel::handle($name);
            $fields[$handle] = self::field($handle);
        }

        return $fields;
    }

    /** @return array<string, mixed> */
    private static function fieldAtWidth(string $handle, string $width): array
    {
        return [
            ...self::field($handle),
            'width' => $width,
        ];
    }

    /**
     * @param list<string> $handles
     * @return array<string, mixed>
     */
    private static function fields(array $handles): array
    {
        $fields = [];

        foreach ($handles as $handle) {
            $fields[$handle] = self::field($handle);
        }

        return $fields;
    }

    /**
     * @param list<BackedEnum> $cases
     * @return array<string, mixed>
     */
    private static function statusField(array $cases, string $translationGroup): array
    {
        $options = [];

        foreach ($cases as $case) {
            $options[(string) $case->value] = [
                '*' => 'programmatordev.stripe-checkout.orders.index.option.' . $translationGroup . '.' . $case->value,
            ];
        }

        return [
            'type' => 'select',
            'options' => $options,
        ];
    }

    /** @return array<string, mixed> */
    private static function lineItemsField(): array
    {
        $field = self::structureField(
            members: [
                'stripeLineItemId',
                'initiatingIndex',
                'stripePriceId',
                'stripeProductId',
                'quantity',
                'description',
                'currency',
                'price',
                'subtotal',
                'discount',
                'tax',
                'total',
                'discounts',
            ],
            columns: [
                'description' => ['mobile' => true],
                'quantity' => ['align' => 'right'],
                'total' => [
                    'align' => 'right',
                    'mobile' => true,
                ],
            ],
            types: [
                'initiatingIndex' => 'number',
                'quantity' => 'number',
            ],
            help: 'programmatordev.stripe-checkout.orders.lineItemsHelp',
        );
        $field['fields']['discounts'] = self::nestedField('discounts', self::discountsField());

        return $field;
    }

    /** @return array<string, mixed> */
    private static function orderItemsField(): array
    {
        $field = self::structureField(
            members: [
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
            ],
            columns: [
                'name' => [],
                'optionSummary' => [],
                'quantity' => ['align' => 'right'],
                'total' => ['align' => 'right'],
            ],
            types: [
                'optionSummary' => 'tags',
                'quantity' => 'number',
                'requiresShipping' => 'toggle',
            ],
        );
        $field['label'] = false;

        return $field;
    }

    /** @return array<string, mixed> */
    private static function orderDiscountsField(): array
    {
        $field = self::structureField(
            members: ['couponName', 'promotionCode', 'amount', 'percentOff'],
            columns: [
                'couponName' => [],
                'promotionCode' => [],
                'amount' => ['align' => 'right'],
                'percentOff' => ['align' => 'right'],
            ],
        );
        $field['label'] = false;

        return $field;
    }

    /** @return array<string, mixed> */
    private static function refundSummariesField(): array
    {
        $field = self::structureField(
            members: ['amount', 'status', 'reason', 'createdAt', 'updatedAt'],
            columns: [
                'amount' => ['align' => 'right'],
                'status' => [],
                'reason' => [],
                'createdAt' => [],
            ],
        );
        $field['label'] = false;
        $field['limit'] = 10;

        return $field;
    }

    /** @return array<string, mixed> */
    private static function disputeSummariesField(): array
    {
        $field = self::structureField(
            members: ['amount', 'status', 'reason', 'evidenceDueBy', 'createdAt', 'updatedAt'],
            columns: [
                'amount' => ['align' => 'right'],
                'status' => [],
                'reason' => [],
                'evidenceDueBy' => [],
                'createdAt' => [],
            ],
        );
        $field['label'] = false;
        $field['limit'] = 10;

        return $field;
    }

    /** @return array<string, mixed> */
    private static function checkoutCustomFieldsField(): array
    {
        $field = self::structureField(
            members: ['label', 'value'],
            columns: [
                'label' => [],
                'value' => [],
            ],
        );
        $field['label'] = false;

        return $field;
    }

    /** @return array<string, mixed> */
    private static function customerSummaryField(): array
    {
        $field = self::customerField();
        $field['label'] = false;

        foreach ($field['fields'] as $name => $member) {
            $field['fields'][$name] = [
                ...$member,
                'width' => '1/2',
            ];
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function billingAddressSummaryField(): array
    {
        return [
            ...self::addressSummaryField(),
            'label' => false,
        ];
    }

    /** @return array<string, mixed> */
    private static function addressSummaryField(): array
    {
        $field = self::addressField();

        foreach ($field['fields'] as $name => $member) {
            $field['fields'][$name] = [
                ...$member,
                'width' => match ($name) {
                    'postalCode', 'city', 'state' => '1/3',
                    default => '1/2',
                },
            ];
        }

        return $field;
    }

    /** @return array{type: 'object', fields: array<string, array<string, mixed>>} */
    private static function customerField(): array
    {
        $field = self::objectField(['email', 'individualName', 'businessName', 'phone']);
        $field['fields']['email']['type'] = 'email';
        $field['fields']['phone']['type'] = 'tel';

        return $field;
    }

    /** @return array{type: 'object', fields: array<string, array<string, mixed>>} */
    private static function addressField(): array
    {
        return self::objectField(['name', 'country', 'line1', 'line2', 'postalCode', 'city', 'state']);
    }

    /** @return array<string, mixed> */
    private static function customFieldsField(): array
    {
        return self::structureField(
            members: ['key', 'type', 'label', 'required', 'configured', 'answered', 'value'],
            columns: [
                'label' => ['mobile' => true],
                'value' => ['mobile' => true],
                'type' => [],
            ],
            types: [
                'required' => 'toggle',
                'configured' => 'toggle',
                'answered' => 'toggle',
            ],
        );
    }

    /** @return array<string, mixed> */
    private static function consentField(): array
    {
        return self::objectField(['termsOfService', 'promotions']);
    }

    /** @return array<string, mixed> */
    private static function discountsField(): array
    {
        $field = self::structureField(
            members: [
                'discountId',
                'couponId',
                'promotionCodeId',
                'couponName',
                'promotionCode',
                'amount',
                'currency',
                'providerAmount',
                'percentOff',
                'appliesToProducts',
                'firstTimeTransaction',
                'minimumAmount',
                'minimumAmountCurrency',
                'providerMinimumAmount',
            ],
            columns: [
                'couponName' => ['mobile' => true],
                'promotionCode' => [],
                'amount' => [
                    'align' => 'right',
                    'mobile' => true,
                ],
            ],
            types: [
                'providerAmount' => 'number',
                'appliesToProducts' => 'tags',
                'firstTimeTransaction' => 'toggle',
                'providerMinimumAmount' => 'number',
            ],
        );

        foreach (['providerAmount', 'providerMinimumAmount'] as $providerAmount) {
            $field['fields'][$providerAmount]['help'] = 'programmatordev.stripe-checkout.orders.help.providerUnits';
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function shippingField(): array
    {
        $field = self::objectField([
            'optionKey',
            'quoteFingerprint',
            'label',
            'currency',
            'subtotal',
            'providerSubtotal',
            'tax',
            'providerTax',
            'total',
            'providerTotal',
            'deliveryEstimateMinimum',
            'deliveryEstimateMaximum',
            'deliveryEstimateUnit',
            'taxBehavior',
            'taxCode',
        ]);

        foreach (['deliveryEstimateMinimum', 'deliveryEstimateMaximum'] as $estimate) {
            $field['fields'][$estimate]['type'] = 'number';
        }

        foreach (['providerSubtotal', 'providerTax', 'providerTotal'] as $providerAmount) {
            $field['fields'][$providerAmount]['type'] = 'number';
            $field['fields'][$providerAmount]['help'] = 'programmatordev.stripe-checkout.orders.help.providerUnits';
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function taxField(): array
    {
        $field = self::objectField([
            'automaticTaxEnabled',
            'calculationStatus',
            'provider',
            'currency',
            'amount',
            'providerAmount',
        ]);
        $field['fields']['automaticTaxEnabled']['type'] = 'toggle';
        $field['fields']['providerAmount']['type'] = 'number';
        $field['fields']['providerAmount']['help'] = 'programmatordev.stripe-checkout.orders.help.providerUnits';

        return $field;
    }

    /** @return array<string, mixed> */
    private static function taxBreakdownField(): array
    {
        $field = self::structureField(
            members: [
                'target',
                'targetId',
                'amount',
                'providerAmount',
                'currency',
                'taxableAmount',
                'providerTaxableAmount',
                'inclusive',
                'rateId',
                'percentage',
                'effectivePercentage',
                'jurisdiction',
                'jurisdictionLevel',
                'country',
                'state',
                'taxType',
                'rateType',
                'displayName',
                'taxabilityReason',
            ],
            columns: [
                'displayName' => [
                    'mobile' => true,
                    'width' => '1/4',
                ],
                'taxableAmount' => [
                    'align' => 'right',
                    'width' => '1/4',
                ],
                'percentage' => [
                    'align' => 'right',
                    'width' => '1/4',
                ],
                'amount' => [
                    'align' => 'right',
                    'mobile' => true,
                    'width' => '1/4',
                ],
            ],
            types: [
                'providerAmount' => 'number',
                'providerTaxableAmount' => 'number',
                'inclusive' => 'toggle',
            ],
        );

        foreach (['providerAmount', 'providerTaxableAmount'] as $providerAmount) {
            $field['fields'][$providerAmount]['help'] = 'programmatordev.stripe-checkout.orders.help.providerUnits';
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function paymentField(): array
    {
        $field = self::objectField([
            'status',
            'currency',
            'amount',
            'amountReceived',
            'amountCaptured',
            'methodType',
            'paymentIntentStatus',
            'chargeStatus',
            'failureCode',
            'failureMessage',
            'stripePaymentIntentId',
            'stripeChargeId',
            'stripePaymentMethodId',
            'createdAt',
            'chargeCreatedAt',
            'chargePaid',
            'chargeCaptured',
        ]);

        foreach (['chargePaid', 'chargeCaptured'] as $flag) {
            $field['fields'][$flag]['type'] = 'toggle';
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function initiatingLineItemsField(): array
    {
        $field = self::structureField(
            members: [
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
            ],
            columns: [
                'name' => [
                    'label' => 'programmatordev.stripe-checkout.orders.fields.item',
                    'mobile' => true,
                ],
                'quantity' => ['align' => 'right'],
                'subtotal' => [
                    'align' => 'right',
                    'mobile' => true,
                ],
            ],
            types: [
                'quantity' => 'number',
                'providerPrice' => 'number',
                'providerSubtotal' => 'number',
                'requiresShipping' => 'toggle',
            ],
            help: 'programmatordev.stripe-checkout.orders.initiatingLineItemsHelp',
        );
        $field['fields']['selectedOptions'] = self::nestedField('selectedOptions', self::structureField([
            'optionId',
            'optionName',
            'valueId',
            'valueName',
        ]));
        $field['fields']['selectedOptions']['label'] = 'programmatordev.stripe-checkout.orders.fields.options';
        $field['fields']['images']['type'] = 'tags';
        $field['fields']['metadata'] = self::nestedField('metadata', self::factsField());

        foreach (['providerPrice', 'providerSubtotal'] as $providerAmount) {
            $field['fields'][$providerAmount]['help'] = 'programmatordev.stripe-checkout.orders.help.providerUnits';
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function eventsField(): array
    {
        $field = self::structureField(
            members: [
                'id',
                'type',
                'createdAt',
                'resourceId',
                'stripePaymentIntentId',
                'stripeChargeId',
                'status',
                'attempts',
                'lastAttemptAt',
                'errorCode',
            ],
            columns: [
                'type' => ['mobile' => true],
                'status' => ['mobile' => true],
                'attempts' => ['align' => 'right'],
                'lastAttemptAt' => [],
            ],
            types: ['attempts' => 'number'],
        );

        return $field;
    }

    /** @return array<string, mixed> */
    private static function lifecycleDeliveriesField(): array
    {
        $field = self::structureField(
            members: [
                'deliveryId',
                'type',
                'pageUuid',
                'occurredAt',
                'revision',
                'languageCode',
                'checkoutStatus',
                'paymentStatus',
                'refundStatus',
                'disputeStatus',
                'triggerType',
                'triggerId',
                'actionFingerprint',
                'nextActionType',
                'createdAt',
                'expiresAt',
                'payloadRetained',
                'payloadPrunedAt',
                'status',
                'attempts',
                'lastAttemptAt',
                'errorCode',
            ],
            columns: [
                'type' => ['mobile' => true],
                'status' => ['mobile' => true],
                'attempts' => ['align' => 'right'],
                'occurredAt' => [],
            ],
            types: [
                'revision' => 'number',
                'attempts' => 'number',
                'payloadRetained' => 'toggle',
            ],
        );

        foreach (['occurredAt', 'createdAt', 'expiresAt', 'payloadPrunedAt', 'lastAttemptAt'] as $timestamp) {
            $field['fields'][$timestamp]['type'] = 'text';
        }

        $field['fields']['actionFingerprint']['help'] = 'programmatordev.stripe-checkout.orders.help.actionFingerprint';
        $field['fields']['payloadRetained']['help'] = 'programmatordev.stripe-checkout.orders.help.payloadRetained';
        $field['fields']['expiresAt']['help'] = 'programmatordev.stripe-checkout.orders.help.deliveryExpiresAt';
        $field['fields']['payloadPrunedAt']['help'] = 'programmatordev.stripe-checkout.orders.help.payloadPrunedAt';

        return $field;
    }

    /** @return array<string, mixed> */
    private static function factsField(): array
    {
        return self::structureField(
            members: ['path', 'value'],
            columns: [
                'path' => [],
                'value' => [],
            ],
        );
    }

    /** @return array<string, mixed> */
    private static function collectionField(string $handle): array
    {
        $members = $handle === 'refunds'
            ? ['stripeRefundId', 'stripePaymentIntentId', 'stripeChargeId', 'currency', 'amount', 'status', 'reason', 'failureReason', 'pendingReason', 'createdAt', 'firstObservedAt', 'updatedAt']
            : ['stripeDisputeId', 'stripePaymentIntentId', 'stripeChargeId', 'currency', 'amount', 'status', 'reason', 'evidenceDueBy', 'evidenceHasEvidence', 'evidencePastDue', 'evidenceSubmissionCount', 'balanceTransactions', 'createdAt', 'firstObservedAt', 'updatedAt'];
        $field = self::structureField(
            members: $members,
            columns: [
                'amount' => [
                    'align' => 'right',
                    'mobile' => true,
                ],
                'status' => ['mobile' => true],
                'firstObservedAt' => [],
            ],
        );
        $field['limit'] = 10;

        if ($handle === 'disputes') {
            foreach (['evidenceHasEvidence', 'evidencePastDue'] as $evidenceFlag) {
                $field['fields'][$evidenceFlag]['type'] = 'toggle';
            }

            $field['fields']['balanceTransactions'] = self::nestedField('balanceTransactions', self::structureField(
                members: ['stripeBalanceTransactionId', 'currency', 'amount', 'fee', 'net', 'createdAt'],
                columns: [
                    'amount' => ['align' => 'right'],
                    'currency' => [],
                    'net' => ['align' => 'right'],
                ],
                help: 'programmatordev.stripe-checkout.orders.disputeBalanceHelp',
            ));

        }

        return $field;
    }

    /**
     * @param list<string> $members
     * @return array{type: 'object', fields: array<string, array<string, mixed>>}
     */
    private static function objectField(array $members): array
    {
        $fields = [];

        foreach ($members as $member) {
            $fields[$member] = self::member($member);
        }

        return [
            'type' => 'object',
            'fields' => $fields,
        ];
    }

    /**
     * @param list<string> $members
     * @param array<string, array<string, mixed>> $columns
     * @param array<string, string> $types
     * @return array{type: 'structure', fields: array<string, array<string, mixed>>, columns?: array<string, array<string, mixed>>, help?: string}
     */
    private static function structureField(
        array $members,
        array $columns = [],
        array $types = [],
        ?string $help = null,
    ): array {
        $fields = [];

        foreach ($members as $member) {
            $fields[$member] = self::member($member, $types[$member] ?? 'text');
        }

        $field = [
            'type' => 'structure',
            'fields' => $fields,
        ];

        if ($columns !== []) {
            $field['columns'] = $columns;
        }

        if ($help !== null) {
            $field['help'] = $help;
        }

        return $field;
    }

    /** @return array<string, mixed> */
    private static function member(string $name, string $type = 'text'): array
    {
        return [
            'label' => 'programmatordev.stripe-checkout.orders.fields.' . $name,
            'type' => $type,
            'translate' => false,
        ];
    }

    /**
     * @param array<string, mixed> $field
     * @return array<string, mixed>
     */
    private static function nestedField(string $name, array $field): array
    {
        return [
            ...self::member($name),
            ...$field,
        ];
    }

    /** @return array<string, mixed> */
    private static function dateProperties(): array
    {
        return [
            'type' => 'date',
            'time' => [
                'display' => 'HH:mm:ss',
                // Kirby otherwise rounds date/time values to its default five-minute step.
                'step' => [
                    'unit' => 'second',
                    'size' => 1,
                ],
            ],
        ];
    }
}
