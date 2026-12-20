# Products and variants

The plugin can resolve published Kirby pages into trusted product snapshots. It does not require a particular product template or parent page.

Kirby is the default source for names, prices, images, SKUs, shipping behavior, and variants. A store can instead use read-only Stripe Prices while keeping product Pages and project-owned SKUs in Kirby.

## Minimum product fields

Configure the store currency and default shipping behavior first. A simple Kirby-priced product then needs only:

- its normal Kirby page title;
- an exact decimal `price` value.

Add only the reusable fields that fit the product blueprint:

```yaml
title: Product

fields:
  price:
    extends: fields/stripe-checkout/price
  stripePrice:
    extends: fields/stripe-checkout/stripe-price
  description:
    extends: fields/stripe-checkout/description
  productImages:
    extends: fields/stripe-checkout/images
  sku:
    extends: fields/stripe-checkout/sku
  requiresShipping:
    extends: fields/stripe-checkout/requires-shipping
  options:
    extends: fields/stripe-checkout/options
```

Define each field once in the root `fields` map. If you use tabs or columns, reference the fields by name in the layout. The handles above match the plugin's default mapping. `productImages` deliberately avoids Kirby's existing `$page->images()` method. Omit fields the store does not use. The plugin does not add a product currency because every product uses the configured store currency.

The complete reusable set is `name`, `price`, `stripe-price`, `tax-code`, `description`, `images`, `sku`, `requires-shipping`, and `options`, all below `fields/stripe-checkout/`. The Page title is the default product name. If a separate name field is needed, extend `fields/stripe-checkout/name` under the chosen handle and map `products.fields.name` to it.

Including both price fields lets the store switch its configured price source without changing the blueprint. Both fields remain visible in the Panel, but only the active source is editable. The inactive value is preserved and ignored. Stores that will never switch can include only the relevant field.

Prices remain exact decimal strings in content. A stored value such as `16` is rendered as `€16.00` for an English EUR context, while a zero-decimal currency uses no decimal places. See [Money and currency](money.md).

## Existing product blueprints

You do not need to use the reusable fields. Map the semantic product roles to fields you already have:

```php
<?php

return [
    'programmatordev.stripe-checkout' => [
        'products' => [
            'fields' => [
                'name' => 'productName',
                'description' => 'summary',
                'images' => ['thumbnail', 'gallery'],
                'price' => 'unitPrice',
                'requiresShipping' => 'shippingOverride',
            ],
        ],
    ],
];
```

A mapping tells the resolver where to read content. It does not create aliases or new Page methods. Unknown mapping keys, invalid field handles, and duplicate image fields are rejected.

The available mappings and defaults are:

| Role | Default field | Notes |
| --- | --- | --- |
| `name` | `title` | Required resolved product name. |
| `description` | `description` | Optional; map it to `null` to disable it. |
| `images` | `productImages` | One field, an ordered list, or `null`. |
| `sku` | `sku` | Optional simple-product SKU. |
| `price` | `price` | Exact default price in Kirby price mode. |
| `stripePrice` | `stripePrice` | Selected Stripe Price in Stripe price mode; stores its scalar ID. |
| `taxCode` | `taxCode` | Optional Stripe product classification, read only for Kirby prices with Automatic Tax enabled. |
| `requiresShipping` | `requiresShipping` | `inherit`, `yes`, or `no`. |
| `options` | `options` | Product options and generated variants. |

The image fields are read in order and duplicate URLs are removed. The first eight usable HTTP(S) images are exposed in the resolved snapshot because that is Stripe Checkout's limit. Extra selected images remain in Kirby; `metadata()['imagesTruncated']` reports that the projection was shortened.

## Product Tax Codes

For Kirby prices with Automatic Tax enabled, add this optional field to your product blueprint:

```yaml
fields:
  taxCode:
    extends: fields/stripe-checkout/tax-code
```

Select a classification from the searchable Stripe catalogue. The field stores only its `txcd_...` ID. Use `products.fields.taxCode` to map an existing field instead. The default language owns this technical value.

Leaving the field empty lets Stripe use the account's preset product tax code. The plugin does not infer a classification from the product name, require a Settings shortlist, or calculate tax itself. With Automatic Tax disabled or Stripe prices selected, the local field is ignored; Stripe Product data is authoritative in Stripe price mode.

For Kirby products, `taxCode()` returns the product default. Each variant can override it in its drawer. The built-in resolver applies the product default when the override is empty. In Stripe price mode, local `taxCode()` is `null` and the classification is available from `stripePrice()->taxCode()`.

If you use a custom resolver, pass the effective `TaxCode` to each `ProductVariant` when `$context->settings()->usesLocalTaxCodes()` is true. For example, use `taxCode: $variantTaxCode ?? $productTaxCode` to inherit the product default. Passing `null` leaves classification to Stripe's account preset, even if the product has its own code.

Reading `taxCode()` checks the ID against the last successfully cached Stripe catalogue. Cart and Checkout check only the selected item's code before purchase hooks run. An outdated code on another variant won't block the purchase. Exporting all variants with `toArray()` checks every exported code.

These checks never fetch or refresh the catalogue. A missing catalogue raises `tax.catalogue_unavailable` when a code needs checking. Malformed or unknown codes raise `tax.code_invalid`.

Authorized Panel access loads the catalogue initially and refreshes it after 30 days. Failed automatic refreshes wait 24 hours before retrying; the picker also has an explicit refresh button. Missing saved codes stay visible with a warning, never silently replaced. There is no Settings shortlist or additional setup step. The variant field/column appears only for Automatic Tax with Kirby prices; switching settings preserves dormant values.

`TaxCode::requiresPerformanceLocation()` returns `true` or `false` when requirement metadata is attached, or `null` when it is unknown. Checking catalogue membership leaves ID-only values unchanged and does not inspect the Session request filter.

With Automatic Tax enabled, the initiating order freezes the effective local classification and the Session request maps it to the inline Stripe Product. Retrying an uncertain request reuses that exact request instead of rereading edited product fields. See [Automatic Tax configuration](configuration.md#automatic-tax-configuration) and [Stripe's product tax-code guide](https://docs.stripe.com/tax/products-prices-tax-codes-tax-behavior).

Some categories, such as event admission, need a performance location in addition to a Tax Code. The Panel warns when a selected code requires one, including variant overrides. Selecting a code does not configure that location: the plugin does not currently provide a location picker or create locations. A performance location is a merchant-defined address saved in your Stripe account, not part of a global Stripe catalogue. Use the [complete Session request filter](session-requests.md#tax-customization) to supply Stripe's product `tax_details`. Without the required location, Stripe rejects Session creation rather than asking the buyer to enter it. The warning does not block saving or the developer's filter. Merchant registrations remain managed in Stripe.

## Variants

Use one model for every customer choice. A T-shirt can have a Colour option and a Size option; the Panel generates the complete set of colour-and-size combinations. You do not need to decide whether a choice is a “variant” or an “option.”

Each generated variant has a stable internal ID and can define:

- whether the combination is active;
- its own SKU;
- a price override;
- a shipping override;
- an optional Tax Code override for Automatic Tax with Kirby prices.

In Stripe price mode, the variant price control uses the same searchable Stripe Price selector as the product default. It never asks an editor to paste a raw Price ID.

An empty variant price inherits the product price. `inherit` shipping first uses the product override and then the store default. A variant SKU does not inherit the simple-product SKU.

Options and values can be renamed without changing their stable IDs. On multi-language sites, the default language owns IDs, combinations, availability, SKUs, prices, and shipping facts. Other languages translate only product and option names. The resolved snapshot keeps the language-specific names used for the customer flow.

### Variant presets

The Settings tab can store reusable presets such as Colour and Size. Importing a preset creates an independent copy with fresh IDs in the current product. Later edits to a preset do not rewrite products that already imported it.

Presets are technical editor templates stored in the default language. Translate the copied option and value names on each product. This avoids a live cross-language relationship between every preset and product.

## Rendering options

Convert the configured options field with Kirby's normal field API. The result contains the localized names and effective variant data needed to render and match controls:

```php
<?php

/** @var Kirby\Cms\Page $page */

$view = $page->options()->toProductOptions();

foreach ($view->options() as $option) {
    echo esc($option->name());
}

$variant = $view->matchVariant([
    'colourOption0001' => 'blueValue000001',
    'sizeOption0000001' => 'largeValue00001',
]);

if ($variant !== null) {
    $variant->sku();
    $variant->price();
    $variant->stripePrice();
    $variant->requiresShipping();
    $variant->taxCode();
}
```

`price()`, `stripePrice()`, and `requiresShipping()` contain the effective values after applying the product and store fallbacks. In Kirby price mode, `price()` returns an exact Brick `Money` and `stripePrice()` returns `null`. In Stripe price mode, `price()` returns `null` and `stripePrice()` returns the cached validated `StripePrice`. The variant SKU remains `null` when it is not configured because it does not inherit the simple-product SKU.

`taxCode()` returns the effective validated `TaxCode` when Automatic Tax and Kirby prices are enabled, or `null` when no code is configured or local classification is inactive. The built-in Kirby resolver applies the product code to empty variant codes. Stripe Prices retain their Stripe Product classification instead.

Use the mapped field handle when it differs from the default:

```php
$view = $page->variants()->toProductOptions();
```

For programmatic code that starts with a Page reference instead of a field, use `$site->stripeCheckout()->productOptions($reference)`.

`toArray()` provides a JSON-safe projection with option and value names, variant IDs, complete selected-option maps, active state, SKU, effective price, shipping behavior, and the nullable effective Tax Code ID. Browser values are presentation feedback only; submit the option/value IDs and let the server resolve them again.

For example, expose the projection to JavaScript through an escaped data attribute and match the currently selected IDs:

```php
<?php

use Kirby\Data\Json;

/** @var ProgrammatorDev\StripeCheckout\Product\ProductOptions $view */
?>

<form data-product-options="<?= esc(Json::encode($view->toArray()), 'attr') ?>">
    <?php foreach ($view->options() as $option): ?>
        <label>
            <?= esc($option->name()) ?>
            <select name="stripeCheckoutSelectedOptions[<?= esc($option->id(), 'attr') ?>]">
                <?php foreach ($option->values() as $value): ?>
                    <option value="<?= esc($value->id(), 'attr') ?>">
                        <?= esc($value->name()) ?>
                    </option>
                <?php endforeach ?>
            </select>
        </label>
    <?php endforeach ?>
</form>

<script>
const form = document.querySelector('[data-product-options]');
const { variants } = JSON.parse(form.dataset.productOptions);
const selectedOptions = Object.fromEntries(
    [...form.querySelectorAll('select')].map(select => [
        select.name.match(/\[([^\]]+)\]/)[1],
        select.value,
    ]),
);
const variant = variants.find(candidate =>
    candidate.enabled
    && Object.entries(selectedOptions).every(([optionId, valueId]) =>
        candidate.selectedOptions[optionId] === valueId
    )
);

if (variant) {
    const price = variant.price ?? variant.stripePrice.price;
    console.log(price, variant.sku, variant.requiresShipping);
}
</script>
```

## Resolving a product

Pass an untrusted page reference, quantity, and optional selected options through `ProductRequest`:

```php
<?php

use ProgrammatorDev\StripeCheckout\Product\ProductRequest;

/** @var Kirby\Cms\Site $site */

$request = new ProductRequest(
    reference: 'products/t-shirt',
    quantity: 2,
    selectedOptions: [
        'colourOption0001' => 'blueValue000001',
        'sizeOption0000001' => 'largeValue00001',
    ],
);

$product = $site->stripeCheckout()->resolveProduct($request);
```

Quantity defaults to `1` and must be a positive integer. Zero does not mean removal. The plugin imposes no store-specific maximum; a custom resolver can reject quantities according to the store's rules.

The default resolver accepts the same useful Page locator forms as Kirby, rejects drafts and missing pages, validates the complete request, and normalizes the result to the Page's canonical `page://...` UUID. The returned `Product` is an immutable snapshot containing the exact price, effective shipping boolean, localized option names, optional SKU and images, and matched variant ID.

In Kirby price mode, `Product::price()` returns a `Price` value; its `price()` method returns the exact Brick `Money`. In Stripe price mode, `Product::price()` returns a `StripePriceReference`, which still needs a Stripe lookup. A converted `StripePrice` exposes its exact Brick `Money` through `price()` as well.

`$product->image()` returns the first mapped Kirby File for crops, thumbs, and file metadata; cart items expose the same File through `$item->image()`. It returns `null` for missing images or external URL-only sources. `$product->imageUrls()` retains the resolved URLs in their existing order for Stripe and serialization boundaries, and for external-image fallback. Native File objects are not stored in the cart session.

A custom resolver that already has a Kirby File can provide `image: $file` alongside `imageUrls`, whose first URL must match `$file->url()`. URL-only resolvers leave `image` unset; the plugin does not download external images or reconstruct Files from URLs.

Resolution is read-only. It does not change stock, create an order, create a Checkout Session, or contact Stripe. In Stripe price mode it returns a validated `StripePriceReference`; the internal charging path retrieves that Price and its Product freshly before the reference can become an effective line.

## Stripe Price mode

Set the store price source to Stripe, choose the store currency, and configure a Stripe server key that can read Prices and Products. The `stripe-checkout-price` field then opens a searchable, single-value picker containing eligible active one-time Prices in that currency.

Provider IDs are retained as opaque references. A saved ID is not proof that a Price exists or is eligible: preparing Checkout retrieves the exact Price and verifies its Product, currency and supported pricing behavior. Product tax classifications still require exact catalogue membership when Automatic Tax uses Kirby prices.

The picker lists Stripe Products first, with their first image and number of eligible Prices. Choose a Product to see its Prices, identified by the optional nickname, amount, and currency. The saved field keeps showing the Product and Price summary after the Page reloads, but stores only the scalar `price_...` ID.

### Reading a Stripe Price

Convert the configured field through Kirby's normal Field API when a template needs the cached Stripe Product and Price details:

```php
<?php

/** @var Kirby\Cms\Page $page */
/** @var Kirby\Cms\Site $site */

$stripePrice = $page->stripePrice()->toProductStripePrice();

if ($stripePrice !== null) {
    echo esc($stripePrice->name());
    echo esc($site->stripeCheckout()->formatMoney($stripePrice->price()));

    $stripePrice->priceId();
    $stripePrice->productId();
    $stripePrice->description();
    $stripePrice->images();
    $stripePrice->nickname();
    $stripePrice->taxBehavior();
    $stripePrice->taxCode();
}
```

Use the mapped field handle when it differs from `stripePrice`. An empty field returns `null`. A malformed ID or a Price that is no longer present in the eligible catalogue raises an `InvalidProductException` instead of returning incomplete data.

Generated variants are already converted storefront values. In Stripe mode, `stripePrice()` returns the cached `StripePrice` directly:

```php
$variant = $page->options()->toProductOptions()->matchVariant($selectedOptions);
$stripePrice = $variant?->stripePrice();

if ($stripePrice !== null) {
    echo esc($site->stripeCheckout()->formatMoney($stripePrice->price()));
}
```

In Kirby mode, the same variant instead exposes an exact Brick `Money` through `price()` and returns `null` from `stripePrice()`. Exactly one price-source accessor is populated. The Panel may preserve inactive-source values, but they are not exposed as effective storefront data.

This converter uses the same automatically refreshed catalogue as the Panel picker, so it is suitable for storefront display without contacting Stripe on every request. It is not charging authority: Checkout retrieves and validates the Price and Product freshly before creating the Session.

The catalogue is a Kirby-native, read-only cache for Panel convenience:

- the first authorized lookup fills an empty catalogue;
- opening or searching the picker refreshes a catalogue whose last successful refresh is at least 24 hours old;
- after a failed automatic refresh, the last successful catalogue remains available and another automatic attempt waits 15 minutes;
- the picker dialog's refresh button retrieves every Stripe result page;
- searching and pagination then use the local catalogue;
- a failed refresh keeps the last successful catalogue and marks it as stale;
- a refresh immediately rehydrates the saved selection; if it is no longer eligible, its ID is preserved with a warning;
- a Price chosen in the dialog is also checked after refresh; if it is no longer eligible, choose another Price before confirming;
- saving a variant updates its cached Price preview even when the Price ID stays the same;
- a saved selection is hydrated from the cache without contacting Stripe on every Page load;
- a saved ID is preserved even if the catalogue is unavailable or that Price is no longer eligible.

The catalogue is isolated by Stripe credentials and store currency. Changing keys starts with an empty catalogue for the new credentials instead of reusing another account's or test/live mode's data.

The cache is never charging authority. Before later order creation, the selected Price and associated Product are retrieved freshly and revalidated. Supported Prices must be active, fixed, per-unit, one-time Prices whose default currency exactly matches the store currency and whose Product is active and named. Recurring, tiered, customer-chosen, fractional-provider-unit, quantity-transformed, or otherwise ambiguous Prices are rejected. Extra `currency_options` are ignored.

Stripe supplies the authoritative Product name, description, images, amount, currency, and tax facts in this mode. Kirby's local SKU and selected option labels remain project-owned snapshots; local Product presentation fields are not merged into Stripe Product data.

## Custom product resolver

Most Kirby stores do not need a custom resolver. If products are normal Kirby pages with different field names, keep the built-in resolver and configure the `products.fields` mapping instead.

Replace the resolver when finding or assembling a product requires a genuinely different data source or business rule, for example:

- products stored in an ERP, external API, or database;
- lookup by SKU or another project-specific identifier instead of a Kirby Page reference;
- authoritative prices or availability supplied by an external catalogue;
- configurable products that cannot be represented by the standard variant model;
- store-specific product rules that require a complete custom resolution step.

Configure either a `ProductResolverInterface` object or a typed PHP closure:

```php
<?php

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;

return [
    'programmatordev.stripe-checkout.products.resolver' => static function (
        ProductRequest $request,
        ProductResolutionContext $context,
    ): Product {
        $currency = $context->settings()->currency()
            ?? throw new LogicException('The product context requires a store currency.');

        return new Product(
            request: $request,
            name: 'External product',
            requiresShipping: false,
            price: new Price(Money::of('9.50', $currency)),
        );
    },
];
```

A custom resolver replaces the Kirby Page resolver. The plugin still checks that it did not change the requested quantity or selected options and that its price source and currency match the store configuration. Expected lookup and validation failures use the public `Product\Exception` family with stable `errorCode()` values.

Keep cart changes outside the product resolver. For example, add a promotional gift only after the original item has been added successfully.

## Current boundary

Kirby and Stripe Price product resolution, the [PHP cart API](cart.md), [cart HTTP routes](cart-http.md), native orders, protected browser [Checkout](checkout.md), embedded Session resume, revision-safe Cart clearing, and [signed webhooks](webhooks.md) are available.
