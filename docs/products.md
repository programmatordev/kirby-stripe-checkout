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

A mapping tells the resolver where to read content. It does not create aliases or new Page methods. The resolver ignores unknown mapping names and keeps the defaults for omitted mappings. It rejects invalid field handles and duplicate image fields.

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

Product names, option labels, SKUs and local metadata strings use single-line UTF-8 text. The plugin preserves long values without truncation. Stripe validates the final [inline Product name](https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-name), which includes the selected variant values.

Image fields are read in the configured order. For example, mapping `['thumbnail', 'gallery']` makes the first selected thumbnail the cover. Selecting the same Kirby file again in the gallery shows it only once. See [Product images](#product-images) for the difference between the storefront gallery and Checkout.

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

Cart and Checkout use the selected Tax Code ID even if the Panel catalogue is empty or out of date. Stripe validates the code when creating the Checkout Session. A rejected code needs correcting on the product or variant.

Authorized Panel access loads the catalogue initially and refreshes it after 30 days. Failed automatic refreshes wait 24 hours before retrying; the picker also has an explicit refresh button. Missing saved codes stay visible with a warning, never silently replaced. There is no Settings shortlist or additional setup step. The variant field/column appears only for Automatic Tax with Kirby prices; switching settings preserves dormant values.

`TaxCode::requiresPerformanceLocation()` returns `true` or `false` when requirement metadata is attached, or `null` when it is unknown.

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

Options and values can be renamed without changing their stable IDs. On multilingual sites, edit combinations, availability, SKUs, prices, shipping and Tax Codes in the default language. In other languages you can translate option and value names and inspect the generated variants in a read-only table and drawer. The resolved snapshot keeps the language-specific names used for the customer flow.

Open the menu next to **Add** to import presets or delete all options. **Delete all** asks for confirmation because it also removes the generated variants and their overrides. Discard the page changes before saving to undo the removal.

### Product option presets

In Settings, give each preset a distinct option name and enter each value separately. The import picker shows only the names. For example, save Size with S, M and L, then save Colour with Red and Blue.

On the product, choose **Import presets**, search by option name and select one or more presets. Selecting Size and Colour together on a product with no options generates six variants. Importing appends options to any existing ones and replaces the previous variants, so import before setting variant prices, SKUs and other overrides.

Each import creates an independent copy with fresh IDs. You can edit it on the product. Later edits to the preset leave existing products unchanged. On multilingual sites, create presets in the default language and translate the copied names on each product.

If a preset contains an invalid option or value, the Product editor omits that preset from the import menu. You can still edit the product and correct the preset in Settings.

## Rendering options

Use the [resolved product](#resolving-a-product) for localized option names and effective variants. Match the shopper's choices by stable option and value IDs.

```php
<?php

/** @var Kirby\Cms\Page $page */

$product = $page->toProduct();

foreach ($product->options() as $option) {
    echo esc($option->name());
}

$variant = $product->matchVariant([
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

`matchVariant()` returns `null` for incomplete, unknown or disabled combinations. A matching variant exposes the effective display price and shipping requirement. Its SKU remains `null` when absent. Use `$product->variants()` to list all combinations, including disabled ones.

`taxCode()` returns the effective `TaxCode` when Automatic Tax and Kirby prices are enabled, or `null` when no code is configured or local classification is inactive. The built-in Kirby resolver applies the product code to empty variant codes. Stripe Prices retain their Stripe Product classification instead.

To convert a particular Kirby field directly, use its field handle. This also works for a translated field or a mapped handle such as `variants`.

```php
$view = $page->options()->toProductOptions();
```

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
            <select name="options[<?= esc($option->id(), 'attr') ?>]" data-option-id="<?= esc($option->id(), 'attr') ?>">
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
    [...form.querySelectorAll('[data-option-id]')].map(select => [
        select.dataset.optionId,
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
    console.log(variant.price, variant.sku, variant.requiresShipping);
}
</script>
```

## Resolving a product

Use the Page method when rendering a product. If you have a reference instead, use the Site API. Both call the configured product resolver without selecting a variant or running purchase hooks.

```php
<?php

/** @var Kirby\Cms\Page $page */
/** @var Kirby\Cms\Site $site */

$stripeCheckout = $site->stripeCheckout();
$product = $page->toProduct();
$book = $stripeCheckout->product('products/book');

echo esc($product->name());

if ($product->options() === [] && ($price = $product->price()) !== null) {
    echo esc($stripeCheckout->formatMoney($price));
}
```

The built-in resolver accepts published Kirby Page locators and returns the canonical Page UUID through `$product->reference()`. Keep the Page for URLs and ordinary content. For example, the raw field can contain `inherit` while `$product->requiresShipping()` returns the store default.

A configurable product has base values and a list of variants. The base price or shipping requirement can be `null` if variants supply those values. Display the selected combination's price and shipping together. Using the base values for an invalid selection can advertise the wrong purchase.

```php
$variant = $product->matchVariant($selectedOptions);

if ($variant !== null && ($price = $variant->price()) !== null) {
    echo esc($stripeCheckout->formatMoney($price));
    $requiresShipping = $variant->requiresShipping();
}
```

Both `price()` methods return exact Brick `Money` for Kirby and Stripe prices, or `null` for an absent price. An invalid amount or unavailable Stripe Price can raise a product exception when read. Reading shipping alone does not look up Stripe Prices. The built-in resolver uses the cached catalogue for display. Checkout retrieves the current Stripe Price and Product before creating a Session.

### Product images

Use `$page->productImages()->toFiles()` to read a single Kirby field directly. For the complete mapped gallery, use `$product->images()`. The built-in resolver loads the files once, on the first call to `image()` or `images()`. Reading prices, shipping requirements or metadata skips the lookup.

`image()` returns the first image or `null`. `images()` returns a native `Kirby\Cms\Files` collection, including images selected from other pages. Both methods ignore files Kirby does not classify as images. If a translated field has no images, the built-in resolver uses the images from the same field in the default language. Reordering or removing files from the collection leaves the product unchanged.

```php
$cover = $product->image()?->resize(1000);
$gallery = $product->images()->offset(1);

foreach ($gallery as $image) {
    echo $image->crop(240, 240);
}
```

Custom resolvers can pass a Kirby `Files` collection with `images: $page->gallery()->toFiles()`. Omit `images` for a product without a gallery.

Cart and Checkout use the first eight distinct HTTP(S) URLs in gallery order, following [Stripe's limit for inline products](https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-images). The storefront keeps the entire gallery. In Stripe Price mode, Stripe uses its own product images at Checkout.

## Stripe Price mode

Set the store price source to Stripe, choose the store currency, and configure a Stripe server key that can read Prices and Products. The `stripe-checkout-price` field then opens a searchable, single-value picker containing eligible active one-time Prices in that currency.

Provider IDs are retained as opaque references. A saved ID is not proof that a Price exists or is eligible: preparing Checkout retrieves the exact Price and verifies its Product, currency and supported pricing behavior.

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
$variant = $page->toProduct()->matchVariant($selectedOptions);
$stripePrice = $variant?->stripePrice();

if ($stripePrice !== null) {
    echo esc($site->stripeCheckout()->formatMoney($stripePrice->price()));
}
```

Use `price()` for the display amount in either mode. Use `stripePrice()` for Stripe-specific details. It returns `null` for Kirby prices.

This converter uses the same automatically refreshed catalogue as the Panel picker, so it is suitable for storefront display without contacting Stripe on every request. It is not charging authority: Checkout retrieves and validates the Price and Product freshly before creating the Session.

The catalogue is a Kirby-native, read-only cache for Panel convenience:

- the first authorized lookup fills an empty catalogue;
- opening or searching the picker refreshes a catalogue whose last successful refresh is at least 24 hours old;
- after a failed automatic refresh, the last successful catalogue remains available and another automatic attempt waits 15 minutes;
- the picker dialog's refresh button retrieves every Stripe result page;
- searching and pagination then use the local catalogue;
- a failed refresh keeps the last successful catalogue and marks it as stale;
- a refresh immediately rehydrates the saved selection; if it is no longer eligible, its ID is preserved with a warning;
- the refresh button also rechecks the Price chosen in the dialog. If it is no longer eligible, choose another Price before confirming;
- selecting or reselecting a variant Price updates its preview. Changing only the SKU or availability leaves the preview unchanged;
- a saved selection is hydrated from the cache without contacting Stripe on every Page load;
- a saved ID is preserved even if the catalogue is unavailable or that Price is no longer eligible.

The catalogue is isolated by Stripe credentials and store currency. Changing keys starts with an empty catalogue for the new credentials instead of reusing another account's or test/live mode's data.

The cache is never charging authority. Before later order creation, the selected Price and associated Product are retrieved freshly and revalidated. Supported Prices must be active, fixed, per-unit, one-time Prices whose default currency exactly matches the store currency and whose Product is active and named. Recurring, tiered, customer-chosen, fractional-provider-unit, quantity-transformed, or otherwise ambiguous Prices are rejected. Extra `currency_options` are ignored.

Stripe supplies the authoritative Product name, description, images, amount, currency, and tax facts in this mode. Kirby's local SKU and selected option labels remain project-owned snapshots; local Product presentation fields are not merged into Stripe Product data.

## Custom product resolver

Most Kirby stores do not need a custom resolver. If products are normal Kirby pages with different field names, keep the built-in resolver and configure the `products.fields` mapping instead.

Use a custom resolver for an external catalogue or a project-specific lookup such as an ERP SKU. Supply a `ProductResolverInterface` implementation or a closure. Both take a reference and a `ProductResolutionContext` and return a complete catalogue `Product`.

Keep the resolver free of side effects. A single Cart read can look up the same product more than once, for example when a [revision conflict](cart.md#revisions-and-rejected-changes) refreshes the Cart. If you want to add a gift, do it in your Cart action.

This example sells one Kirby-priced product in euros. The resolver accepts the Page ID used by `toProduct()` and the canonical reference used for subsequent Cart and Checkout lookups.

```php
<?php

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductNotFoundException;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;

return [
    'programmatordev.stripe-checkout.products.resolver' => static function (
        string $reference,
        ProductResolutionContext $context,
    ): Product {
        if (!in_array($reference, ['products/book', 'book'], true)) {
            throw new ProductNotFoundException();
        }

        return new Product(
            reference: 'book',
            name: 'Book',
            requiresShipping: true,
            price: new Price(Money::of('10.00', 'EUR')),
        );
    },
];
```

For configurable products, pass a `ProductOptions` instance as `productOptions`. Each `ProductVariant` supplies its effective price, shipping requirement and tax classification. The plugin checks the price source and currency and selects the requested combination at purchase time. Use `StripePriceReference` for Stripe prices.

## Purchase hooks

Use these optional Kirby hooks for purchase rules with either resolver. Both receive the catalogue `Product $product`, optional `?ProductVariant $variant`, canonical `ProductRequest $request` and `ProductResolutionContext $context`. Request only the named arguments you need.

For example, limit the book above to five copies and charge €8 per copy for three or more.

```php
<?php

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;

return [
    'hooks' => [
        'programmatordev.stripe-checkout.purchase.validate' => function (ProductRequest $request): void {
            if ($request->reference() === 'book' && $request->quantity() > 5) {
                throw new ProductUnavailableException();
            }
        },
        'programmatordev.stripe-checkout.purchase.price' => function (
            Money|StripePriceReference $price,
            ProductRequest $request,
        ): Money|StripePriceReference {
            if ($request->reference() === 'book' && $request->quantity() >= 3 && $price instanceof Money) {
                return Money::of('8.00', 'EUR');
            }

            return $price;
        },
    ],
];
```

The plugin merges identical selections before running the hooks. A validation exception stops pricing and prevents the Cart write. Each pricing hook receives the previous price. Preserve the source and currency. For Stripe pricing, return a `StripePriceReference` for the alternative Price and let Stripe supply the amount.

Cart reads, edits and new Checkout submissions can repeat these hooks. Keep them free of side effects. [Recovering a saved Order](checkout.md) skips both purchase hooks, so a later stock or price change cannot block the original purchase. Add a promotional gift in your Cart action after the original addition succeeds. See the [PHP Cart API](cart.md) for accepted unit prices and subtotals.

## Current boundary

Kirby and Stripe Price product resolution, the [PHP cart API](cart.md), [cart HTTP routes](cart-http.md), native orders, protected browser [Checkout](checkout.md), embedded Session resume, revision-safe Cart clearing, and [signed webhooks](webhooks.md) are available.
