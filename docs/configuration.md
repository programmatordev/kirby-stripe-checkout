# Configuration

This guide covers the configuration behavior available in the current package. Protected Checkout Session creation and the [browser Checkout routes](checkout.md) are available now.

## Stripe credentials

Protected Checkout operations need a server key without spaces or line breaks. The [signed webhook endpoint](webhooks.md) also needs its signing secret. Configure both in `site/config/config.php`.

```php
<?php

return [
    'programmatordev.stripe-checkout' => [
        'stripe' => [
            'secretKey' => getenv('KIRBY_STRIPE_CHECKOUT_SECRET_KEY') ?: null,
            'webhookSecret' => getenv('KIRBY_STRIPE_CHECKOUT_WEBHOOK_SECRET') ?: null,
        ],
    ],
];
```

Embedded Checkout also requires your Stripe publishable key. Supply a single `pk_test_` or `pk_live_` key from the same environment as the server key, without spaces or line breaks.

```php
'publishableKey' => getenv('KIRBY_STRIPE_CHECKOUT_PUBLISHABLE_KEY') ?: null,
```

Credentials are optional until an implemented operation requires them. The general Settings API and diagnostics never return credential values or fragments.

## Environment-specific credentials

Keep secret and webhook keys in environment or deployment configuration and never commit them. You can put the credential mapping in `site/config/env.php` instead of `site/config/config.php`. Kirby 6 gives values in `env.php` precedence over the main and host-specific configuration files.

Use the same key format in both files so Kirby can apply the environment override directly. Include only the keys you want to override. A missing environment variable in this example sets the corresponding value to `null`.

```php
<?php

return [
    'programmatordev.stripe-checkout' => [
        'stripe' => [
            'secretKey' => getenv('KIRBY_STRIPE_CHECKOUT_SECRET_KEY') ?: null,
            'publishableKey' => getenv('KIRBY_STRIPE_CHECKOUT_PUBLISHABLE_KEY') ?: null,
            'webhookSecret' => getenv('KIRBY_STRIPE_CHECKOUT_WEBHOOK_SECRET') ?: null,
        ],
    ],
];
```

## Option names and values

Check the spelling of your PHP options. The plugin and Diagnostics ignore unrecognized names. A misspelled option has the same effect as omitting it, so the saved Panel value or the plugin default still applies. The plugin validates the values of recognized options and checks for required settings when an operation needs them.

Within `programmatordev.stripe-checkout`, the plugin uses Kirby’s native option lookup. If both nested and dotted forms define the same option, a non-null dotted value takes precedence in either declaration order. A dotted `null` falls through to the nested value.

A dotted key can also replace a whole group. For example, setting `'products.fields' => ['description' => null]` replaces the field mappings nested under `products`. This disables the description and restores the default `title` mapping for the product name. A `null` field map uses the defaults and still accepts individual overrides such as `'fields.price' => 'salePrice'` inside `products`.

Use the documented array structure inside shipping zones, custom fields and the `translations` map. If you also set the top-level `programmatordev.stripe-checkout.translations` option, Kirby merges its messages with the nested map. The top-level option takes precedence for the same language and message key.

## Store settings

The Settings tab currently contains:

- `priceSource`: `kirby` (the default) or `stripe`;
- `currency`: the [store currency](money.md#store-currency) required for pricing and Checkout. Use an uppercase code such as `EUR` for Stripe's integration currency. The customer's presentment currency can differ;
- `defaultRequiresShipping`: the fallback used when a product does not declare whether it needs shipping;
- `uiMode`: `hosted` (the default) or `embedded`;
- translated success, cancellation, and embedded-return destinations;
- billing-address, individual-name, business-name, phone, tax-ID and consent collection;
- customer-entered promotion codes;
- Automatic Tax and the tax inclusion policy for Kirby prices;
- country-based shipping zones with fixed whole-order options, and shipping tax defaults;
- [order retention preferences](#order-retention), with separate controls for incomplete orders and completed orders with failed payment.

The protected Page starts with `kirby` as its price source. The plugin can boot before you choose a currency, set the default shipping requirement or configure Checkout destinations. The Panel and Diagnostics remain available during setup.

An explicit PHP value is treated as locked deployment configuration:

```php
<?php

return [
    'programmatordev.stripe-checkout' => [
        'settings' => [
            'priceSource' => 'kirby',
            'currency' => 'EUR',
            'defaultRequiresShipping' => false,
            'uiMode' => 'hosted',
            'successDestination' => 'page://thanks-page-uuid',
            'cancelDestination' => '/cart',
            'billingAddressCollection' => 'auto',
            'individualNameCollection' => 'optional',
            'businessNameCollection' => 'off',
            'phoneNumberCollection' => false,
            'taxIdCollection' => 'off',
            'termsOfServiceConsent' => false,
            'promotionsConsent' => false,
            'allowPromotionCodes' => false,
            'automaticTax' => false,
            'taxBehavior' => 'stripe_default',
            'shippingZones' => [[
                'name' => 'Iberia',
                'scope' => 'selected_countries',
                'countries' => ['PT', 'ES'],
                'options' => [[
                    'key' => 'standard',
                    'label' => 'Standard delivery',
                    'labels' => ['pt' => 'Entrega normal'],
                    'amount' => '4.90',
                    'deliveryEstimate' => [
                        'minimum' => 2,
                        'maximum' => 4,
                        'unit' => 'business_day',
                    ],
                ]],
            ]],
            'shippingTaxBehavior' => 'stripe_default',
            'shippingTaxCode' => 'stripe_default',
        ],
    ],
];
```

The Settings tab marks two destinations as required for the selected Checkout mode. You can choose the same Page for both.

| Checkout mode | After completion, including pending payments | If Checkout is incomplete |
| --- | --- | --- |
| Hosted | `successDestination` | `cancelDestination` when the customer leaves hosted Checkout |
| Embedded | `successDestination` | `returnDestination` when the customer returns before completion |

For Embedded Checkout, set `uiMode` to `embedded` and replace `cancelDestination` in the example with `returnDestination`.

In the Panel, choose a published Kirby Page or enter an absolute HTTP(S) URL. Choosing a Page uses its URL in the language in which Checkout started.

In PHP, use a Page UUID reference such as `page://thanks-page-uuid`, a root-relative URL such as `/cart`, or an absolute HTTP(S) URL. Checkout rejects plain Page IDs such as `shop/confirmation`.

Kirby allows partial saves on the draft Settings Page. When preparing a new Checkout, the plugin resolves only the two destinations for the selected mode. An empty setting or unsafe URL stops Checkout before the Order is saved or the Stripe Session is created.

If a configured Kirby Page is deleted or moved back to draft, new Orders use the homepage in the Checkout language for that destination. The other destination stays unchanged. The plugin does not check whether a URL entered directly is reachable.

Checkout Sessions use a fixed 24-hour lifetime. Retention-day fields are shown only when their corresponding cleanup option is enabled.

With live or unrecognized Stripe credentials, the Kirby site URL and both active destinations must use HTTPS, including on localhost and DDEV. Stripe redirects customers through the site even when both destinations are external. Only test credentials allow HTTP.

Query strings are retained and fragments are removed. Destination values come only from trusted Settings or PHP configuration and are never accepted from the Checkout form body.

Checkout creation resolves these destinations for the initiating language and stores the resulting URLs with the Order attempt. Browser return routes use those snapshots, so later Settings changes cannot redirect an existing Checkout elsewhere.

The collection controls are independent. Tax-ID collection does not enable Automatic Tax, and billing-address collection set to `auto` does not promise a complete address. The defaults match Stripe's disabled or automatic behavior except for the individual name, which this plugin asks for optionally by default. Enabling phone collection makes the field required in Stripe Checkout. Terms acceptance requires the store's terms URL to be configured in Stripe. Stripe currently restricts promotional-email consent to US merchants and US customers.

Stripe Checkout supports at most three custom fields. Configure them in the Settings tab or lock the complete list through PHP. In the default language, you can toggle **Required** directly in the table. The Panel generates each field's immutable key internally, so clients only manage its customer-facing behavior. PHP-configured fields still require an explicit stable lowercase alphanumeric `key`, giving developers a semantic identifier for integrations. Dropdown values remain merchant-defined lowercase alphanumeric identifiers of up to 100 characters. PHP labels can provide language-specific overrides keyed by Kirby language code:

```php
'settings' => [
    'customFields' => [
        [
            'key' => 'nif',
            'label' => 'Tax number',
            'labels' => ['pt' => 'NIF'],
            'type' => 'text',
            'required' => false,
            'minimumLength' => 9,
            'maximumLength' => 9,
        ],
    ],
],
```

Supported types are `text`, `numeric`, and `dropdown`. Dropdowns require between one and 200 options, each with a stable `value`, fallback `label`, and optional `labels`. Custom fields must not request card or bank details, passwords, health information, or other sensitive data prohibited by Stripe or applicable law.

On multi-language sites, create, remove, and order fields and dropdown options in the default language. Other languages can translate only customer-facing labels. Stable internal row IDs connect those translations without appearing in the public Settings API. Missing translations use the default-language label, and removing a default-language row also removes it from the effective translated list. A secondary-language Page/API update cannot add fields, reorder them, or change their keys, types, bounds, defaults, requirements, or dropdown values.

The effective collection and promotion settings are added to every Checkout Session request. Disabled values are omitted, while billing-address collection is always explicit. Optional and required names map to Stripe's corresponding name controls; phone collection is enabled only when requested; tax-ID collection maps to Stripe's optional or location-aware required mode; and consent settings map to Stripe's terms and promotional-email controls. Custom fields use their active-language labels and customer-entered promotion codes are enabled only when configured. Payment-method types remain managed by Stripe rather than being fixed by the plugin.

When PHP locks a setting, the Panel keeps the field visible, shows the effective value, and explains its configuration path. A previously stored Page value is preserved and becomes active again if the PHP value is removed. The same lock is enforced on the server.

Normal Panel saves, including partial saves and pending edits, never copy PHP overrides into Page content. Direct Page/API attempts to change a locked setting are rejected.

Diagnostics validates the values of recognized options using the same checks as the operations that read them. A test/live key mismatch appears under **Stripe publishable key** even when another section is invalid. Kirby manages the `cache` options in both nested and dotted form.

Each operation reads the configuration it uses. For example, an invalid `cart.renderer` prevents HTML Cart requests from changing the Cart. The PHP Cart API, JSON requests and Direct Checkout still work. Translation overrides load independently of the Settings Page.

Diagnostics lists both Cart and Checkout when a missing currency or an invalid product or shipping resolver prevents pricing. An invalid Order number formatter affects Checkout only.

## Automatic Tax configuration

`automaticTax` defaults to `false`. The separate `taxBehavior` setting controls how Kirby product prices represent tax:

- `stripe_default` uses the account's Stripe Tax policy;
- `inclusive` means the listed product price already includes tax;
- `exclusive` means Stripe adds any applicable tax to that price.

The Panel shows this policy only when Automatic Tax is enabled and the price source is Kirby. Its saved value is retained when hidden. Stripe Prices use the tax behavior and product classification configured in Stripe, not this local policy. Tax-ID collection is independent of Automatic Tax.

Enabling Automatic Tax adds `automatic_tax.enabled=true` to new Checkout Session requests for either price source and UI mode. Kirby prices also use the selected inclusion policy and effective product/variant Tax Code. With tax disabled, the standard request omits tax parameters. A [Session request filter](session-requests.md) can change these defaults for an individual order.

The plugin never calculates VAT percentages or changes tax registrations. Your Stripe account's tax settings and defaults remain managed in Stripe; the plugin does not retrieve them or certify account readiness. Stripe calculates tax according to customer location, product classification, and your registrations; enabling Automatic Tax alone does not mean tax will be collected everywhere. Missing registrations can produce zero tax rather than a creation error. See [Stripe's tax inclusion guide](https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior) and [Stripe Tax setup](https://docs.stripe.com/tax/set-up).

## Shipping configuration

Shipping is Kirby-owned. Add zones in the Settings tab, then add the ordered fixed options available in each zone. The same complete zone list can be locked through PHP.

An explicit zone owns a non-empty list chosen from the shipping countries supported by Stripe Checkout. A single optional fallback zone represents every supported country that is not assigned to an explicit zone. When no explicit zones exist, that fallback effectively covers every shipping country. Countries cannot appear in more than one explicit zone.

Each option applies to the complete order and contains:

- a customer-facing `label`;
- an exact non-negative decimal `amount` in the store currency, including `0` for free shipping;
- an optional delivery estimate using hours, days, business days, weeks, or months.

The Panel generates an immutable internal key for each option. PHP-configured options supply their own stable lowercase `key`, which is exposed through the public shipping API and must remain unchanged after orders begin referring to it.

Every shipping country resolves to exactly one zone, so options never combine across zones. A zone requires one through five options because Stripe Checkout accepts at most five. Option keys are unique across the complete store configuration, and customer-facing labels are distinct inside their zone. Invalid configuration is rejected rather than truncated.

When configuring shipping in PHP, write amounts as exact decimal strings such as `'4.90'`. Binary floating-point values are rejected to avoid storing rounded money.

The global `shippingTaxBehavior` values match the normal tax-inclusion choices. `shippingTaxCode` accepts `stripe_default`, `shipping`, or `nontaxable`. These values are retained but dormant while Automatic Tax is disabled. They classify the shipping charge for Stripe; the plugin does not calculate a shipping VAT percentage. Confirm before choosing `nontaxable`, as the correct treatment depends on the store and shipping country.

PHP options can add localized labels with a `labels` map and can override `taxBehavior` or an exact `taxCode` per option. In the Panel, the default language owns zones, countries, option membership/order, and technical values. Other languages can translate only customer-facing option labels; stable internal IDs keep both nested levels synchronized. Existing reusable Stripe Shipping Rate IDs are deliberately not accepted: Checkout creation uses inline, checkout-specific backing Rates.

The current package resolves and validates this configuration, exposes shipping-country-aware Cart quote previews to PHP, JSON, and project-owned HTML renderers, and maps accepted quotes into hosted and embedded Checkout Sessions through the creation service. See [Shipping quotes](shipping.md) for country behavior, the PHP replacement resolver, and the implemented mapping boundaries. The Cart shipping country can also be changed through the revision-safe [HTTP route](cart-http.md#preview-shipping-for-a-country).

## Reading effective settings

The Site entry point returns sanitized effective settings:

```php
<?php

/** @var Kirby\Cms\Site $site */
$settings = $site->stripeCheckout()->settings();

$settings->priceSource(); // PriceSource::Kirby or PriceSource::Stripe
$settings->currency(); // "EUR" or null
$settings->defaultRequiresShipping(); // true, false, or null
$settings->uiMode(); // UiMode::Hosted or UiMode::Embedded
$settings->successDestination(); // Page UUID reference, URL, or null
$settings->cancelDestination(); // Page UUID reference, URL, or null
$settings->returnDestination(); // Page UUID reference, URL, or null
$settings->billingAddressCollection(); // BillingAddressCollection enum
$settings->individualNameCollection(); // NameCollectionMode enum
$settings->businessNameCollection(); // NameCollectionMode enum
$settings->phoneNumberCollection(); // boolean
$settings->taxIdCollection(); // TaxIdCollection enum
$settings->termsOfServiceConsent(); // boolean
$settings->promotionsConsent(); // boolean
$settings->customFields(); // list of CustomField values
$settings->allowPromotionCodes(); // boolean
$settings->automaticTax(); // boolean
$settings->usesLocalTaxCodes(); // true when Automatic Tax is enabled with Kirby prices
$settings->taxBehavior(); // TaxBehavior enum
$settings->shippingZones(); // ordered list of ShippingZone values, each containing its options
$settings->shippingTaxBehavior(); // TaxBehavior enum
$settings->shippingTaxCode(); // ShippingTaxCode enum

$priceSource = $settings->setting('priceSource');
$priceSource?->value();
$priceSource?->source();
$priceSource?->isLocked();
```

Only safe, store-facing settings are available through this API. Credentials and structural configuration are absent rather than redacted.

Page values override internal defaults. Explicit PHP values remain authoritative and lock only their corresponding Page fields.

When an update adds a setting with a default, existing Settings pages display that default automatically—no reinstall is needed. Opening the page does not write content or replace saved values or pending edits. Defaults are stored on a normal save; on multi-language sites, edit these store-wide settings in the default language. Required settings without a default still need your input.

See [Panel and diagnostics](panel.md) for the protected Page, permissions, and configuration troubleshooting.

See [Money and currency](money.md) for exact amount syntax and localized formatting.

## Order retention

The Settings tab provides four policy values. All follow the same Page/PHP precedence and individual lock behavior:

| Setting / typed accessor | Default | Meaning |
| --- | --- | --- |
| `cleanupIncompleteOrders()` | `true` | Clean up abandoned or failed creation attempts and expired unpaid checkouts. |
| `incompleteOrderRetentionDays()` | `7` | Whole days from order creation before incomplete orders can be cleaned up. |
| `cleanupUnpaidOrders()` | `true` | Allow cleanup of completed checkouts whose payment failed. |
| `unpaidOrderRetentionDays()` | `30` | Whole days after both Checkout completion and payment failure are known. |

For example, `$site->stripeCheckout()->settings()->unpaidOrderRetentionDays()` returns the effective number. The same names without parentheses are available through `setting()` and `all()`, and under `settings` in PHP configuration. PHP booleans must be actual booleans; day counts must be positive integers. `null` leaves the Page/default value in control. Use the category toggle to disable cleanup, not `0` days.

[Housekeeping](orders.md#retention-policy) checks known open Sessions directly with Stripe. It can remove abandoned attempts without a Session ID locally. Pending or failed Stripe events block automatic deletion. Learning about an expiry later does not restart the retention period. Open Sessions and pending, paid or no-payment-required orders remain protected. Refunds and disputes do not erase historical payment success.

Shortening a period can make existing records eligible on the next housekeeping run. The plugin does not schedule housekeeping itself; invoke its CLI command directly or through the host's scheduler.

For existing development installations, rename `cleanupCreationFailures` to `cleanupIncompleteOrders` and `creationFailureRetentionDays` to `incompleteOrderRetentionDays` in PHP configuration and saved Settings content, retaining their values. The old names have been replaced.

Housekeeping work limits and lifecycle payload retention are separate, PHP-only values:

```php
'programmatordev.stripe-checkout' => [
    'housekeeping' => [
        'batchSize' => 25,
        'lifecycleDeliveryPayloadRetentionDays' => 30,
    ],
],
```

`batchSize` accepts integers from 1 to 100 and defaults to 25. An invalid size prevents a housekeeping run from starting. Order creation, webhooks and manual sync work independently of the batch size.

`lifecycleDeliveryPayloadRetentionDays` accepts positive integers and defaults to 30. Set it to `90` to keep new delivery payloads for 90 days. The plugin saves the deadline with each new delivery. If this option is invalid, an Order change that needs a new delivery cannot be saved. Correct the option and retry the operation.

Existing deadlines stay fixed through configuration changes and retries. Pending and failed deliveries cannot be retried at or after their deadline, even before physical cleanup runs. The one-shot order-deletion notification remains non-retryable.

The option limits retention of the full lifecycle snapshot, not the delivery record or the order. When invoked, cleanup preserves every saved payload until its original retention deadline, defaulting to 30 days from local delivery creation, and removes expired payloads regardless of pending, delivered or failed status. Successful delivery does not shorten retention or make the hook retryable. Order-deletion switches do not disable lifecycle payload pruning, including on paid orders. Sanitized delivery metadata remains for diagnostics and deduplication; a delivery without its payload cannot be retried.

### Running housekeeping

Composer installs the Kirby CLI with the plugin. Run housekeeping directly with its absolute path:

```bash
php /path/to/kirby/vendor/bin/kirby stripe-checkout:housekeeping
```

The command prints a JSON outcome with counts for selected, processed, deleted, recovered and failed Orders and a stable error code when applicable. `prunedDeliveries` counts expired lifecycle payloads removed during the run. One Order can contribute several payloads. Its delivery history stays intact.

One invocation processes its full selected batch of at most `batchSize` Orders. It saves continuation after each processed Order, so a later invocation resumes safely. Stripe recovery uses the same request and retry behavior as the plugin's other Stripe operations.

Housekeeping prunes expired payloads by their saved deadlines. Only Orders that need a Session lookup require Stripe access. If the server key is unavailable or Stripe cannot confirm a Session, housekeeping keeps that Order, counts one failure and continues with the remaining Orders. A run that needs no Stripe reads can succeed without a key.

If the Settings Page is missing, unreadable or has invalid effective settings, housekeeping still prunes expired payloads. It skips recovery and automatic deletion, even when PHP supplies retention settings. The run reports `partial_failure` with `housekeeping.settings_unavailable`. This affects the run as a whole, so `failedOrders` can be zero. Restore the Page or correct the settings and run housekeeping again. A readable Page with no retention overrides uses the normal defaults.

Configure an external scheduler to invoke the command. A daily run is a reasonable default for a small store:

```cron
0 3 * * * /usr/bin/php /path/to/kirby/vendor/bin/kirby stripe-checkout:housekeeping
```

Run it more frequently when the store regularly creates more Orders than `batchSize` can cover in one pass. If the site's effective configuration depends on its hostname, prefix the command with `KIRBY_HOST=store.example.com` so Kirby loads the matching domain configuration.

| Exit code | Meaning |
| --- | --- |
| `0` | The batch completed without per-Order failures. |
| `1` | The pass or its local state failed. |
| `2` | The pass completed with failed Orders or an unavailable retention policy. |
| `3` | Another housekeeping invocation already holds the lock. |
| `4` | The configured batch size could not be resolved. No Orders were processed. |

Cron owns cadence. Without a cron entry or direct invocation, housekeeping does not run. The plugin does not add a request hook, worker, queue or internal scheduler, and it cannot detect whether the host configured cron.

The Diagnostics tab also offers one explicit housekeeping run to a role with both `diagnostics.read` and `housekeeping.run`. After confirmation, it calls this same runner with the configured batch limit, continuation state and non-overlapping lock. The refreshed Diagnostics view shows the latest retained outcome. This does not create a separate cleanup path or schedule later work; the CLI remains the entry point for external scheduling.

## Built-in cart

The session cart is enabled by default. Set the PHP-only `cart.enabled` option to `false` to disable it; `$site->stripeCheckout()->cart()` then returns `null` without opening a session and its routes are not registered. The optional PHP-only `cart.renderer` closure enables HTML fragments on those same routes. See [Cart](cart.md) for PHP usage and [Cart HTTP routes](cart-http.md) for requests and rendering.

## Order numbers

The optional PHP-only `orders.numberFormatter` closure changes the visible order number without changing the native UUID. See [Orders](orders.md) for its input and a configuration example. It is not a Panel setting.

## Session request customization

Checkout Session values that vary per order belong in the `programmatordev.stripe-checkout.session.parameters` Kirby filter rather than global configuration. The filter receives the complete standard request and immutable checkout context. See [Checkout Session requests](session-requests.md) for its contract, protected values, and retry behavior.

## Shipping quote customization

Use `shipping.resolver` when a project needs to replace configured zones completely. Use the `programmatordev.stripe-checkout.shipping.quote` Kirby hook to adjust the quote returned by either source for one Checkout. See [Shipping quotes](shipping.md) for both contracts.
