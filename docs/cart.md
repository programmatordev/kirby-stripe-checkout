# Cart

The built-in cart works with Kirby's normal browser session. It needs no separate storage setup. Configure the store currency and product fields first; see [Configuration](configuration.md) and [Products](products.md).

Use the PHP API below or the built-in [HTTP routes](cart-http.md) for browser interactions. The saved Cart can supply the protected browser [Checkout](checkout.md) flow.

## Add and change items

Establish the intended Kirby user before calling `cart()` or preparing Cart Checkout with `checkout()`. If you use impersonation, keep the Cart operation inside the impersonation callback. Both methods share [one Cart per request](#session-behavior-and-disabling).

```php
<?php

/** @var Kirby\Cms\Site $site */
/** @var Kirby\Cms\Page $page */
$cart = $site->stripeCheckout()->cart();

if ($cart !== null) {
    $cart->add($page->id()); // Quantity defaults to 1.
    $cart->add($page->uuid()->toString(), quantity: 2);

    $item = $cart->items()[0];
    $cart->update($item->id(), quantity: 4); // Set an absolute quantity.
    $cart->remove($item->id());
    $cart->clear();
}
```

These are server-side examples, not code to run unconditionally when displaying a page. In a custom controller or route, validate the request and check Kirby's CSRF token before a visitor-triggered mutation. The PHP methods validate Cart changes but do not perform HTTP authorization or CSRF checks for you.

`add()` takes a product reference: any string locator supported by Kirby's native Page lookup, or a reference understood by your [custom product resolver](products.md#custom-product-resolver). Published Page references are stored as stable Page UUIDs.

For a product with options, pass stable option/value IDs, not labels or a variant ID:

```php
$cart->add($page->id(), quantity: 1, options: [
    'size-option-id' => 'large-value-id',
    'colour-option-id' => 'blue-value-id',
]);
```

Adding the same product and options again increases the existing quantity. Different options create separate lines. `update()` and `remove()` therefore take a **cart item ID**, not a product reference. Quantities must be positive integers; use `remove()` instead of setting zero. A cart supports up to 100 different lines.

Templates, snippets and the Cart renderer share one Cart for the current request. Each successful mutation updates that Cart and returns it. Existing CartItem objects remain immutable. Changes from another browser tab appear on the next request.

## Set the shipping country

The cart can retain a shipping country before Checkout so the shipping flow can resolve the applicable options. Pass an uppercase country code supported by Stripe Checkout, or `null` to clear it:

```php
<?php

/** @var ProgrammatorDev\StripeCheckout\Cart\Cart $cart */
$countries = $cart->shippingCountryOptions(); // ['PT' => 'Portugal', ...]
$cart->updateShippingCountry('PT');
$cart->shippingCountry(); // 'PT'

$cart->updateShippingCountry(null);
```

This country is bounded quote input, not a saved address. Stripe Checkout still collects the authoritative shipping address. Updating the shipping country uses the same revision protection as item updates; setting the current value again is a no-op and keeps the revision unchanged.

`shippingCountryOptions()` returns localized `code => name` choices for the current Cart. It is empty for an empty or digital-only Cart. See [shipping country choices](shipping.md#shipping-country-choices) for how the default list is built and how to supply your own.

```php
<select name="shippingCountry">
    <?php foreach ($cart->shippingCountryOptions() as $code => $name): ?>
        <option value="<?= esc($code, 'attr') ?>"<?= $cart->shippingCountry() === $code ? ' selected' : '' ?>>
            <?= esc($name) ?>
        </option>
    <?php endforeach ?>
</select>
```

## Preview shipping

`shippingQuote()` resolves the current products, shipping country, language, user, and shipping configuration together:

```php
<?php

use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;

/** @var ProgrammatorDev\StripeCheckout\Cart\Cart $cart */
$quote = $cart->shippingQuote();

if ($quote?->status() === ShippingQuoteStatus::Available) {
    foreach ($quote->options() as $option) {
        echo esc($option->label());
        echo esc($site->stripeCheckout()->formatMoney($option->amount()));
    }
}
```

The result is:

- `null` for an empty or entirely digital cart;
- `available` with one to five ordered options;
- `country_required` when the customer needs to choose a shipping country first; or
- `unavailable` with a safe `shipping.*` reason code.

Quote options are an optional preview of what Checkout will offer. They are not selectable Cart state: Stripe preselects the first supplied option and owns the customer's final choice. Checkout creation will resolve products and shipping again rather than trusting a previously displayed quote.

Each available `ShippingOption` exposes `key()`, `label()`, exact `amount()`, optional `deliveryEstimate()`, `taxBehavior()` and `taxCode()`. A country-required quote is not a Cart error. An unavailable quote is blocking. Shipping-resolution failures add the translated `shipping.unavailable` Cart error, while leaving a valid merchandise `subtotal()` readable; an existing product or configuration error is not duplicated as a shipping error.

## Read the cart

```php
<?php

/** @var Kirby\Cms\Site $site */
$stripeCheckout = $site->stripeCheckout();
$cart = $stripeCheckout->cart();

foreach ($cart?->errors() ?? [] as $error) {
    echo esc($error->message());
}

if ($cart?->isAvailable()) {
    foreach ($cart->items() as $cartItem) {
        echo esc($cartItem->product()?->name() ?? 'Unavailable product');
        echo ' × ' . $cartItem->quantity();

        if ($cartItem->subtotal() !== null) {
            echo esc($stripeCheckout->formatMoney($cartItem->subtotal()));
        }
    }

    if ($cart->subtotal() !== null) {
        echo esc($stripeCheckout->formatMoney($cart->subtotal()));
    }
}
```

- `items()` returns an array of CartItem objects; `item($id)` returns one or `null`.
- `count()` counts lines; `totalQuantity()` adds their quantities.
- `isEmpty()` tells you whether any selections remain.
- `isAvailable()` tells you whether Cart setup succeeded. An empty Cart can be available, as can a Cart with item or shipping errors.
- `currency()` returns a Brick Money Currency, or `null` when setup is incomplete.
- `$item->product()` returns the whole catalogue product. `$item->variant()` returns the selected variant for a configurable product. Both can be `null` when unavailable.
- `$item->sku()` and `$item->requiresShipping()` describe the selected item. `$item->request()` retains its reference, quantity and option IDs.
- `$item->price()` returns the effective unit price after [purchase hooks](products.md#purchase-hooks), including any quantity discount.
- `$item->image()` returns the first mapped Kirby File for crops, thumbnails and file metadata. It returns `null` for unavailable products and empty galleries.
- `$item->imageUrls()` returns the same ordered list as the Cart JSON response, up to eight distinct HTTP(S) URLs. Use `$item->product()?->images()` for the [full Kirby gallery](products.md#product-images).
- `$item->subtotal()` returns that price multiplied by the quantity. Both amounts are exact Brick Money values, or `null` when the item cannot resolve.
- `$cart->subtotal()` adds the item subtotals. It covers merchandise only, before shipping, discounts, or tax adjustments. It is never a partial total: any unresolved line makes it `null`. An empty, configured cart has a zero subtotal.

For example, three shirts priced at `16.00 EUR` each have `price()` of `16.00 EUR` and an item `subtotal()` of `48.00 EUR`.

```php
<?php

/** @var ProgrammatorDev\StripeCheckout\Cart\CartItem $item */
$thumbnailUrl = $item->image()?->crop(400, 400)->url();
```

In Stripe Price mode, the storefront can use the local Kirby gallery while Stripe displays its own product images at Checkout.

### List an item's chosen options

`$item->options()` returns typed SelectedOption objects with stable IDs and names in the current site language:

```php
<?php

/** @var ProgrammatorDev\StripeCheckout\Cart\CartItem $item */
foreach ($item->options() as $option) {
    echo esc($option->optionName()) . ': ' . esc($option->valueName()); // Size: Large

    $option->optionId(); // Stable option ID.
    $option->valueId();  // Stable chosen value ID.
}
```

These are the item's chosen values. A simple product and an unresolved item both return an empty array. Check `$item->product() === null` to identify an unresolved item. The stored ID map remains available through `$item->request()->selectedOptions()`.

### Resolution and errors

The cart saves product references, quantities and selected option IDs. Prices and product details stay out of the session.

For a cart badge, use `$cart->totalQuantity()`. It reads the saved selections without looking up products, fetching prices or calculating shipping. The same applies to `count()`, `isEmpty()`, `revision()` and `shippingCountry()`. Counts include unavailable items.

On a fresh Cart, the first call to a method such as `isAvailable()`, `items()`, `subtotal()` or `errors()` resolves the current products, prices and shipping quote together. Further reads reuse those results until a successful Cart change or a change of user or site language. Calling `cart()` again in the same request does not refresh the catalogue.

Checkout resolves the purchase again on a fresh submission. For Stripe-priced products, the plugin retrieves and validates the Stripe Price directly and reuses it within each operation.

If store configuration prevents Cart setup, `$cart->isAvailable()` returns `false` and `$cart->errors()` reports the problem once. The Cart skips product and shipping resolution. `items()` and `shippingCountryOptions()` are empty and `item()`, `subtotal()` and `shippingQuote()` return `null`. Counts, shipping country and revision still reflect the saved Cart. You can remove a known item or clear the Cart. Restoring settings makes the saved selections visible again.

If a specific product becomes unavailable, both `$item->errors()` and `$cart->errors()` include the item error. Each CartError has a stable `code()`, translated `message()`, and optional `itemId()`. Messages can be customized using [translation overrides](translations.md). `hasErrors()` does not guarantee whether a later Checkout attempt will succeed.

## Revisions and rejected changes

Item updates, removals, shipping-country changes, and clearing use the Cart object's current `revision()` by default. Adding is relative and always applies to the latest stored cart.

For forms or other requests, include the revision displayed with the cart and pass it explicitly. Reading a new Cart on submission and using its default revision would lose protection against changes made in another browser tab.

```php
<?php

use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Cart\Exception\CartException;

/** @var Cart $cart */
/** @var string $itemId Validated submitted cart-item ID. */
/** @var int $quantity Validated submitted quantity. */
/** @var string $submittedRevision Validated revision from the displayed form. */
try {
    $cart->update($itemId, $quantity, revision: $submittedRevision);
} catch (CartException $error) {
    echo esc($error->error()->message());
}
```

On `cart.revision_conflict`, the plugin rejects the change and refreshes `$cart` in place with the stored selections. `$error->cart()` returns that same object. Redisplay the Cart and let the shopper review it before making another change. A call without an explicit revision now uses the refreshed revision, so automatically retrying could overwrite the shopper's changes.

The original submitted revision and any Checkout form issued for it remain stale. Call `checkout()` again when rendering the refreshed Cart.

Error objects never include raw Stripe or custom-resolver exception messages. Misconfigured structural options may throw the existing ConfigurationException before a Cart can be created. Use the Panel diagnostics to correct them.

## Session behavior and disabling

The Cart belongs to the browser session. Logging in, logging out or impersonating another user keeps the same Cart. Previously issued Checkout actions and accepted Orders remain bound to their original guest or user, so call `checkout()` again after authentication changes.

If you change users after loading the Cart, subsequent reads use the active user's prices but keep the displayed selections. Start a new request to display the latest stored selections after login.

Two forms can show the same Cart revision and still start separate purchases. If a Checkout response is lost, retry with the [original submission data](checkout.md#browser-ownership-and-lifetime). Submitting a newly issued form can create another Order while the first Stripe Session is still payable.

The first Cart access in each request [checks for webhook completion](checkout.md#browser-returns) locally, including when `checkout()` runs first. The plugin checks again before a Cart change if the active user has changed since the last check, and on every fresh Cart submission. It clears the Cart only if its UUID, revision, browser and active user or guest match the completed Checkout.

Kirby's normal session lifetime controls expiry. The plugin does not request a long session, add its own cookie, or need cron. Unrelated plugin operations do not create a cart session. If stored cart data is malformed, only the cart is reset and a safe `cart.session_reset` diagnostic is written to PHP's error log.

To disable the built-in cart, configure this PHP-only option:

```php
'programmatordev.stripe-checkout' => [
    'cart' => ['enabled' => false],
],
```

Then `cart()` returns `null` without opening a session, and the built-in cart routes are not registered. This switch is not an editable Panel setting.
