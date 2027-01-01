# Stripe integration decisions

Use this guide when changing how the plugin works with Stripe. It distinguishes Stripe's requirements and recommendations from choices the plugin makes for Kirby stores. For setup, start with [Checkout](../docs/checkout.md) and [Stripe webhooks](../docs/webhooks.md).

## Stripe credentials

The [Stripe PHP SDK rejects whitespace in a server key](https://github.com/stripe/stripe-php/blob/v23.1.0/lib/BaseStripeClient.php#L506-L510) when constructing the client. The plugin checks this when resolving the key so Diagnostics and Panel actions can report the same error before a client is needed. Housekeeping can then continue local cleanup if a Session lookup fails.

[Stripe reserves secret and restricted keys for server-side use](https://docs.stripe.com/keys). Embedded Checkout passes a key to Stripe.js, so the plugin rejects an empty or unrecognized publishable key, a known mode mismatch, whitespace and embedded private credentials. Diagnostics reports the problem without displaying the key. Hosted Checkout never sends a key to the browser.

The plugin rejects public keys in the server key and [webhook signing secret](https://docs.stripe.com/events/manage-webhook-endpoints#check-the-endpoint-secret) settings. A public value cannot safely authenticate a webhook.

## Starting and resuming Checkout

Stripe [recommends a new Checkout Session for each payment attempt](https://docs.stripe.com/api/checkout/sessions). The plugin decides which submissions belong to the same purchase. For example, a double-click can send two HTTP requests for one purchase.

The plugin saves one Order before requesting a Session. This gives the browser, Stripe and incoming webhooks a stable reference even if the response never reaches the customer. Hosted and Embedded Checkout share this flow.

| What happened? | What the plugin does today |
| --- | --- |
| The customer repeats the selection accepted by the submitted token | Uses the same authorized attempt and Order. |
| The connection drops during Session creation | Uses the saved request and key if the same attempt can safely retry. |
| The customer returns from a bank while Embedded Checkout is still open | Lets the original browser resume the existing Session. |
| The store changes Checkout mode during a protected retry or resume | Rejects the incompatible action without issuing a fresh token. Other forms can use the new mode. |
| The customer submits a separately issued Cart or Direct form | Starts an independent purchase, even with identical items. |
| A webhook completes an unchanged Cart before another form is submitted | Clears the matching Cart and rejects the stale submission before contacting Stripe. |

The plugin uses the authorized attempt token to identify a purchase. The Cart revision tells the plugin whether the customer’s selections are still current. Two forms can share a revision and create separate payable Sessions, so a retry must preserve its original token. See [browser ownership and lifetime](../docs/checkout.md#browser-ownership-and-lifetime).

For Direct Checkout, the plugin treats a changed selection on an eligible form as a new payment attempt. The server issues a fresh token for a separate Order, idempotency key and Checkout Session. The original token still identifies its original purchase. Stripe recommends a new Session per payment attempt. Defining an attempt by the submitted token and customer choices is a plugin decision.

An Order can still show an open Checkout while a completion webhook is in transit. Before accepting a changed selection on that form, the plugin [retrieves the original Session](https://docs.stripe.com/api/checkout/sessions/retrieve) and verifies it against the saved purchase. Only a matching [Session status](https://docs.stripe.com/api/checkout/sessions/object#checkout_session_object-status) of `open` or `expired` permits the change. A failed lookup or a completed Session blocks it, even if payment is still pending. If the Order already records expiry or definitive creation rejection, no lookup is necessary.

The plugin stores no link between the two attempts. Submitting the changed selection again with the original token can create another payable Session, including after a lost response. A Hosted form error can return the new token and Embedded Checkout can resume it on return. A JSON error cannot offer a safe retry with the old token.

## Retrying a request after a lost response

Stripe's [network error guidance](https://docs.stripe.com/error-low-level) calls for retrying the original operation with the same parameters and idempotency key. For API v1, Stripe can [remove keys once they are at least 24 hours old](https://docs.stripe.com/api/idempotent_requests). Reusing a removed key can create a new resource.

The plugin saves the exact Session request, API version and idempotency key on the Order. If a Session ID is already known, the plugin retrieves the open Session. Otherwise, an eligible retry replays the saved request without repricing products, quoting shipping or running request customization again.

The plugin stops creation retries **23 hours after the Order was created**. This leaves an hour of margin. Reaching the deadline says nothing about whether Stripe received the request.

Stripe's [retry directive](https://docs.stripe.com/error-low-level#should-retry) applies to the failed request. The plugin decides separately whether a Hosted form can offer a replacement. A definitive creation failure or a verified [expired Session](https://docs.stripe.com/api/checkout/sessions/object#checkout_session_object-status) permits a fresh attempt. A failed lookup or a rejected replay of an uncertain creation leaves the original purchase unresolved.

Stripe advises [checking that an earlier POST did not succeed and is no longer running](https://docs.stripe.com/error-low-level#post-requests) before switching keys. Before replaying a `creating` Order, the plugin records `creation_uncertain` under the existing Order lock and releases it before contacting Stripe. The plugin does not count in-flight requests, so even two rejections leave the attempt unresolved.

For example, if the customer submitted a €16 item and the merchant later changed its price to €19, recovery uses the saved €16 request. A new purchase uses current pricing. See [creation and safe retries](../docs/session-requests.md#creation-and-safe-retries).

## Leaving Checkout and Session expiry

Stripe allows a [Session lifetime of 30 minutes to 24 hours](https://docs.stripe.com/api/checkout/sessions/create) and supports [explicitly expiring an open Session](https://docs.stripe.com/api/checkout/sessions/expire).

The plugin sets a fixed expiry 24 hours after the Order was created. Leaving Checkout, using the Hosted back button or editing the Cart does not expire an open Session. The customer may still be using it. If two independent Sessions are open, both can be paid.

An earlier Checkout completing must leave a newer Cart revision intact.

## Cleanup after uncertain creation

Stripe recommends [reconciling an uncertain request](https://docs.stripe.com/error-low-level#post-requests). Always save the Session ID before exposing a Hosted redirect URL or Embedded client secret. This lets housekeeping [remove abandoned attempts](../docs/orders.md#retention-policy) after the fixed [Session expiry deadline](https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-expires_at) without listing Sessions across the account.

A missing ID does not prove that Stripe rejected the request. Preserve Orders with unresolved events, use a unique Session ID from a verified Checkout event for direct reconciliation and recheck eligibility under the Order lock before deletion.

## Webhooks and reconciliation

Stripe [requires the original request body for signature verification](https://docs.stripe.com/webhooks/signature). Deliveries can [arrive out of order](https://docs.stripe.com/webhooks#event-ordering) or [repeat](https://docs.stripe.com/webhooks#handle-duplicate-events).

The plugin verifies the signature with the endpoint signing secret and the Stripe SDK. It uses [server credentials for API reads](https://docs.stripe.com/api/authentication). Manual sync and housekeeping recovery read Stripe directly, so they need no signing secret. All three workflows work independently of the browser key.

The plugin correlates supported events with an existing Order and retrieves current Stripe data. It records processed Event IDs and checks for actual state changes before dispatching lifecycle hooks. This prevents a late event from undoing a newer payment result and a repeated delivery from triggering the same work again.

Stripe [requires a prompt successful response](https://docs.stripe.com/webhooks#quickly-return-a-2xx-response) before work that could time out. The plugin reconciles synchronously. For a new event that changes an Order, it saves the change before acknowledging delivery because there is no durable background queue to finish the work later. This adds latency and can lead to redelivery if the request times out.

Keep [lifecycle hooks](../docs/orders.md#lifecycle-hooks) short and make external actions safe to repeat. A failed hook has its own retry path after the Order is saved.

See [processing and acknowledgments](../docs/webhooks.md#processing-and-acknowledgments) for response codes and Stripe redelivery.

## Adaptive Pricing

Stripe reports Checkout Session and PaymentIntent amounts in the integration currency for [Hosted](https://docs.stripe.com/payments/currencies/localize-prices/adaptive-pricing?payment-ui=stripe-hosted) and [Embedded Checkout](https://docs.stripe.com/payments/currencies/localize-prices/adaptive-pricing?payment-ui=embedded-page). When a customer pays in another currency, Stripe reports the local amount and currency separately in `presentment_details`.

Reconcile the Order and payment in the [store currency](../docs/money.md#store-currency). To keep both Checkout modes on the same Dashboard setting, the plugin omits `adaptive_pricing` from Session creation and rejects per-Session overrides in the request filter.

## Checkout completion and delayed payments

Stripe's [fulfillment guidance](https://docs.stripe.com/checkout/fulfillment?ui=full-page) calls for checking payment status, handling repeated notifications and using webhooks even when the customer never returns. Some payment methods settle after Checkout completes.

Stripe [recommends triggering fulfillment on the landing page](https://docs.stripe.com/checkout/fulfillment?ui=full-page#trigger-fulfillment-on-your-landing-page) in case the webhook is delayed. For [Embedded Checkout returns](https://docs.stripe.com/payments/checkout/custom-success-page?payment-ui=embedded-page), the Session status determines whether the customer can resume Checkout.

The plugin keeps [Checkout and payment states](../docs/orders.md#separate-states) separate. The redirect itself proves nothing about payment. The browser return skips the Stripe lookup when the matching Order is already paid or requires no payment. Webhooks and manual sync can still refresh later details such as an invoice.

Other browser returns use the same reconciliation loop as webhooks. If a concurrent Order update invalidates a Stripe read, the plugin reloads the Order and reads Stripe again. This lets a customer see current payment instructions, such as a Multibanco reference, which the saved Payment omits. The plugin limits retries to two per reconciliation and never polls for payment to settle.

For example, a completed Checkout with a pending bank payment can clear the unchanged Cart. Wait for the confirmed payment outcome before shipping. A later asynchronous success or failure updates the same Order. For a completed zero-total Checkout, no payment is required.

## Refunds and disputes

Stripe allows [multiple refunds against a payment](https://docs.stripe.com/refunds). A [dispute](https://docs.stripe.com/disputes) follows a separate process initiated through the customer's payment provider.

The plugin keeps the original payment result and tracks [refunds](../docs/orders.md#refund-facts) and [disputes](../docs/orders.md#dispute-facts) separately by Stripe ID. This preserves partial refunds and dispute outcomes without counting a disputed amount as money refunded to the customer.

Issue refunds and respond to disputes in Stripe. Subscribe to the corresponding [webhook events](../docs/webhooks.md#configure-stripe) for automatic updates. [Manual reconciliation](../docs/orders.md#manual-reconciliation) can refresh both collections even without those subscriptions.

## Deciding where validation belongs

Stripe [validates API parameters](https://docs.stripe.com/api/errors) and determines which [dynamic payment methods](https://docs.stripe.com/payments/payment-methods/dynamic-payment-methods) are eligible. The plugin leaves those decisions to Stripe by default.

Stripe's 500-character limit applies to [Stripe metadata values](https://docs.stripe.com/api/metadata). The plugin stores Product metadata locally and sends separate line identifiers to Stripe. For inline prices, Stripe validates the [Product name](https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-name) after the plugin appends the selected values.

The Panel uses the cached [Tax Code catalogue](https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior) for selection and warnings. Checkout submits the selected code to Stripe even when the cache is empty. A [missing resource](https://docs.stripe.com/error-codes#resource_missing) when retrieving a specific Price makes that product unavailable. Temporary lookup failures remain retryable.

The plugin checks the facts it needs to keep the Order accurate. For example, a request customization may narrow payment methods, but it cannot change the accepted quantity or remove the Order reference. Stripe could accept such a request even though the resulting Session would no longer match the Order.

When adding a check, identify the supported input or response that would break a plugin guarantee. Check what Kirby, the SDK and Stripe already enforce, then validate any remaining requirement at the boundary that owns it. See [request validation boundaries](../docs/session-requests.md#validation-boundaries).
