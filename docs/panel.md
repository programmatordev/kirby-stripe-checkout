# Panel and diagnostics

## Automatic setup

Composer installation automatically adds a **Stripe Checkout** area to Kirby's default Panel menu. On first boot, the plugin creates the protected `stripe-checkout` Settings draft before the Orders container. If creation fails, Kirby retries setup on the next boot.

If `stripe-checkout-orders` already exists, even when empty, the plugin won't recreate missing Settings with default cleanup rules. Restore the original `content/_drafts/stripe-checkout` directory from a backup. On a new installation, move any unrelated Page using the reserved `stripe-checkout-orders` ID.

The area is Kirby's native Page view, with plugin-owned Overview, Orders, Settings, and Diagnostics blueprint tabs. Kirby provides the fields, validation, versions, permissions, locks, and save flow without a duplicated editor component. No separate setup action is required.

The schema and layout are plugin-owned so conditional settings, locks, translations, validation, and documentation remain consistent. Projects cannot replace the `stripe-checkout` blueprint. Keep unrelated project settings in the Site blueprint or another project-owned Page.

If the fixed identifier already belongs to unrelated content or Kirby cannot create the Page, the plugin leaves existing content unchanged. The Panel area reports the problem without preventing unrelated site requests.

## Permissions

Admins receive all plugin permissions. Custom roles opt in explicitly:

```yaml
permissions:
  access:
    panel: true
    stripe-checkout: true
  programmatordev.stripe-checkout:
    settings.read: true
    settings.update: true
    diagnostics.read: true
    prices.read: true
    taxCodes.read: true
    orders.read: true
    orders.update: true
    orders.reconcile: true
    orders.delete: true
    lifecycle.retry: true
    housekeeping.run: true
```

With Area access, any of `orders.read`, `settings.read` or `diagnostics.read` opens the corresponding tabs. Only Settings readers receive the saved and pending versions of the Settings Page or can access it through Kirby's API. Editing also requires `settings.update`. Opening the Settings Page directly in the Panel takes the reader to the Area so PHP overrides are visible there too.

Product editors can import saved option preset names and values without Settings access. Read-only Product views and secondary languages omit the presets.

`prices.read` allows a role to search and explicitly refresh the read-only Stripe Price catalogue from product fields. Page-update permission still controls whether the selected scalar Price ID can be saved.

`taxCodes.read` permits reading, searching, and refreshing the full Tax Code catalogue from product/variant pickers. Saving a selection still requires native Page-update permission. The Tax Code catalogue diagnostic reports only cached counts and successful/failed refresh times; it never checks Stripe Tax setup or account readiness and never refreshes Stripe itself.

Order lists and details require Stripe Checkout area access and `orders.read`. A shop operator can use both with `access.site: false`. Setting `access.stripe-checkout: false` also blocks Order access through native Page links and Kirby's Page API.

Order details use Kirby's native Page editor at `stripe-checkout/orders/{slug}`. For readers with Site access, existing Panel Page links redirect there and retain the selected tab.

`orders.update` additionally permits editing project-owned fields. Canonical payment and Order fields remain protected. See [Orders](orders.md) for blueprint customization. The Orders container and Orders tab are initialized automatically.

The remaining permissions authorize explicit operational requests. `orders.reconcile` and `orders.delete` also require `orders.read`; `lifecycle.retry` requires `orders.read` when retrying one failed order hook. In the Diagnostics tab, `housekeeping.run` starts one configured housekeeping batch using the same continuation state and non-overlapping lock as the CLI command. These permissions are disabled by default for custom roles. Eligible Orders expose native Panel actions for reconciliation, failed lifecycle-delivery retry and deletion. The operations remain authenticated Panel requests; the plugin exposes no public mutation routes.

Every authorized operational outcome uses the same response envelope. `code` is the HTTP status, `status` is `success`, `partial_failure` or `failed`, `result` contains only operation-specific successful output, and `error` is either `null` or a safe code plus explicit retryability:

```json
{
  "code": 200,
  "status": "success",
  "result": {
    "deleted": true
  },
  "error": null
}
```

Failed requests set `result` to `null`. A completed housekeeping batch can return `partial_failure` with its sanitized counters in `result` and its stable issue in `error`. `retryable` is true only when the operation specifically classifies a later explicit invocation as useful; the plugin never schedules or retries the action automatically. Authentication, area-access and permission failures keep Kirby's native Panel error response.

## Overview

Panel users with `orders.read` can see stats comparing the last 30 complete days with the preceding 30 days in the store's timezone. Successful orders count toward the period when the plugin records payment confirmation or a completed checkout that requires no payment. The paid order total and average include paid orders before refunds. The refunds figure includes successful refunds issued in the period, even when the original order is older. Monetary figures are shown separately by currency.

Below the stats, the Overview shows up to ten recent successful orders. The confirmation date shows when the plugin recorded success. On narrow screens, the table shows the order number and total. **View all successful orders** opens the Orders tab with the matching filters.

When disputes need a response, the Overview also shows up to five affected orders. Each order appears once, sorted by its earliest deadline among the disputes that still need a response. Orders with no recorded deadline appear after dated ones. On narrow screens, the list shows the order number and evidence deadline. **View all affected orders** opens the Orders tab with the **Needs response** dispute filter.

The stats and tables use local Orders and reflect the latest Stripe state the plugin has recorded. Unrelated purchase history does not affect the report. If the Order store is unavailable or a value needed for the report cannot be read, Overview shows an error and withholds the stats and tables to avoid showing partial results.

Order timestamps use the store timezone and the operator's Panel locale. Order tables show hours and minutes, and the order detail includes seconds.

## Orders index

The Orders tab uses Kirby's native table to show the complete local Order ledger, newest first and 25 records per page. The Filters drawer uses multiselect fields for every Checkout, payment, refund and dispute state, plus operational Event and hook failures. Clearing a field removes that category's constraint. The filter badge reports constrained categories, and the adjacent Clear filters action removes every constraint.

Search runs across the complete ledger when you pause typing. Changing the search returns to the first page. Clearing the text or closing search keeps the active filters. If a search fails, **Reset search** returns to the first page with those filters intact.

The Status column uses Kirby's compact native tags. An incomplete Order shows its Checkout state; a completed Order shows its payment state followed by refund and dispute states when they apply. Operational Event and hook states remain available as filters and in the individual Order rather than competing for space in the index table. Native partial search covers the order number, Page UUID, customer name and email, and known Stripe references. Filter, search and pagination state is reflected in the Panel URL so an index view can be shared or restored. If a shared page no longer exists, Orders shows the first page and updates the URL on the next search, filter or pagination action.

The index reads saved Order fields. An Order can still appear in the table if unrelated purchase history is unreadable. In that case, opening the Order shows an error and no actions are available from the detail view.

## Panel menu

The area stays registered even when omitted from a custom `panel.menu`. Use Kirby's normal menu option to reorder, rename, hide, or link directly to a tab:

```php
'panel.menu' => [
    'site',
    'stripe-checkout' => [
        'label' => 'Store',
        'link' => 'stripe-checkout?tab=settings',
    ],
    'users',
],
```

The area path is `stripe-checkout`. Its native blueprint tabs use `overview`, `orders`, `settings`, and `diagnostics` query values, for example `stripe-checkout?tab=diagnostics`. Menu visibility does not replace the area and plugin permission checks.

## Local diagnostics

The Diagnostics tab leads with a compact summary for Checkout setup, the Stripe account, webhooks and operations. Warnings and failures appear first with a direct remediation action when the plugin can offer one. Remaining checks are grouped into Stripe, operations, system and environment sections. Healthy Settings values that only repeat configured choices are omitted.

Diagnostics checks the [destinations required by the selected Checkout mode](configuration.md#store-settings) without visiting the URLs. A missing destination or an unsafe URL prevents new Checkouts. If Kirby cannot find the selected Page or the Page is a draft, Checkout continues and sends customers to the homepage in their language. Check the Page in Settings or its reference in the PHP configuration. If the Page is published and `content.uuid.index` is disabled, check that the Page is in Kirby’s UUID cache.

The Environment section shows the running PHP, Kirby and Stripe SDK versions and the ICU version used by PHP's `intl` extension. Composer and Kirby enforce version requirements.

Storage write access checks the content directory, `site/storage/stripe-checkout` and its `order-locks` subdirectory. For missing storage directories, Diagnostics checks the nearest existing parent without creating anything. The check runs as the web server user. A scheduled housekeeping command may run as a different user.

Local checks cover configuration and credential readiness, protected Page ownership, invalid order records, cached Price or Tax Code catalogue health, the latest housekeeping outcome and pending or failed events and lifecycle hook deliveries. See [Lifecycle hooks](orders.md#lifecycle-hooks) for how to interpret a pending delivery. Opening the tab never makes a Stripe API request, refreshes a catalogue or executes cleanup.

The authenticated remote diagnostic action is always explicit. A role with `diagnostics.read` can run it from the Diagnostics tab after confirming the read-only Stripe request. It checks the configured key and mode plus the exact canonical webhook endpoint, its enabled state, API version, and supported Events. Webhook endpoint discovery is paginated. Wildcard event configuration covers the supported event matrix; duplicate exact endpoint URLs warn. Restricted-key read limitations are reported as not verifiable.

The view shows the latest sanitized report from Kirby's cache when it matches the current Stripe secret key, canonical webhook URL and webhook API version expected by the installed Stripe SDK. A missing or mismatched report appears as **Not checked**. Clearing or disabling the cache also clears the displayed report. No credentials, endpoint IDs, provider messages, request bodies, or signing secrets are stored in the cache. Stripe does not return an existing webhook signing secret, so only a successfully verified delivery proves that the configured secret belongs to the endpoint.

A role with both `diagnostics.read` and `housekeeping.run` can start one [housekeeping batch](configuration.md#running-housekeeping) after confirmation. The action uses the same runner, batch limit, continuation state and lock as the CLI command. An invalid batch size disables the action. With a missing server key or unavailable cleanup settings, the action remains available to prune expired delivery payloads. The refreshed view shows the latest outcome.

Diagnostics reports independent configuration problems together. For example, a broken Cart renderer and an invalid shipping zone each get a separate entry. Each check reports its first failure with a stable code and a safe option path. After fixing it, check again for any remaining issues in that section.

- `configuration.root_invalid`, `configuration.type_invalid` and `configuration.value_invalid` identify malformed options or values.
- `configuration.option_unknown` identifies an unsupported property inside a shipping zone or custom field definition. Diagnostics ignores unrecognized PHP option names.
- `configuration.required_missing`, `configuration.credential_missing`, `configuration.credential_mode_mismatch` and `configuration.translation_invalid` identify operation or setup failures.
- `persistence.model_mismatch`, `persistence.owner_mismatch`, `persistence.schema_unsupported`, `persistence.content_invalid`, `persistence.write_failed`, and `persistence.verify_failed` identify protected Page failures.

Fix the reported PHP configuration path. For Page ownership errors, move unrelated content away from the fixed `stripe-checkout` ID before trying again. Diagnostics never include the rejected value for a sensitive path.

See [Configuration](configuration.md) for credentials, effective settings, and PHP locks.
