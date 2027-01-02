<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Order\Internal;

use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;

/** @internal Single registry for content serialization and reserved field protection. */
final class OrderSchema
{
    /** Reserved namespace for values derived only for the Panel's read model. */
    public const PRESENTATION_FIELD_PREFIX = 'orderView';

    public const METADATA = [
        'owner' => PluginMetadata::NAME,
        'schemaVersion' => 1,
    ];

    // Existing payment Sessions must remain readable if the store lowers its submission limit.
    // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items
    public const MAX_LINE_ITEMS = 100;

    public const ORDER_PAGE_TEMPLATE = 'stripe-checkout-order';
    public const ORDERS_PAGE_ID = 'stripe-checkout-orders';
    public const ORDERS_PAGE_TEMPLATE = self::ORDERS_PAGE_ID;

    /** @var list<string> */
    public const FINAL_AMOUNTS = ['discountTotal', 'shippingTotal', 'taxTotal', 'total'];

    /** @var list<string> */
    public const AMOUNTS = ['subtotal', ...self::FINAL_AMOUNTS, 'refundedTotal'];

    /** @var list<string> */
    public const FLAGS = ['refundHasActive', 'refundRequiresAction', 'refundHasFailed', 'disputeRequiresResponse', 'disputeHasLost'];

    /** @var list<string> */
    public const REFERENCES = [
        'stripeCheckoutSessionId',
        'stripePaymentIntentId',
        'stripeChargeId',
        'stripeCustomerId',
        'stripeInvoiceId',
        'stripeShippingRateId',
    ];

    /** @var list<string> */
    public const TIMESTAMPS = ['createdAt', 'updatedAt', 'checkoutExpiresAt', 'checkoutOpenedAt', 'creationUncertainAt', 'creationFailedAt', 'checkoutCompletedAt', 'checkoutExpiredAt', 'paidAt', 'paymentFailedAt', 'refundUpdatedAt', 'disputeUpdatedAt', 'lastEventAt'];

    /** @var list<string> */
    public const SNAPSHOTS = ['stripeCheckout', 'checkoutAttempt', 'stripeShippingRateIds', 'initiatingLineItems', 'lineItems', 'customer', 'billingAddress', 'shippingAddress', 'customFields', 'consent', 'discounts', 'tax', 'shipping', 'payment', 'refunds', 'disputes', 'events', 'lifecycleDeliveries'];

    /** @return list<string> */
    public static function fields(): array
    {
        return [
            'title', 'uuid', 'orderNumber', 'userUuid', 'languageCode', 'currency',
            'checkoutStatus', 'paymentStatus', 'refundStatus', 'disputeStatus',
            ...self::AMOUNTS, ...self::FLAGS, ...self::REFERENCES, ...self::TIMESTAMPS, ...self::SNAPSHOTS,
        ];
    }

    public static function isReserved(string $field): bool
    {
        $field = strtolower($field);

        return str_starts_with($field, strtolower(self::PRESENTATION_FIELD_PREFIX))
            || in_array($field, array_map(strtolower(...), [...self::fields(), 'slug', 'template']), true);
    }
}
