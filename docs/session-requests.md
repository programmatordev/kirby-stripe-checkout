# Checkout Session requests

The plugin builds the Stripe Checkout Session request from trusted product, order, and Settings values. The standard request is the recommended path: it fixes the store currency, presentation mode, internal return routes, and order correlation while leaving payment-method selection to the Stripe Dashboard.

The [Checkout submission route](checkout.md) uses these customizations when preparing a new Session request. Registering a customization alone does not create a Session.

## Creation and safe retries

The pipeline validates products, prices, configuration, and the complete request before creating anything. It then:

1. Creates one protected Kirby order in `creating` state.
2. Saves the exact Session request, its fingerprint, the pinned Stripe API version, and a UUID-derived idempotency key.
3. Releases local locks before sending the request to Stripe.
4. Associates the returned Session ID and any provider-created Shipping Rate IDs with the order, then changes it to `open`.
5. Returns either the hosted Checkout URL or the embedded client secret for the current response only.

Before submission, the plugin generates an opaque attempt token containing the future Order UUID and an independent random nonce. The UUID lets a retry locate the Order Page directly. The nonce prevents the public Order UUID from being enough to retry. The Order stores only the token hash. The [Kirby session](checkout.md#browser-ownership-and-lifetime) can retain the original submission for recovery. On retry, the plugin verifies the full token against the saved hash and checks the initiating context.

The plugin does not store the Hosted Checkout URL or Embedded Checkout client secret. To resume an open Session, it retrieves the Session from Stripe. If the Order has no Session ID and creation can still be retried, the plugin replays the saved request with the same idempotency key within the 23-hour window. Request customization runs only once.

A definitive rejection of a single creation request sets the Order to `creation_failed`. A lost connection or an incompatible response during creation leaves the Order in `creation_uncertain`.

Before replaying a creation request for an Order still in `creating`, the plugin marks it `creation_uncertain`. Either request can succeed even if Stripe rejects the other. The form keeps the original attempt so the next submission can retrieve the Session once it is saved. If Stripe rules out further retries and no Session has been confirmed, the plugin waits for reconciliation.

## Customize the request

Register Kirby's namespaced apply-filter when one Checkout attempt needs values that are not available from Settings, or when project logic needs to change a Settings-owned value:

```php
<?php

use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;

return [
    'hooks' => [
        'programmatordev.stripe-checkout.session.parameters' => function (
            array $parameters,
            SessionRequestContext $context,
        ): array {
            $parameters['billing_address_collection'] = 'required';
            $parameters['metadata']['sales_channel'] = 'website';
            $parameters['payment_intent_data']['description'] =
                'Order ' . $context->order()->orderNumber();

            return $parameters;
        },
    ],
];
```

The filter receives the complete standard request, not an empty additions map. It can add a Stripe parameter, remove an optional parameter, or replace a Settings-owned value for this attempt. Kirby passes each handler's result to the next matching handler, so every handler must return the complete `$parameters` map. Keep the argument names as `$parameters` and `$context`; Kirby resolves hook arguments by name.

The immutable `SessionRequestContext` contains information known before the customer enters Checkout: the order snapshot, language and Stripe locale, initiating URL, destinations, expiry, and UI mode. It cannot contain an address or other value first entered on Stripe's page. Location-dependent logic must therefore use information collected before Checkout or wait for the later Stripe result.

During request customization, `successDestination()` contains the resolved completion URL in both modes. Hosted Checkout provides `cancelDestination()` and Embedded Checkout provides `returnDestination()`. The unused destination is `null`.

The final request is stored on the Order exactly as submitted. Do not place secrets, payment credentials, or unnecessary personal data in it. If an uncertain Stripe call is retried, the plugin reuses that saved request unchanged and does not run the filter again.

## Shipping customization

For a shippable order, the standard request converts the accepted Kirby shipping quote into Stripe's `shipping_address_collection` and ordered inline `shipping_options`. Each option contains its fixed amount, customer-facing label, optional delivery estimate, applicable Automatic Tax settings, and protected order/quote/option metadata. Digital-only orders contain neither shipping parameter.

Prefer the typed `programmatordev.stripe-checkout.shipping.quote` filter or a custom shipping resolver when changing eligibility, options, prices, estimates, or tax classification. The Session-parameters filter remains a lower-level escape hatch and may change supported customer-facing Shipping Rate fields. It cannot add shipping to a digital order, remove shipping from a shippable order, change the accepted destination-country policy, change the option count/order, replace inline options with reusable Stripe Shipping Rate IDs, or alter private correlation metadata.

The final customized shipping request is persisted exactly. If a filter changes an option's supported presentation or amount, that exact request—not mutable Settings or a newly resolved quote—is reused after an uncertain Stripe response.

Stripe creates immutable provider-managed Shipping Rate objects for inline options as a side effect of Session creation. The plugin validates the returned Session as one association—its `cs_...` ID together with the ordered `shr_...` IDs—against the exact saved request before storing it. The saved Checkout attempt retains the original request and idempotency details. The plugin does not reuse, list, update, archive, delete, or clean up the generated Stripe objects. To resume Checkout, the retrieved Session must have the same Session ID and ordered Shipping Rate IDs.

## Tax customization

Automatic Tax and the Kirby price inclusion policy are defaults for new Sessions, not locks on trusted per-order logic. The filter can enable or disable Automatic Tax, change inline `tax_behavior`, or supply Stripe-owned manual `tax_rates`. Stripe validates whether the final combination is supported; the plugin does not calculate tax or maintain its own manual-rate engine. Existing Stripe Price IDs remain fixed, so their Price/Product tax configuration stays in Stripe.

Some Tax Codes require a performance location, which the Panel flags with a warning. The plugin does not configure or select locations. Without one, Stripe rejects Session creation—even when Automatic Tax is disabled in a customized request that still submits such a code. A developer can supply an existing account-specific Tax Location through the filter. For example, a filter can replace an inline product's classification with Stripe's location-aware shape:

```php
$productData = &$parameters['line_items'][0]['price_data']['product_data'];
unset($productData['tax_code']);
$productData['tax_details'] = [
    'tax_code' => $eventTaxCodeId,
    'performance_location' => $eventTaxLocationId,
];
unset($productData);
```

This example assumes the first line is a Kirby-priced event, `$eventTaxCodeId` is its Stripe classification, and `$eventTaxLocationId` is a Tax Location created in Stripe. These provider-owned parameters are subject to support by your Stripe account and the pinned API version. In a mixed order, match the relevant initiating line from `$context->order()->lineItems()` instead. The plugin does not infer event locations from customer addresses, create locations, or validate country-specific category requirements. See [Checkout's product tax details](https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-tax_details).

## Validation boundaries

Every filter result passes final validation before an order or Stripe Session can be created. Validation has three boundaries:

1. Settings, products, custom fields, tax classifications, and shipping quotes are validated while the plugin builds the standard request.
2. The final request guard protects values required by the order and payment lifecycle. It also keeps customized shipping money in the order currency and limits custom fields to result types the Order snapshot can represent.
3. Stripe validates the syntax and compatibility of provider-owned parameters after trusted filters run. This includes collection and consent values, promotion behavior, Automatic Tax values, custom-field details, tax behavior, and customer-facing Shipping Rate details. A malformed or incompatible value is rejected by Stripe and the Order records a safe `creation_failed` outcome.

The protected lifecycle values are:

- one-time `payment` mode and the configured hosted or embedded UI mode;
- the exact store currency, fixed lifetime, locale, and installation identifier;
- the plugin's internal success/cancel/return routes and literal `{CHECKOUT_SESSION_ID}` placeholder;
- the order reference and private Session, PaymentIntent, and line-item metadata;
- the original line count, quantities, price source, Price IDs or inline amounts, and currencies;
- whether shipping exists, its accepted destination-country policy, ordered option identities, inline-rate shape, and private Shipping Rate metadata.

The validator also rejects options the current Order model cannot represent. These include subscriptions and setup mode, Connect transfers or fees or invoice issuers, manual capture, saved/future payment methods, adjustable quantities, optional items, Managed Payments, recovery Sessions, and server-controlled dynamic shipping updates. Provider hints such as `origin_context`, explicit customer references, dynamic payment-method controls and configurations, discounts, invoice creation, and other Stripe-owned parameters are allowed when they do not change those guarantees.

The filter cannot set `adaptive_pricing`. Configure [Adaptive Pricing](money.md#store-currency) in the Stripe Dashboard for both Checkout modes.

Checkout uses Stripe's [dynamic payment methods](https://docs.stripe.com/payments/payment-methods/dynamic-payment-methods) by default. To narrow the methods for an individual order, the filter can set `allowed_payment_method_types` or `excluded_payment_method_types`. Stripe determines which methods are compatible and validates their values. The old `payment_method_types` request parameter is rejected because Stripe [removed it from Session creation](https://docs.stripe.com/changelog/endive/2026-09-30/remove-payment-method-types-checkout-sessions). Stripe still uses that name in responses to list the available methods; it does not identify the method the buyer actually used.

Stripe remains the authority for provider parameters and payment-method-specific combinations after customization. A project can therefore use newly available Stripe values through the filter without waiting for a plugin release, but errors for those values surface only when Stripe receives the request. Passing the final local guard means the request is safe for this plugin's lifecycle; it does not mean Stripe will accept it.

Setting `payment_intent_data.receipt_email` makes Stripe send a live-mode receipt regardless of the account's normal email setting. Add it only when that behavior is intentional.

`SessionRequest` deliberately contains only Stripe-shaped scalar, list, and map data. It normalizes map order and exposes a stable `fingerprint()` without coupling project code to stripe-php request objects.
