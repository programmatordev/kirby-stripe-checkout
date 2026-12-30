# Checkout bootstrap and submission

`checkout()` prepares private submission data for one browser checkout action. It creates no Order or Stripe resource and does not resolve products, prices or shipping quotes.

Bootstrap, hosted form submission, JSON submission, hosted success/cancellation, embedded return, embedded Session resume and deferred Cart clearing after webhook-only completion are available now.

```php
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;

$checkoutBootstrap = $site->stripeCheckout()->checkout();

// For a purchase supplied directly rather than through the cart:
$directCheckoutBootstrap = $site->stripeCheckout()->checkout(CheckoutSource::Direct);
```

The default source is `CheckoutSource::Cart`. Cart bootstrap requires an enabled Cart. Direct works with the Cart disabled.

Within a request, `cart()` and `checkout()` use the same Cart identity and revision in either call order, even for an empty Cart. If another tab changes the Cart while the page renders, submission rejects the stale revision. After changing the Cart in your own code, call `checkout()` again to prepare a form for the updated selections.

Configure the store currency, Stripe secret key and webhook signing secret before starting a purchase. Embedded mode also requires a [publishable key](configuration.md) that matches the server key's mode. The plugin checks these requirements when issuing a new form and again before accepting a new purchase, including a changed Direct selection. If a required setting is missing, `checkout()` throws `ConfigurationException` without issuing an attempt. A disabled Cart throws `CheckoutInputException` with `CheckoutErrorCode::CART_DISABLED` for Cart forms. Direct Checkout works independently of the Cart switch.

Set the [destinations for your Checkout mode](configuration.md#store-settings) before accepting purchases. The plugin checks them on submission when preparing a new Order. Retries and browser returns use the URLs saved on the original Order.

Keep Kirby's content UUIDs enabled (the default). Cart and Direct Checkout use them to identify orders and signed-in customers. If `content.uuid` is `false`, `checkout()` throws a `ConfigurationException` for that option, even for guests. Diagnostics also reports the problem.

## Independent forms on one page

A Cart form and a Direct form can share a page without extra configuration. When several independent forms use the same source, give each a stable `formId` so only the intended form receives its Hosted error or resumes its Embedded Session.

```php
$stripeCheckout = $site->stripeCheckout();
$featured = $stripeCheckout->checkout(CheckoutSource::Direct, formId: 'featured');
$sidebar = $stripeCheckout->checkout(CheckoutSource::Direct, formId: 'sidebar');
```

Use the same ID when rendering the form again. For a product list, `$product->reference()` works if each product appears once. An omitted or empty ID identifies the default form. Forms with the same source and ID share the same recovery target.

The ID stays in the browser's Kirby session. Keep submitting the usual `submissionData()` and product selections. Each independent form still gets its own attempt token. Reusing an ID on a normal page load does not resume a purchase.

## Returned data

`CheckoutBootstrap` is immutable and exposes:

| Method | Value |
| --- | --- |
| `uiMode()` | Configured `UiMode` enum |
| `checkoutSource()` | Requested `CheckoutSource` enum |
| `actionUrl()` | Absolute, language-aware `/stripe-checkout/checkout` POST URL |
| `submissionData()` | Form/JSON fields to retain together for this action |
| `publishableKey()` | Embedded publishable key; `null` for hosted mode |
| `error()` | Safe `CheckoutError` after a hosted form failure; otherwise `null` |
| `canSubmit()` | Optional hint for hiding or disabling a blocked form. The server checks every submission independently. |
| `isResuming()` | True only for the form resuming a verified open Embedded Session |
| `toArray()` | `uiMode`, `source`, `actionUrl`, `submissionData`, embedded-only `publishableKey`, an error when present, `canSubmit: false` when blocked and `isResuming: true` when resuming |

JSON serialization returns the same data as `toArray()`.

Submission fields are `csrf`, `source`, `attemptToken`, and, for Cart, `revision`. Direct does not include a revision. Retain the issued fields together; do not fetch a fresh revision to submit an older form. For JSON submission, the CSRF value belongs in `X-CSRF`, with the remaining submission fields in the body. Escape values when rendering them into HTML.

For both Cart and Direct Checkout, the attempt token identifies the purchase. Repeating the selection accepted by that token lets the plugin recover the saved Order and Stripe Checkout Session.

Two independently issued forms can create separate Orders and Sessions, even when both tabs show the same unchanged Cart. Each new purchase uses current prices. Starting another Checkout leaves an earlier open Session payable, so the customer could pay both. Once the plugin observes [completion of that Cart](#browser-returns), it rejects a stale form before creating another Order.

After a Hosted form failure, a matching Direct purchase can include the exact normalized `items` and optional `shippingCountry` to render unchanged. If a store currency change blocks recovery, the form keeps the original action because the existing Session may still be payable. Before acceptance, validation errors leave the original token and editable controls available for corrections.

Use `$product->reference()` for every Direct item. The built-in resolver returns a Kirby Page UUID such as `page://abc123`. A custom resolver can return a stable identifier such as an ERP SKU and must accept that identifier on subsequent lookups. Page paths and other aliases still work for catalogue lookup and Cart additions, but submitting an alias to Direct Checkout returns `selection.invalid`.

Direct Checkout combines quantities for identical references and option selections in the order they first appear. Changing the order of option keys makes no difference. Changing a product, option, combined quantity, line order or shipping country changes the selection.

For example, a shopper can go back from Stripe, change the quantity from two to three and submit the same form. If the original Order still shows an open Checkout, the plugin checks the Session with Stripe first. A confirmed open or expired Session allows a separate purchase with a fresh token. The same applies if Stripe definitively rejected the original creation request.

The plugin blocks the change if Checkout is complete, creation is unresolved, the Order is missing or the Session cannot be verified. Before the first selection is accepted, the shopper can still correct the form using its original token.

**The original token still belongs to the original selection.** Repeating the changed selection with that old token can create another Order and payable Session, even if the previous response was lost. Avoid automatic resubmission. Apply any updated submission fields from a JSON response before redirecting or mounting Checkout. Use the submission data returned with a Hosted form error or an Embedded return when available.

The action URL targets the plugin's fixed, language-aware POST endpoint. Route registration itself opens no session and performs no Stripe operation.

## Hosted form submission

A normal form posts to `actionUrl()`. Successful creation responds with `303` directly to the validated Stripe Checkout URL. When the plugin can safely redirect after a failure, it sends a `303` back to the initiating page. Call `checkout()` there to display the error.

The browser follows the redirect with a new GET request, so the template cannot read the original POST values. For example, if a Direct Checkout form is missing a shipping country, `checkout()` keeps the attempt token, but the quantity and options return to the template's defaults unless your storefront preserves them. Submitting with JavaScript lets you display the error without reloading the form.

For a Cart checkout, render the issued submission data directly. The optional `stripe-checkout/submission-fields` snippet renders only the hidden fields; the project retains the form, button, error presentation and JavaScript:

```php
<?php
$checkoutBootstrap = $site->stripeCheckout()->checkout();
?>

<?php if ($error = $checkoutBootstrap->error()): ?>
    <p><?= esc($error->message()) ?></p>
<?php endif ?>

<form action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>" method="post">
    <?php snippet('stripe-checkout/submission-fields', [
        'checkoutBootstrap' => $checkoutBootstrap,
    ]) ?>

    <button type="submit" <?= $checkoutBootstrap->canSubmit() ? '' : 'disabled' ?>>Checkout</button>
</form>
```

Disabling a blocked form is optional. Keep the error visible and the Cart controls available. When the shopper edits the Cart, render Checkout with the new Cart revision and its own submission data.

The snippet is a convenience, not a checkout dependency. A project can render the Cart fields itself:

```php
<form action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>" method="post">
    <?php foreach ($checkoutBootstrap->submissionData() as $name => $value): ?>
        <input
            type="hidden"
            name="<?= esc($name, 'attr') ?>"
            value="<?= esc($value, 'attr') ?>"
        >
    <?php endforeach ?>

    <button type="submit">Checkout</button>
</form>
```

That direct loop is sufficient for Cart submission data, whose values are scalar. Direct forms also submit nested `items[index][reference]`, optional `items[index][quantity]`, optional `items[index][options][optionId]`, and optional `shippingCountry`. The optional snippet renders those nested names correctly. A custom Direct renderer must recursively preserve the same bracketed names and values. When returned `submissionData()` contains `items`, render those values unchanged: the plugin retained them because starting a fresh action could duplicate or abandon an existing Session attempt.

`CheckoutError` exposes `code()`, translated `message()` and `retryable()`. The initiating template displays the error after a redirect.

### When a form cannot safely redirect

If Checkout cannot verify the form, load the required configuration or save its result, the POST response keeps the original HTTP status and displays a translated message with a link to the site's home page in the current language. This can happen when a session expires or the Cart changes before submission. Checkout never uses a submitted URL or the Referer header as a return destination.

No setup is required. To match your site design, copy [the bundled error snippet](../snippets/error.php) to `site/snippets/stripe-checkout/error.php`. Kirby renders it as the entire HTML response. It receives `$error` (a `CheckoutError`). Use `esc($error->message())` to display the message and `site()->url()` for the localized home link. You can [translate the link label](translations.md) with `checkout.returnToStore`. The snippet runs on the POST endpoint, so avoid resubmitting the form or starting another Checkout from it.

## Browser returns

Hosted success and Embedded return navigation pass through fixed, language-aware plugin routes. Browser navigation itself is never payment proof.

When the matching Order already records `paid` or `no_payment_required`, the return uses that confirmation without contacting Stripe. Otherwise, the plugin retrieves the current Checkout Session and applies the same guarded Order update used by webhooks. It never waits for payment to settle.

If a concurrent Order update invalidates the Stripe response, the plugin discards it and retrieves fresh details, including any payment instructions. The plugin allows up to two retries. If all three reads conflict, the result is unavailable. A pending payment alone never triggers a retry.

A complete Session redirects to the saved `successDestination`, including when an asynchronous payment remains pending. An embedded open or expired Session redirects to `returnDestination`. When the same browser still owns the attempt and the destination is on the Kirby site, its template can consume the result:

```php
<?php
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;

$stripeCheckout = $site->stripeCheckout();
$checkoutResult = $stripeCheckout->checkoutResult();
?>

<?php if ($checkoutResult?->reason() === CheckoutResultReason::HostedSuccess): ?>
    <!-- Inspect checkoutStatus() and paymentStatus() before choosing the message. -->
<?php elseif ($checkoutResult?->reason() === CheckoutResultReason::EmbeddedReturn): ?>
    <!-- Present the current embedded Checkout result. -->
<?php endif ?>

<?php if ($nextAction = $checkoutResult?->payment()?->nextAction()): ?>
    <!-- Present the provider action that fits your store and payment methods. -->
<?php endif ?>
```

`reason()` describes the route used, while `checkoutStatus()` and `paymentStatus()` expose the reconciled facts. `payment()` returns the current typed payment facts when the Order has them. A complete Checkout may still have `PaymentStatus::Pending`; fulfillment must follow authoritative payment state and lifecycle hooks. A temporary provider read or correlation failure can produce a result whose `isAvailable()` is false and whose Order, payment and status methods return `null`.

`resumableCheckoutSource()` returns the required Cart or Direct source only while an embedded Checkout can resume. It returns `null` for unavailable, completed, expired, hosted and otherwise non-resumable results.

The meaningful status combinations are:

| Checkout status | Payment status | Meaning |
| --- | --- | --- |
| `creating`, `creation_uncertain` or `creation_failed` | `unpaid` | The plugin has not confirmed an open Stripe Checkout Session. |
| `open` | `unpaid` | The Checkout Session can potentially still be completed. |
| `expired` | `unpaid` | The Checkout Session expired before completion. |
| `complete` | `pending` | Checkout completed, but an asynchronous payment is still processing. |
| `complete` | `paid` | Stripe confirmed payment. |
| `complete` | `no_payment_required` | Checkout completed with no payment to collect. |
| `complete` | `failed` | Checkout completed, but the associated payment definitively failed. |

`CheckoutStatus::Complete` therefore describes completion of the Checkout flow, not proof that funds have settled. Use `paymentStatus()` when deciding what to present or fulfill, and keep webhooks authoritative for later payment changes.

When the return-time provider read includes `next_action`, the one-time result attaches it to `payment()` for the destination template. The action keeps Stripe's original type and active detail branch; inspect `type()` before using `details()`. A pending payment does not necessarily require customer action, so `nextAction()` can be `null`. The plugin discards the result action if Checkout expires, or if a later webhook or reconciliation makes the payment terminal or replaces its PaymentIntent before the template consumes it.

This action copy follows the result's same-browser, same-destination, one-use and 15-minute limits. It is private provider data and can expire sooner at Stripe. Do not expose its complete details in public logs or analytics, and do not treat it as payment proof. The permanent Order keeps only canonical payment facts; longer-lived server-side handling uses the `payment.requiresAction` lifecycle event described in [Orders](orders.md#payment-facts-and-actions).

Every browser result reference is bound to its native session and destination, expires after 15 minutes and is consumed once. Destination matching ignores hostname case and a trailing slash. Path case and the destination's query parameters still matter.

Templates and snippets can read the same result throughout the request while the original customer is active. During temporary impersonation of another user, `checkoutResult()` returns `null`. The original customer can still access the result when impersonation ends.

An authoritative complete return clears only the unchanged Cart from the initiating browser. A changed Cart, Direct Checkout, missing browser binding, open or expired Session or unavailable result leaves the Cart intact. The plugin can still reconcile an Order without a browser binding, but that request cannot expose an Order result or clear browser state. External destinations receive no result reference. A matching local Cart may still be cleared after authoritative completion.

If a webhook completes Checkout and the browser never follows the return URL, the plugin checks the accepted attempt against the local Order on first Cart access and each fresh Cart submission. It also checks before a Cart change if the [active user has changed](cart.md#session-behavior-and-disabling). It clears only the unchanged Cart for the same browser and actor. Direct Checkout never clears the Cart.

For example, the customer opens two Cart forms and completes Checkout in the first tab. If submitting the second form triggers the deferred clear, the plugin rejects the submission with `checkout.attempt_closed` without creating another Order or calling Stripe. JSON returns HTTP 409 with `canSubmit: false` for that form. Hosted forms redirect back with the error, and the shopper can start a new Cart.

This also applies when the tabs use different languages. If the Cart has already been cleared or edited, the revision check rejects the stale form. JSON returns HTTP 409 with `checkout.attempt_conflict` and `canSubmit: false`. After refreshing the Cart, call `checkout()` again to render the form with fresh submission data.

If two submissions use the same attempt and one completes Checkout while the other is still validating, a verified completion takes precedence over the validation error only when the selections match. The matching submission receives `checkout.attempt_closed` with the [translatable](translations.md) message `checkout.already_completed`. Checkout completion alone does not confirm payment.

Embedded resume is intended for a customer who leaves Embedded Checkout for an external payment step and returns without completing Checkout. For example, a bank authorization may be cancelled or fail while the Stripe Checkout Session remains open. The return destination can then mount that same Session again so the customer can retry or choose another payment method without creating another Order or Session.

On a page that already renders the original form, use the usual `checkout()` call with the same source and optional ID. To resume automatically without starting a new purchase on page load, check that form's `$checkoutBootstrap->isResuming()` first.

If the store switches between Hosted and Embedded while a purchase is in progress, rendering its protected retry or resume throws `CheckoutInputException` with `CheckoutErrorCode::ATTEMPT_CONFLICT`. This prevents a second Order. Independent forms can still start purchases in the new mode.

A dedicated return page can get both the source and the optional ID from the result.

```php
<?php
$stripeCheckout = $site->stripeCheckout();
$checkoutResult = $stripeCheckout->checkoutResult();

if (($checkoutSource = $checkoutResult?->resumableCheckoutSource()) !== null) {
    $checkoutBootstrap = $stripeCheckout->checkout($checkoutSource, formId: $checkoutResult->resumableFormId());

    // Use the normal embedded JSON integration with this bootstrap.
}
```

Submit the returned bootstrap through the ordinary embedded JSON flow. The endpoint recognizes the accepted action, retrieves the existing Session and returns its current `data.clientSecret`; the frontend uses that secret to mount Embedded Checkout as usual. There is no separate resume endpoint or frontend submission format.

Direct checkout reuses the accepted canonical items and shipping country. Cart checkout requires the same Cart identity and revision. A completed return should present completion, and an expired return should present expiration or an explicit new-checkout action.

If the response is lost, let the customer retry with the same submission data only when the token still belongs to that selection. If the customer changed a Direct selection after the original purchase was accepted, the server may have issued a new token. Resubmitting those changes with the old token can create another Order and payable Session.

If the Cart changed before a resumable return is rendered, `checkout()` throws `CheckoutInputException` with `CheckoutErrorCode::ATTEMPT_CONFLICT`. Present a separate action that starts again from the current Cart; the plugin does not silently replace the resume with a fresh Order or Session.

## Hosted cancellation

Stripe's hosted back action returns through the fixed plugin cancel route and redirects to the saved `cancelDestination`. When that destination is on the Kirby site and the same browser still owns the attempt, its template can consume the result:

```php
<?php
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResultReason;

$stripeCheckout = $site->stripeCheckout();
$checkoutResult = $stripeCheckout->checkoutResult();
?>

<?php if ($checkoutResult?->reason() === CheckoutResultReason::HostedCancel): ?>
    <!-- Render the project's cancellation message or action here. -->
<?php endif ?>
```

An available cancellation result exposes the protected Order Page through `order()` and its current local `checkoutStatus()` and `paymentStatus()`. It can expose existing canonical facts through `payment()`, but never a return-time payment action. The navigation reason does not claim Checkout completion or payment success. `resumableCheckoutSource()` is always `null` for hosted cancellation.

Cancellation performs no Stripe read or mutation, does not change the Order, and does not clear the Cart. The result reference is native-session-bound, expires after 15 minutes and is consumed once. Keep the same `$stripeCheckout` object when reading it more than once in one template; that object memoizes the consumed result. External cancellation destinations receive no result reference because they cannot read the Kirby session API.

## JavaScript submission

Request encoding and response negotiation are independent. JavaScript can submit the native form fields as `application/x-www-form-urlencoded` while requesting an `application/json` response. This lets the browser and PHP preserve nested Direct field names without reconstructing them in JavaScript:

```js
const response = await fetch(form.action, {
  method: "POST",
  headers: { Accept: "application/json" },
  body: new URLSearchParams(new FormData(form))
});
const result = await response.json();

// Keep the form up to date before displaying an error, redirecting or mounting Checkout.
for (const [name, value] of Object.entries(result.submissionData ?? {})) {
  form.elements.namedItem(name).value = value;
}
```

The form's `csrf` field remains in that encoded body. A client may instead submit JSON to the issued `actionUrl`; retain the native browser session cookie, put `csrf` in the `X-CSRF` header and send the remaining issued fields in the body. Cart selections and shipping country come from the saved cart; do not add replacement `items` or `shippingCountry` fields to Cart submissions.

Direct submissions additionally require an `items` list. Each item accepts `reference`, optional integer `quantity` (default `1`) and optional `options` object using the same option/value identifiers as Cart. Physical Direct purchases need a supported `shippingCountry`. Review and select that country before submitting. Unknown fields, prices, destination URLs and other server-controlled Checkout fields are rejected.

The repository development store demonstrates Direct Checkout from product pages in both UI modes. Hosted mode keeps JavaScript and native-form controls side by side; embedded mode submits the selected product before mounting Stripe. These are test fixtures rather than a required storefront or theme integration.

For Kirby-priced products with selected options, Checkout identifies the chosen variant in the customer-visible Product name, for example `Poster (Printed / Portuguese)`. The values use the frozen localized Order snapshot and follow the configured option order. Products backed by an existing Stripe Price keep their Stripe Product presentation; give those Products distinct customer-facing names in Stripe when their variants need to be distinguishable in Checkout.

Serialize `$checkoutBootstrap` into private, escaped page data and use that value as `checkoutBootstrap`. Add the customer's selections only for a fresh Direct form. If `submissionData` already contains `items`, send it unchanged, even when it has no `shippingCountry`.

```js
const { csrf, ...submissionData } = checkoutBootstrap.submissionData;

if (submissionData.source === "direct" && !submissionData.items) {
  submissionData.items = [{ reference: "page://your-product-uuid", quantity: 2 }];
  submissionData.shippingCountry = "PT";
}

const response = await fetch(checkoutBootstrap.actionUrl, {
  method: "POST",
  credentials: "same-origin",
  headers: {
    "Accept": "application/json",
    "Content-Type": "application/json",
    "X-CSRF": csrf
  },
  body: JSON.stringify(submissionData)
});
const result = await response.json();

Object.assign(checkoutBootstrap.submissionData, result.submissionData);

if (result.ok && result.data.uiMode === "hosted") {
  window.location.assign(result.data.redirectUrl);
}
```

Keep the updated submission for the next deliberate submit. Both success and error responses can include a top-level `submissionData` object containing only changed fields. For example, after a quantity change the server can return a new `attemptToken`. Merge it into the submitted data, or update the corresponding hidden input if you read the form on each submit. When the property is absent, keep the existing fields.

When `ok` is false, display the safe `error.message`. You can disable the submitted form when `result.canSubmit === false`. A validation error can have `retryable: false` and still allow the shopper to correct the input. If no response arrives, keep the current fields and avoid automatic resubmission.

Embedded success supplies `data.clientSecret` for Stripe.js instead of a redirect URL. The bootstrap's publishable key is the browser key. Never send the server key to the browser. An eligible Embedded return uses this same submission contract to retrieve the existing Session's current client secret.

A successful Hosted response with an unchanged token looks like this.

```json
{"ok":true,"data":{"uiMode":"hosted","redirectUrl":"https://checkout.stripe.com/..."}}
```

An Embedded response can also include updated submission fields when the shopper changes a Direct selection.

```json
{"ok":true,"data":{"uiMode":"embedded","clientSecret":"..."},"submissionData":{"attemptToken":"..."}}
```

A newly created Session returns `201`. A successful recovery returns `200` and uses the same Order. Presentation is available only to the initiating browser with matching actor, language, Cart and purchase context. An `attemptToken` contains the encoded Order UUID. Treat the token as opaque and submit it unchanged. Responses omit the saved Stripe request.

Once the Order and its Stripe request are saved, an unchanged submission uses those saved facts even if the price, stock or product listing changes. Recovery skips product resolution, purchase hooks, Stripe Price lookups, shipping quotes and request customization. If the Order has an open Session, the plugin retrieves it so the shopper can resume Checkout. If creation is still uncertain and a replay is allowed, the plugin sends the saved request with the original idempotency key. Before an Order exists, a repeated submission still goes through purchase checks.

Recovery still checks the original server credential, currency and Checkout mode. A missing webhook signing secret or a broken shipping configuration can stop new purchases while an existing purchase remains recoverable. Rendering Embedded Checkout still requires a valid publishable key for Stripe.js.

If the plugin cannot read a previously saved Order, it returns `persistence.order_unavailable` and keeps the original action. Once the Order is available again, the shopper can retry the same submission. The original deadline for replaying Session creation still applies.

Failures contain `ok: false` and `error.code`, translated `error.message` and independent `error.retryable`. Hosted forms and JSON use the same recovery decision. If another request has already recorded Checkout completion or ruled out retrying an uncertain creation, a late validation failure reports `retryable: false`. Never treat an error response as a payment result.

| HTTP status | Meaning |
| --- | --- |
| `400` | Malformed body, unknown field or invalid selection. Correct the input. |
| `403` | Invalid CSRF or Origin/Referer context. Return to the store and review the purchase. |
| `405` / `406` | Unsupported method or requested response representation. |
| `415` | Unsupported request media type. Send JSON with `application/json`. |
| `409` | Stale or closed action, changed purchase/configuration, unavailable product, shipping input that needs review, or expired uncertain retry. |
| `422` | `checkout.preparation_failed` — the store couldn’t prepare the order. |
| `503` | Missing Stripe secret key, invalid Settings, unavailable storage or a temporary product/Session dependency. |
| `502` | Definitive Stripe rejection or unverifiable Session facts. |
| `202` | Session creation is uncertain. Display the error, apply any updated submission fields and wait for the shopper to act. |
| `500` | Unexpected local failure. Contact the store before trying again. |

Hosted forms and JSON use `checkout.preparation_failed` when the store supplies an invalid price, fails to build a shipping quote or order number, or cannot customize the Session request. You can [override the message](translations.md) with the same key. PHP exceptions retain their specific error codes and, where available, the affected parameter path.

For example, if the `purchase.price` hook returns a string such as `'8.00'`, JSON reports `422 checkout.preparation_failed`. If a price lookup throws an unexpected exception, JSON reports `503 product.resolution_unavailable`.

If the first submission returns `shipping.country_required` or `shipping.unavailable`, let the shopper correct the destination. Direct Checkout can submit the corrected country with the same attempt token. For Cart Checkout, update the Cart's shipping country and use the new revision and submission data.

If Stripe Session creation is uncertain, the JSON response includes `checkout.session_uncertain`. When the server accepted a changed Direct selection, the returned `submissionData` identifies that purchase even if creation timed out. Hosted forms receive the error through `CheckoutBootstrap::error()`. Replaying the saved request with its original idempotency key does not extend the deadline. `checkout.attempt_retry_expired` retains the unresolved Order and requires store guidance.

If the server key is missing or a new purchase lacks a required setting, Checkout returns `503` without issuing a new attempt. Hosted forms use the [error snippet](#when-a-form-cannot-safely-redirect) when configuration prevents a safe redirect. After restoring the configuration, resubmit the original form.

If Stripe definitively rejects the initial Session creation request or rejects a lookup, JSON returns `502` with `checkout.session_rejected`. Hosted forms show the same translated message after redirecting back.

If the initial request times out and Stripe rejects a retry, the original request may still have succeeded. While that outcome remains unknown, JSON returns `202` with `checkout.session_uncertain` and the plugin keeps the original attempt.

When resuming an existing Session, a temporary failure to retrieve the Session returns `503` with `checkout.session_unavailable`. A completed or expired Session returns `409 checkout.attempt_closed` even if its webhook has not updated the local Order yet. The [translation key](translations.md) is `checkout.already_completed` for verified completion and `checkout.session_expired` for verified expiry. Other closed attempts use `checkout.attempt_closed`. This read does not change payment state.

For Hosted forms, render the submission data returned by `checkout()` after the redirect. A definitive creation failure or confirmed Session expiry gives the shopper a fresh attempt if the browser has [room for one](#browser-ownership-and-lifetime). After a completed Session, failed lookup, mismatched Session or elapsed creation retry window, the form keeps the original token while the browser context and any Cart revision still match. For example, once the store restores access to Stripe after a failed lookup, submitting the unchanged form retrieves the original Session.

If a webhook has confirmed completion before the request first loads the Cart, the plugin clears the matching Cart and `checkout()` issues a fresh token for the empty Cart. An edited Cart keeps its contents and receives a token for its current revision.

Known errors expose no raw callback/provider details. All endpoint responses are private/no-store and use `Referrer-Policy: no-referrer`, with no permissive CORS. Treat authorized URLs and client secrets as ephemeral private values; do not persist them in content, session state, analytics or logs.

Only Hosted Checkout supports HTML responses. Embedded Checkout returns `406` when the browser requests HTML. It accepts both form-encoded and JSON request bodies with `Accept: application/json`. Both modes use the same safe error mapping.

## Browser ownership and lifetime

Bootstrap uses ordinary Kirby sessions and Kirby's CSRF token. It does not replace or extend the configured native session lifetime or timeout. Preserve the browser's session cookie when submitting.

A fresh bootstrap issues a new action. A Hosted error or an Embedded return can restore an existing action. Keep the same issued action for duplicate submissions or retries. The plugin checks the token against browser state, including the actor, source, UI mode, language and, for Cart, saved identity and revision.

If a shopper signs in, signs out or switches accounts in another tab, Checkout rejects the old form even if the Cart hasn't changed. The Cart stays in the browser session. Returning to the store gives the shopper a fresh form. Display the error without automatically resubmitting the purchase or refreshing the POST response.

Switching language allows a new bootstrap and independent Checkout in that language while preserving the Cart and its revision. Reusing an existing action retains its original language and navigation context.

The initiating URL comes from the current same-site GET request, with internal result parameters and the fragment removed. Other methods or an unsuitable URL use the localized site URL. Request-body and Referer destinations are not used.

Hosted form failures use an opaque reference in the redirect URL to retrieve bounded native-session state. Repeated failures for one attempt update its result. Independently issued forms keep separate results. The reference has no authority outside its browser session and exposes no Order identity, provider response, credentials, Checkout URL or client secret. Refreshing the initiating page performs no Stripe call.

Native state retains at most 100 actions per browser. Issuing another action retires the oldest unused form when needed. If all actions have been accepted, requesting a new form through `checkout()` throws `CheckoutInputException` with `CheckoutErrorCode::ATTEMPT_LIMIT_REACHED`.

When Checkout rejects a retired or expired token, the JSON response returns HTTP 409 with `checkout.attempt_token_invalid` and `canSubmit: false`. The shopper needs a fresh form to continue.

If Checkout cannot issue a fresh attempt at this limit, it preserves the original error. Hosted forms redirect back and `canSubmit()` returns `false`. JSON returns `canSubmit: false`. Apply any returned `submissionData` as usual. For example, a changed Direct selection may have used the last slot and received its own token before Stripe rejected Session creation.

If all 100 actions have already been accepted when the shopper changes a Direct selection, JSON returns `409 checkout.attempt_conflict` with `canSubmit: false`. Hosted forms redirect back with the same error. Shoppers can resume Checkout with the original selection only while the Stripe Session remains open.

Unused actions expire after 24 hours. First purchase binding retains its browser state for 24 hours from that acceptance; duplicate binding never renews it. The native session may expire sooner. This browser retention does not change the existing creator's Session expiration or uncertain-retry deadline, and pruning browser state does not delete an Order.

The native attempt state contains browser context and the resolved purchase fingerprint, with token hashes for lookup. At first binding, Direct Checkout also records a fingerprint of the customer's choices independent of prices and catalogue details. Cart uses its ID and revision. Only Embedded actions retain the normalized submission on the attempt, including the opaque token needed to resume the Session.

Hosted Checkout saves the recovery decision and token with the form error. If Stripe is temporarily unavailable while checking a changed Direct selection, the form keeps its token and leaves the selection editable. A blocked Direct change keeps the original token and any accepted selection already saved for that attempt. If the attempt has no saved selection, the form receives the error without another attempt's fields. Neither store contains a raw request, provider response, credentials, Hosted Checkout URL or client secret.

**Bootstrap data is private request data.** Do not put it into shared/static HTML, cached fragments, analytics, logs or long-lived JavaScript bundles. Configure pages that render a bootstrap to bypass shared caching; the PHP API cannot add response headers on behalf of a project template.
