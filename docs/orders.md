# Orders

Orders are stored as native Kirby draft Pages under the protected `stripe-checkout-orders` container, which is initialized automatically. The package includes guarded internal creation and updates, developer queries, lifecycle hooks, and an extendable order blueprint. The browser Checkout flow creates an order before its Stripe Session, and [signed webhooks](webhooks.md) and provider-backed browser returns reconcile current payment results. The [housekeeping command](configuration.md#running-housekeeping) performs cleanup in configured batches when invoked directly or by cron.

## Query orders

```php
/** @var Kirby\Cms\Site $site */
$stripeCheckout = $site->stripeCheckout();
$orders = $stripeCheckout->orders(); // Kirby Pages collection
$paid = $orders->filterBy('paymentStatus', 'paid');
$order = $stripeCheckout->order('page://abc123'); // Kirby Page or null

if ($user = kirby()->user()) {
    $myOrders = $stripeCheckout->ordersFor($user);
    $myOrder = $stripeCheckout->orderFor($user, 'page://abc123');
}
```

Singular lookups require the exact, full Page UUID, such as `page://abc123`. Kirby UUIDs must be enabled. A missing or unrecognized Order returns `null`.

All four queries select Order drafts in the protected container by model, template, plugin metadata and matching UUID and slug. Translations cannot override protected Order fields. Queries return the saved Pages without revalidating purchase history. For example, an incorrect subtotal can appear in the results. Diagnostics checks the complete record.

The generated UUID ID is also the Order Page slug. Kirby's default short format and UUID-v4 format work directly. A custom UUID generator must return an ID that Kirby's Page-slug normalization leaves unchanged. Checkout validates every generated ID before exposing its attempt token. Diagnostics checks the bundled formats without creating content; when a custom generator is active, it reports that the concrete output will be validated when Checkout starts instead of invoking project code merely by opening Diagnostics.

On a customer account page, authenticate the visitor and use `ordersFor($user)` to list their Orders. These queries match the exact stored `user://` reference and exclude guest and ambiguous purchases, even if the email matches. **Use `orderFor($user, $uuid)` for a single Order.** It returns `null` if ownership does not match. Kirby can resolve a UUID outside a filtered collection, so `ordersFor($user)->find($uuid)` cannot establish ownership.

Keep site-wide queries on the server and expose only the fields the customer needs. The Order Pages themselves cannot render as frontend pages.

Reads do not contact Stripe, open a cart session, create missing content, or run cleanup. Broken container storage raises `Order\Exception\OrderQueryException` instead of silently returning an empty store. Diagnostics reports storage problems without customer data.

## Extend the order editor

Create `site/blueprints/pages/stripe-checkout-order.yml` to extend the bundled editor. Define fields at the root and reference them by name in the layout. This example adds an Internal notes tab and changes the label of an existing Technical field.

```yaml
extends: programmatordev/stripe-checkout/pages/order

fields:
  internalNote:
    label: Note
    type: textarea
  stripeCheckoutSessionId:
    label: Checkout Session ID

tabs:
  project:
    label: Internal notes
    fields:
      - internalNote
```

To add the note to an existing tab instead, reference it in `tabs.overview.columns.details.fields`, `tabs.payment.fields` or `tabs.technical.fields`. Kirby appends additions to Payment and Technical after the bundled fields. Place each field only once. To customize a bundled field, override its properties under the root `fields` key and leave its existing placement intact.

You can also replace the blueprint. This changes presentation, not protection: UUID, order number, states, totals, provider references, timestamps and snapshots remain plugin-owned. Changing the slug, template, status, title or parent, duplicating an order, and ordinary deletion are blocked, including for admins. Keep the plugin's Page models registered.

When customizing the lifecycle deliveries table, use the bundled `orderViewLifecycleDeliveries` field. It shows delivery history and payload availability. The Order retains the payload for lifecycle delivery retries.

Custom fields use normal Kirby updates, validation and `page.update:before`/`page.update:after` hooks:

Here, custom fields means developer-added order fields such as internal notes—not Stripe Checkout's collected custom fields, which remain in the protected `customFields` snapshot.

```php
if ($order !== null) {
    $order->update(['internalNote' => 'Contact the customer before dispatch.']);
}
```

Panel roles need [Stripe Checkout area access](panel.md#permissions) and `orders.read` to view orders. Editing custom fields also requires `orders.update` and Kirby's Page update permission. Both plugin permissions are under `programmatordev.stripe-checkout` and disabled by default for non-admin roles.

The bundled Order editor works without Site access. If you add fields that open server-side Page dialogs, such as a user picker, Kirby requires Site access to open those dialogs.

Canonical facts are stored only in the default language. Custom fields can use Kirby translations. Payment changes are separate from custom-field edits and do not trigger generic Page update hooks.

Unsaved Panel edits keep the latest protected order values. If the order state changes while someone is editing a note, saving the note preserves the newer state. Read-only values in Kirby's editing version are not treated as requested changes; explicit attempts to change protected fields through `$order->update()` are rejected. Kirby's normal editor locks still apply.

Kirby saves pending edits before publishing them. If Order validation blocks publication, the latest edits can remain pending. The saved Order stays unchanged. Editors can still discard their pending edits.

## Order number and initial custom fields

The default Order number uses the entire uppercase Order UUID with an `ORD-` prefix. For example, `abc123` becomes `ORD-ABC123`. An optional PHP formatter receives the full Page reference (`page://abc123`).

```php
'programmatordev.stripe-checkout' => [
    'orders' => [
        'numberFormatter' => fn (string $orderPageUuid): string =>
            'WEB-' . strtoupper((new Kirby\Uuid\Uri($orderPageUuid))->host()),
    ],
],
```

The returned label must be non-empty and at most 80 characters. It is never silently truncated. Formatting does not change the UUID or provide sequential numbering.

The formatter runs under the Order creation lock after the plugin checks for an existing Order. Keep it quick and avoid network calls. Submissions that reuse a saved Order skip the formatter.

The initial custom-field filter runs before an order is created, outside internal impersonation:

```php
'hooks' => [
    'programmatordev.stripe-checkout.order.fields' => function (
        array $fields,
        ProgrammatorDev\StripeCheckout\Order\OrderCreationContext $context,
    ): array {
        $fields['salesChannel'] = 'website';
        return $fields;
    },
],
```

Return the complete custom field map. Reserved names or invalid values stop creation; this filter cannot override canonical order facts. Hook argument names matter because Kirby supplies them by name. These extension points are wired into internal order creation, but there is no public manual-order creation API yet.

## Separate states

An order has several independent states:

| Type | What it describes |
| --- | --- |
| `Order\CheckoutStatus` | Whether Checkout is being created, open, complete, expired, or its creation failed/is uncertain. |
| `Order\PaymentStatus` | Whether payment is unpaid, pending, paid, failed, or no payment is required. |
| `Order\RefundStatus` | The refund summary, independently of the original payment. |
| `Order\DisputeStatus` | The dispute summary, independently of the original payment. |

These string-backed enums live under `ProgrammatorDev\StripeCheckout`. For example, `PaymentStatus::Paid->value` is `paid`; `PaymentStatus::tryFrom('paid')` returns that enum case.

Completing Checkout does not mean a delayed payment has succeeded. A refund also does not erase the fact that the original payment was paid. Provider statuses and error codes remain strings rather than a closed set of enum cases.

## Initiating facts

`Order\OrderCreationContext` is a read-only description of the validated purchase. It exposes:

- `uuid()` — the native identifier stored in Kirby's `uuid` field, without a scheme.
- `pageUuid()` — its full Kirby reference, such as `page://abc123`.
- `orderNumber()` — the display label, not a separate identity.
- `checkoutSource()` and `cartRevision()` — cart or direct purchase and the initiating cart revision, if applicable.
- `userUuid()` and `languageCode()` — the initiating user and language, when present.
- `uiMode()` — the `UiMode` used for the attempt.
- `currency()` — the store currency.
- `subtotal()` — an exact Brick Money value.
- `requiresShipping()` — whether at least one initiating line requires shipping.
- `lineItems()` — a list of immutable initiating line snapshots with named accessors.

Each line exposes `productReference()`, `quantity()`, `variantId()`, `name()`, `description()`, `sku()`, `imageUrls()`, `requiresShipping()` and `metadata()`. `options()` returns typed `SelectedOption` values. `price()` and `subtotal()` return exact Brick Money values; `currency()` returns the uppercase code, and `priceSource()` returns the `PriceSource` enum. `stripePriceId()` and `stripeProductId()` expose nullable provider references. `providerPriceAmount()` and `providerSubtotalAmount()` return Stripe's exact integer units, which can differ from a currency's ISO minor units.

Kirby-priced lines also freeze their effective nullable `taxCode()` value. This initiating classification describes what was submitted, not the tax later calculated by Stripe. Use `taxCode()?->id()` for the provider ID.

`toArray()` exposes the persisted representation: `price` and `subtotal` are decimal strings, `options` contains serialized selections, and `providerAmounts` contains the exact integer units. The protected order schema remains version 1.

The initiating snapshot contains no live product Page, File, cart, credentials or raw attempt token. Reading it does not re-fetch product information. Customer-facing text keeps the language used when the purchase began. A single-language site uses `null` for `languageCode`; a locale is not duplicated alongside it.

## Authoritative Checkout details

The protected order schema accepts normalized customer, address, Checkout custom-field, consent and discount results. These values come from the current Stripe Checkout Session—not from current Settings or from the request that originally asked Stripe to collect them. This matters when a Session filter changes collection for one order, Settings change later, or Stripe returns a value through another Checkout feature.

The stored shapes are:

- `customer`: nullable `email`, `individualName`, `businessName` and `phone`, plus ordered `taxIds` containing `type` and nullable `value`.
- `billingAddress` and `shippingAddress`: separate nullable values with `name`, `line1`, `line2`, `postalCode`, `city`, `state` and uppercase two-letter `country`.
- `customFields`: ordered fields with stable `key`, `type`, presented `label`, `required`, `configured`, `answered` and nullable string `value`. An unanswered optional field remains in the list with `answered: false`; a returned empty string is an answer.
- `consent`: nullable `termsOfService` and `promotions` provider outcomes. Missing results stay `null` and are not interpreted as refusal.
- `discounts`: ordered applied discounts with known Discount, Coupon and Promotion Code references; customer-facing names/codes; exact amount and currency; and safe product/minimum/first-transaction restrictions when Stripe returns them.
- `tax`: nullable returned calculation with `automaticTaxEnabled`, nullable `calculationStatus` and `provider`, currency, exact `amount` and integer `providerAmount`. Its nullable `breakdown` preserves ordered allocations with an `order`, `line_item` or `shipping` target and optional target ID, taxable amount, tax amount, inclusive flag, rate percentages, jurisdiction, tax type and taxability reason when returned.
- `shipping`: nullable selected Shipping Rate details with the plugin option key and quote fingerprint, customer-facing label, currency, exact subtotal/tax/total pairs, nullable delivery estimate, tax behavior and Tax Code. `stripeShippingRateId` keeps the selected `shr_...` reference separately, while `shippingTotal` keeps the authoritative order-level shipping total.

Tax facts do not determine payment state. A completed zero-tax calculation is different from disabled Automatic Tax: reasons such as `not_collecting`, exemption or reverse charge are retained. Manual tax can also have a positive amount while `automaticTaxEnabled` is false. Missing totals stay `null`; an unexpanded breakdown stays `null`, not an invented empty list. Order-level and line/shipping allocations overlap, so do not add all targets together. Internal reconciliation retrieves every line-item page; an incomplete collection is rejected rather than stored as complete.

When both are present, the tax snapshot amount must agree with `taxTotal` in the order currency. The plugin checks returned amounts and allocations, but never derives tax from a percentage or forces inclusive/exclusive totals through its own tax equation.

A selected shipping snapshot must come from an expanded Stripe Shipping Rate. A scalar Rate ID identifies the object but cannot freeze its label, amount, estimate or tax classification. Reconciliation therefore needs to retrieve or expand that object before normalization. The selected Rate ID and immutable snapshot are stored together. Digital Checkout results retain an explicit zero `shippingTotal` without inventing either one. The selected Rate's fixed amount must agree with Stripe's returned shipping subtotal, and the snapshot total must agree with `shippingTotal`; when Stripe includes shipping-tax allocations, their sum must also agree with its shipping-tax total. The plugin does not derive the final total locally because Stripe may apply tax and discounts.

`stripeCustomerId` remains a separate protected provider reference. Each discount stores both its decimal `amount` and exact Stripe `providerAmount`; the sum must equal `discountTotal` in the order currency. A completed order has explicit `customFields` and `discounts` lists, including empty lists when nothing was collected or applied.

Internal reconciliation retrieves the current Session, complete line items, and required payment and shipping expansions. It commits the resulting payment and capability facts together. It uses the saved purchase and Session request, not today's products, cart, or storefront Settings. Failed or contradictory reads do not partially update the order. The [signed webhook route](webhooks.md) invokes this workflow; a public manual reconciliation endpoint is not implemented yet.

Stripe resource IDs are opaque strings. The plugin preserves them without prefix checks or arbitrary text-length limits, and verifies exact returned identities and ownership against the saved purchase. Operations such as reconciliation and deletion still validate required values, schemas, currency, amounts and correlations before acting on an Order.

Only selected facts cross the stripe-php boundary. The order never stores a complete Session or PaymentIntent, Stripe SDK object, payment credentials, root PaymentIntent client secret, Checkout redirect URL or raw webhook response. Customer, address, tax-ID and custom-field values are private order data. The active payment-action branch can also be retained temporarily as described below; its URLs, codes and authentication directives are private.

## Refund facts

Refund reconciliation retains a protected `refunds` collection with one item per Stripe refund attempt, sorted by Refund ID. It includes pending, requires-action, succeeded, failed and canceled attempts. Each item holds the latest authoritative state and local observation times; it is not a log of every past status.

The Payment tab presents refunds as a read-only native Structure with formatted amount, translated known status and reason labels, Stripe creation time and the latest local update time. The complete canonical collection, including Stripe identifiers and observation history, remains available in the Technical tab. Refund actions remain in Stripe.

Refund IDs and reason codes are retained without truncation or a plugin-imposed text-length limit. Known reason codes receive translated presentation labels while unknown values remain visible unchanged. The plugin derives refund summaries from status and money, not from reason labels.

| Item field | Meaning |
| --- | --- |
| `stripeRefundId` | Stable refund identity. |
| `stripePaymentIntentId`, `stripeChargeId` | Proven parent payment; Charge may be `null`. |
| `currency`, `amount` | Uppercase currency and exact major-unit decimal amount. |
| `status` | Current Stripe refund status. |
| `reason`, `failureReason`, `pendingReason` | Nullable provider codes. |
| `createdAt` | Stripe's creation timestamp in Unix seconds. |
| `firstObservedAt`, `updatedAt` | Local UTC timestamps of first committed observation and latest material item change. |

`refundedTotal` sums succeeded amounts only. It compares against the authoritative payment amount, which must agree with the completed order total. Pending, failed and canceled amounts do not count as returned money; a successful sum exceeding the payment amount is rejected.

The independent `refundStatus` summary follows this precedence:

| Condition | Summary |
| --- | --- |
| No refunds | `none` |
| Successful total equals payment amount | `full` |
| Otherwise, any pending or requires-action attempt | `pending` |
| Otherwise, positive successful total | `partial` |
| Otherwise, inactive unsuccessful attempts | `failed` |

`refundHasActive` detects pending/requires-action attempts, `refundRequiresAction` detects requires-action attempts, and `refundHasFailed` detects failed attempts. These flags are independent of the summary. A partial refund plus a failed attempt remains partial with its failure flag. A canceled-only collection has summary `failed`, but its items remain `canceled` and its failed-record flag is false.

Identical reads and changes in Stripe's list order preserve item timestamps and `refundUpdatedAt`. A material collection change updates those times and emits `programmatordev.stripe-checkout.refund.updated` after the combined commit. The lifecycle event freezes the collection in `orderSnapshot()`. Checkout events preserve existing refunds, and refunds preserve historical payment success and `paidAt`.

Refund actions remain in Stripe. The plugin does not create or cancel refunds, retain refund instructions or destination details, or provide a refund button.

## Dispute facts

A dispute is a customer challenge through their bank, separate from a merchant-initiated refund. The original successful payment remains paid; a dispute does not clear `paidAt` or count toward `refundedTotal`.

The protected `disputes` collection contains one current item per Stripe Dispute ID, sorted by ID. It includes inquiries, active disputes and terminal outcomes. The Payment tab presents formatted amount, translated known status and reason labels, response deadline, Stripe creation time and the latest local update time. Complete provider references, evidence flags and balance movements remain in the Technical tab; evidence submission and dispute actions remain in Stripe.

| Item facts | Meaning |
| --- | --- |
| `stripeDisputeId`, `stripePaymentIntentId`, `stripeChargeId` | Stable dispute and payment correlation. |
| `currency`, `amount` | Exact disputed amount in the purchase currency, as a major-unit decimal. |
| `status`, `reason` | Current modeled Stripe status and opaque reason code. |
| `evidenceDueBy` | Nullable Stripe deadline in Unix seconds. |
| `evidenceHasEvidence`, `evidencePastDue`, `evidenceSubmissionCount` | Selected current evidence submission facts; no evidence content. |
| `balanceTransactions` | Current returned balance movements, sorted by Balance Transaction ID. |
| `createdAt`, `firstObservedAt`, `updatedAt` | Stripe creation time in Unix seconds and committed local UTC observation times. |

Each balance movement retains `stripeBalanceTransactionId`, its own `currency`, signed integer `amount`, `fee`, `net`, and Unix `createdAt`. These are exact Stripe provider units, unlike the dispute’s decimal `amount`. Settlement currency can differ from the purchase currency; the plugin preserves the returned facts without converting currency or reconstructing fees. Nested native row details explain these units. See [Stripe’s Balance Transaction reference](https://docs.stripe.com/api/balance_transactions/object).

A disputed amount can exceed the original charge or overlap a partial refund. The plugin does not cap it at the payment total, add it to refunded money or infer an accounting balance. See [Stripe’s disputed amounts](https://docs.stripe.com/disputes/how-disputes-work#disputed-amount).

The independent `disputeStatus` follows this precedence:

| Condition | Summary |
| --- | --- |
| No items | `none` |
| Any `needs_response`, `warning_needs_response`, or `appeal_needs_response` | `needs_response` |
| Otherwise, any `under_review`, `warning_under_review`, or `appeal_under_review` | `under_review` |
| All terminal with no loss (`won`, `prevented`, `warning_closed`) | `resolved_favorable` |
| All terminal and lost | `resolved_lost` |
| Terminal lost and favorable outcomes coexist | `mixed` |

`disputeRequiresResponse` detects any item with a needs-response status, including appeals. `disputeHasLost` independently detects a lost item, including while another dispute remains active. Raw item statuses distinguish inquiries, appeals, prevented disputes and wins. Unknown statuses require adapter review rather than guessed summaries.

Status, evidence, amount or balance changes emit `programmatordev.stripe-checkout.dispute.updated` after the combined commit, even if the summary stays the same. Unchanged reads and list reordering preserve item timestamps and `disputeUpdatedAt`. The lifecycle snapshot freezes the selected facts for later hook retry, with the original payload expiry unchanged.

Checkout events preserve both financial collections. Refund and Dispute events refresh their own family and preserve the other’s saved facts. These are current-state collections with local observation times, not histories of every past status. The Event ledger records processed triggers separately. Full evidence, files, communications, descriptions, payment-method details and raw provider graphs are excluded.

## Payment facts and actions

The protected `payment` snapshot retains common payment facts: status, exact amounts, method type, PaymentIntent/Charge/PaymentMethod identifiers, provider statuses, safe failure code, and provider timestamps. A free Checkout can have no PaymentIntent; missing amounts remain unknown rather than being invented as zero. A successful payment is not assumed to have been captured immediately.

Hooks read these frozen facts through `$lifecycleEvent->payment()`. A same-browser Checkout return can expose the same typed `Payment` through `CheckoutResult::payment()`, with the action observed by that return attached for its one-time presentation window. Neither access contacts Stripe again:

```php
use ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEvent;

'hooks' => [
    'programmatordev.stripe-checkout.payment.requiresAction' => function (
        Kirby\Cms\Page $order,
        LifecycleEvent $lifecycleEvent,
    ): void {
        $payment = $lifecycleEvent->payment();
        $nextAction = $payment?->nextAction();

        if ($nextAction === null) {
            return;
        }

        $type = $nextAction->type();
        $details = $nextAction->details(); // Fresh StripeObject; original provider field names.
        $paymentIntent = $nextAction->toPaymentIntent(); // Optional partial SDK projection for IDE types.
        // Choose how your store presents these private facts; deduplicate effects by deliveryId().
    },
],
```

`Payment` exposes `status()`, `amount()`, `amountReceived()`, `amountCaptured()`, provider identifiers/statuses, `methodType()`, `failureCode()`, `failureMessage()`, timestamps, and `nextAction()`. Amount methods return Brick Money or `null`. The provider-authored failure message is for presentation; use the code for programmatic decisions. `PaymentAction` preserves Stripe's action `type` and the complete corresponding branch, without a payment-method allowlist or renamed fields. `details()` and `toPaymentIntent()` return independent mutable SDK objects, so changing them cannot alter the saved snapshot. The partial PaymentIntent contains only the retained `next_action`, not a complete or current PaymentIntent; never use it for Stripe writes.

An action is not necessarily a set of customer payment instructions. It may describe a voucher, a QR code, an authentication step, an SDK directive or a future Stripe capability. Your store decides what to do with its type and provider details; the plugin does not classify payment methods or promise universal instruction fields. Do not expose raw action data in public order summaries, logs or analytics.

A pending payment can be recorded before its action arrives, and an action can arrive before Checkout completes. Use `payment.requiresAction` to handle action details, not `payment.pending`. The action hook runs after its delivery snapshot is saved while payment is non-terminal; its frozen payment status may still be `unpaid`. A later pending transition has no action attached and does not repeat the action notification. Identical action evidence does not notify again, and late actions after terminal payment are ignored.

Action data exists only in the `requiresAction` lifecycle payload and the short-lived same-browser Checkout result, outside canonical Order data. `$lifecycleEvent->payment()?->nextAction()` attaches historical delivery evidence to frozen common payment facts. `$checkoutResult->payment()?->nextAction()` attaches the action observed during that provider return and drops it when Checkout expires, payment becomes terminal or the current Order no longer has the same PaymentIntent. The order's `payment` field never contains an action, observation watermark or action-specific expiry. `Payment::toArray()` serializes common payment facts only; use `LifecycleEvent::toArray()` when queuing the complete hook payload.

The delivery's fixed retry deadline uses the PHP-only `housekeeping.lifecycleDeliveryPayloadRetentionDays`, defaulting to 30 days. Retries never renew it. It is not Stripe's own action expiry: historical codes or URLs may already be unusable. Every saved delivery payload, including successful deliveries, stays until its fixed retention deadline, defaulting to 30 days from local delivery creation. Housekeeping can remove expired payloads regardless of delivery status. Successful deliveries remain non-retryable during retention. Cleanup removes the frozen order snapshot and private action together. Sanitized delivery metadata, including an action fingerprint for duplicate suppression, is separate from the private payload.

Current Stripe reads determine payment state. A correlated `payment_intent.requires_action` Event may additionally supply a historical action that a later read can no longer recover. The [signed webhook endpoint](webhooks.md) passes verified Events to this trusted reconciliation boundary.

## Lifecycle hooks

Register normal Kirby hooks in `site/config/config.php`. The internal order creator emits `programmatordev.stripe-checkout.order.created` after verifying the saved order:

```php
'hooks' => [
    'programmatordev.stripe-checkout.order.created' => function (
        Kirby\Cms\Page $order,
        ProgrammatorDev\StripeCheckout\Lifecycle\LifecycleEvent $lifecycleEvent,
    ): void {
        $number = $order->orderNumber()->value();
        $deliveryId = $lifecycleEvent->deliveryId();
        // Use these in your own integration; deduplicate effects by delivery ID.
    },
],
```

Keep the argument names `order` and `lifecycleEvent`: Kirby supplies them by name. Use a normal closure, not a `static` closure, because Kirby binds its application to hooks.

`order` is freshly read before delivery; `lifecycleEvent` keeps the original event-time facts. Hooks run after the write, outside the order lock and internal impersonation. The initiating content language is active during the hook, then the caller's language is restored—even if a listener throws. If that language was removed from Kirby, its normal default-language fallback applies.

A failed listener leaves the Order and its payment state intact. The protected `lifecycleDeliveries` field records each delivery's ID, status, attempt count, safe error code, event snapshot and fixed expiry deadline. Diagnostics counts pending and failed deliveries separately.

A `pending` delivery has no recorded outcome. Check `attempts` to see what that means.

- **Zero attempts** means delivery has yet to start.
- **One or more attempts** means the plugin recorded an attempt before calling the listeners. A listener may still be running, or the request may have stopped before saving the outcome. Check the receiving system for the delivery ID before repeating any external work.

A retry uses the original delivery ID and snapshot with the current Order Page. Retries stop at the original deadline, even if housekeeping has yet to prune the payload. After pruning, only sanitized identity and outcome metadata, action fingerprints and an immutable pruning timestamp remain. The payload cannot be restored or retried.

In the Panel, **Retry failed hook** appears on an Order when at least one failure is eligible and the role has `orders.read` and `lifecycle.retry`. The picker shows the hook name, last attempt time and delivery ID. If only one delivery is eligible, Kirby preselects it. Otherwise, choose one from the list. Confirming the retry checks eligibility again and runs only the selected delivery.

The internal `OrderHookDispatcher::retryFailed($orderPageUuid, $deliveryId)` operation retries one failed delivery. Pending, delivered, missing, expired and pruned deliveries are rejected without changing attempt history. Its `DeliveryResult` exposes `isDelivered()`, a safe `errorCode()` and whether another explicit attempt can help through `isRetryable()`. It never schedules a retry. Storage failure cannot report a durably recorded success. Only lifecycle delivery attempts change, not Stripe Event attempts. The optional `$attemptedAt` argument supplies an explicit attempt time. When omitted, the current time is resolved after the locked reload so waiting cannot admit an expired delivery.

Recording a hook attempt or result does not advance the order's `updatedAt` or invalidate the storefront page cache. Business-state changes still invalidate that cache.

A failing native `page.create:after` hook does not make a verified, saved order appear uncreated. Failures before or during the native write still fail creation. Native hooks are not tracked for retries; use the plugin lifecycle hooks for effects that need that record.

The creation event includes native blueprint defaults and custom-field changes from `page.create:before`. Later edits, including those from `page.create:after`, appear on the live Page but do not rewrite the creation snapshot.

Kirby stops calling listeners when one throws. Retrying the whole hook can therefore call listeners that already succeeded. Make external effects idempotent using `deliveryId`, or enqueue `toArray()` into your own durable queue. A process can stop between an external effect and saving its outcome; exactly-once delivery is not promised. The request-local recursion guard prevents nested invocation of the same delivery; independent processes can still deliver it concurrently. A concurrently recorded success takes precedence over a later failure.

The controlled, single-order deletion primitive emits `programmatordev.stripe-checkout.order.deleted` with Kirby's final in-memory Page after deletion. A failed deletion hook **cannot be retried**: only the last sanitized outcome is retained, not the deleted customer's snapshot. Durable deletion integrations must enqueue successfully during the first invocation. Housekeeping uses this primitive after rechecking automatic deletion eligibility under the Order lock; no public deletion route is available yet.

The Session-creation pipeline emits `programmatordev.stripe-checkout.session.created` after the Session ID is committed. Internal reconciliation can also repair an association missed locally without creating another Session. It emits new `payment.pending`, `payment.succeeded`, `payment.failed`, `payment.requiresAction`, and `checkout.expired` transitions after persistence. Refund reconciliation emits `refund.updated` after a material collection change. Dispute reconciliation emits `dispute.updated` after a material collection change. Duplicate or unchanged observations do not dispatch these hooks again.

The protected `events` ledger records correlated Stripe Event identity, type, resource, provider creation time, attempts and sanitized processing outcome. Refund and Dispute entries also retain stable parent references. It is separate from `lifecycleDeliveries`: an Event can be successfully processed while an optional hook delivery fails. Processed Checkout/action duplicates need no new Stripe read; refund and dispute duplicates can require initial parent ownership reads to locate the order, then skip complete retrieval. A failed provider read remains retryable according to its error classification; a storage failure cannot mark the canonical processing successful. Current-state reconciliation without an Event creates no invented Event entry or trigger identity.

### Manual reconciliation

The internal `CheckoutSessionReconciler::syncOrder($orderPageUuid)` operation refreshes one existing order using its saved Checkout Session. It reads current Checkout, payment, customer capabilities, refunds and disputes directly from Stripe, including complete financial pagination. Refund and dispute webhook subscriptions are not required for this refresh; without those Events, financial updates appear when reconciliation runs.

The operation returns a typed `ReconciliationResult` with an `Updated`, `NoChange` or `Failed` outcome, a committed Page on success, and a safe error code and retryability on failure. A new action-only lifecycle delivery also counts as an update. It creates no Stripe resource or Event ledger entry, and only newly committed transitions emit lifecycle hooks. Unchanged reads preserve timestamps and do not repeat hooks. Optional listener failure remains separate from successful canonical persistence.

Manual reconciliation does not schedule automatic retries or increment existing Stripe Event attempt counters, on either success or failure. Failure retryability only indicates whether another explicit invocation could succeed after a temporary problem; invalid stored content requires correction first. If Order data changes during a Stripe read, the plugin can repeat the read up to twice. It never writes to Stripe during reconciliation.

All required provider reads must succeed before a combined local update. A complete empty financial list clears that collection and its summary; a failed or unread list cannot clear saved facts. No-cost or pre-payment Sessions without a PaymentIntent require no financial list request. Existing payment success and completed Checkout remain protected from stale observations, and a missing or contradictory established PaymentIntent cannot be used to erase financial facts.

Manual sync requires a saved Checkout Session and a Stripe server key. A Panel user with `orders.read` and `orders.reconcile` can run it even if the storefront settings, publishable key or webhook signing secret need repair. Sync never creates a Stripe event or increments an existing event's attempt count.

### Event values

`Lifecycle\LifecycleEvent` describes a committed change. Its enum type, delivery ID, time, revision, order identity and states are separate from its immutable `orderSnapshot()`.

`toArray()` produces plain JSON-safe data: enum cases become their string values, timestamps use UTC, and snapshots contain no PHP objects. A trigger type and ID can identify provider evidence; both are `null` when there is no provider event. The value does not itself dispatch hooks or perform retries.

`revision()` identifies the event-bearing commit within the order's delivery ledger. Multiple events from the same commit share it; retries and custom-field edits do not increment it. The snapshot excludes both bookkeeping ledgers, avoiding nested copies of earlier snapshots and unrelated provider attempts.

Snapshots can contain customer information and custom fields. Treat them as private order data, not general-purpose log payloads.

## Retention policy

The Settings tab contains cleanup preferences with defaults of **7 days for incomplete orders** and **30 days for completed orders with failed payment**. Both categories are enabled by default. The housekeeping command applies this policy when invoked. See [retention configuration](configuration.md#order-retention).

Incomplete orders age from creation. The minimum retention period of one day covers both the creation retry window and the Checkout expiry deadline. After the configured period, housekeeping handles each Order as follows.

- Without a saved Session ID, an unpaid `creating`, `creation_uncertain` or `creation_failed` Order can be deleted locally. The plugin saves the Session ID before it sends the customer to Checkout or returns an embedded client secret.
- For an open Session, housekeeping checks its current state directly with Stripe. A failed read or a still-open Session leaves the Order in place. An expired unpaid checkout can be deleted in the same run.
- A pending or failed Stripe event blocks automatic deletion. If Checkout events identify a single missing Session, housekeeping checks that Session directly. This can restore the Order's payment information without counting another webhook attempt or marking the event as processed.

Housekeeping does not search the Stripe account for missing Sessions. If Stripe created a Session but the plugin never saved its ID or received an event, cleanup removes the abandoned attempt without generating a Checkout expiry hook.

Completed failures are aged from the later of completion and payment failure. Shortening a retention period can make existing records eligible.

The internal `OrderPageStore::deleteEligible()` operation applies these automatic cleanup switches and age thresholds. `OrderPageStore::deleteManually($orderPageUuid)` uses the same deletion path but ignores configured cleanup enablement and retention periods. It still requires 24 elapsed hours from Order creation so a retained browser attempt cannot recreate the deleted Order identity. It allows only failed creation without a Session and unpaid/failed payment, expired Checkout with unpaid/failed payment, or completed Checkout with failed payment. It does not contact Stripe or resolve current storefront settings.

Both operations reload and recheck current persisted eligibility under the existing per-order write lock. They return `false` for an ineligible order, `true` once deletion commits, and throw a safe storage exception for lookup/write failures. A deletion listener failure cannot undo committed deletion or make its discarded payload retryable. Ordinary Page deletion remains forbidden, including for administrators. In the Panel, an eligible Order exposes a native destructive action for a role with `orders.read` and `orders.delete`. Its dialog reloads the Order before confirmation, delegates deletion to the locked operation and returns to the Orders index after success. There is no public mutation route.

## Internal content format

The serializer uses Kirby's text/YAML handlers. It keeps canonical fields separate from custom fields, rejects reserved-name collisions and unsupported nested facts, and hashes normalized values without adding hash/revision fields to order metadata.

Known zero totals are explicit; final totals are absent before completion rather than invented as zero. Initial product amounts are checked against quantities and currency. Final provider totals are not forced through a local tax equation.

Recorded timestamps must agree with the order state and fall between creation and the last update. The Checkout expiration deadline may be in the future. Earlier observations, such as uncertainty before a Session opens, are retained; contradictory completion and expiration facts are rejected.

Before the Stripe request, the order stores the exact normalized Session request and its fingerprint, a separate actor/source/context binding fingerprint, the UUID-derived idempotency key, an opaque credential fingerprint, Stripe test/live mode, pinned Stripe API version, destinations, and a 23-hour deadline for replaying Session creation. Only the attempt-token hash is stored. The token itself contains the future Kirby order UUID plus an independent random nonce: its UUID locates the Order Page directly, while its nonce keeps the public UUID from being the complete retry token. The credential itself cannot be recovered from the fingerprint; the value prevents an uncertain request from being repeated with another Stripe credential, even when both credentials use the same mode. Rotating the credential during an unresolved attempt therefore requires reconciliation instead of automatic replay.

When a shopper retries a saved purchase, the plugin checks its token and actor/source/context binding before contacting Stripe. It uses the saved request and destinations rather than rerunning shipping resolution, order-number formatting or Session-parameter hooks. A concurrent submission is checked again under the creation lock so only one order and customized request are persisted.

Stripe's redirect URL and embedded client secret are returned for the current request and are never written to order content. Failure category and retry permission are stored separately: an outcome can remain uncertain while automatic replay is forbidden. Stripe's `Stripe-Should-Retry` response header decides retry permission when present. Without that header, connection failures and retryable HTTP statuses use the plugin's conservative exact-request fallback. A definite rejection marks creation as failed; an indeterminate result is repeated only when its saved retry decision permits it and the deadline has not passed.

Writes reload and validate the current record before persisting through Kirby's Page/content APIs. Failed or corrupt records are never replaced with empty orders. Custom fields survive canonical updates. Successful canonical changes also clear Kirby's page cache so cached output does not retain the old state; no-op updates leave the cache intact.

The site needs writable content and `site/storage/stripe-checkout`. Empty files in its `order-locks` subdirectory coordinate concurrent order writes and the short attempt-token lookup/create boundary, with a bounded two-second wait (`persistence.busy` on contention). No lock is held while contacting Stripe. These are not cache files: do not clear them while writers are running. They contain no order data.

The structured token reserves the future native Page UUID before submission, and the Order slug uses that UUID ID. A retry locates the Page directly and must still match the complete persisted token hash and actor/source/context binding. Attempt identity is therefore stored with the retained Order Page.

The separate `lifecycle-last-deletion.json` keeps only a delivery ID, timestamp, status and safe error code for the last deleted-order notification. Multi-server installations must share this directory and content storage on a filesystem that supports reliable file locking.
