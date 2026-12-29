# Shipping quotes

Shipping is Kirby-owned. The built-in resolver uses the ordered zones and fixed whole-order options configured in the Stripe Checkout Settings Page. A project can replace that calculation with one PHP resolver for product-specific rules, free-shipping thresholds, pickup labels, carrier APIs, or other store policy.

The quote engine and resolver contract power the [PHP Cart shipping preview](cart.md#preview-shipping), JSON Cart responses, and project-owned HTML Cart renderers. A shipping country can be retained through the [PHP Cart API](cart.md#set-the-shipping-country) or the revision-safe [Cart HTTP route](cart-http.md#preview-shipping-for-a-country). The Checkout creation service maps an accepted quote into both hosted and embedded Sessions.

## Built-in resolution

Every shipping country resolves to one zone:

- an explicit zone containing the shipping country wins;
- otherwise the optional rest-of-world fallback applies;
- without either match, shipping is unavailable.

Options from different zones are never combined. Before a shipping country is known, the resolver can return options only when a fallback is the sole configured zone and therefore applies everywhere. Otherwise it reports that a country is required. An empty shipping configuration is unavailable rather than implicitly free.

Digital-only orders do not produce a shipping quote and never call a custom resolver. Mixed orders provide every line to the resolver and identify the subset that requires shipping.

## Shipping country choices

For Direct checkout, use `$site->stripeCheckout()->shippingCountryOptions()` to get localized `code => name` choices when the product requires shipping. It also works when the Cart is disabled. A shippable Cart exposes the same choices through `$cart->shippingCountryOptions()`.

With the built-in resolver, the default choices come from the configured zones. A rest-of-world fallback includes every Stripe-supported shipping country. With a custom resolver, the default dropdown also includes the full list. The resolver evaluates one purchase and destination at a time, so eligibility can depend on the items or subtotal.

A storefront can supply its own list of Stripe-supported country codes and submit the selected code as `shippingCountry`. Checkout resolves the final quote for that country. The default choices still follow the configured zones when a `shipping.quote` hook is registered with the built-in resolver. If the hook makes destinations outside those zones eligible, include them in your storefront's own list.

## Replacing the resolver

Configure either a `ShippingResolverInterface` implementation or a typed Closure in `site/config/config.php`:

```php
<?php

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;

return [
    'programmatordev.stripe-checkout' => [
        'shipping' => [
            'resolver' => static function (
                CheckoutContext $checkout,
                ShippingContext $shipping,
            ): ShippingQuote {
                if ($shipping->shippingCountry() === null) {
                    return ShippingQuote::countryRequired();
                }

                if ($checkout->subtotal()->isGreaterThanOrEqualTo(Money::of('75.00', $checkout->currency()))) {
                    return ShippingQuote::available([
                        new ShippingOption(
                            key: 'free',
                            label: 'Free delivery',
                            amount: Money::zero($checkout->currency()),
                            taxBehavior: $shipping->taxBehavior(),
                            taxCode: $shipping->taxCode(),
                        ),
                    ]);
                }

                return ShippingQuote::available([
                    new ShippingOption(
                        key: 'standard',
                        label: 'Standard delivery',
                        amount: Money::of('4.90', $checkout->currency()),
                        taxBehavior: $shipping->taxBehavior(),
                        taxCode: $shipping->taxCode(),
                    ),
                ]);
            },
        ],
    ],
];
```

The custom resolver replaces the zone resolver; its result is not merged with configured zones. The Settings Page retains the zones for a later return to built-in resolution, shows them as inactive, and keeps the shipping tax defaults editable. Diagnostics reports which calculation source is active without calling the resolver.

The resolver receives two immutable contexts with separate responsibilities.

`CheckoutContext` describes the normalized purchase:

- `items()` and `shippableItems()` return `CheckoutLineItem` values;
- `currency()` and `subtotal()` describe the complete merchandise selection;
- `languageCode()` and `locale()` preserve customer presentation context;
- `userUuid()` is the authenticated Kirby user UUID when present;
- `checkoutSource()` and `uiMode()` identify the direct/Cart and hosted/embedded flow.

`ShippingContext` contains the shipping policy inputs:

- `shippingCountry()` returns the validated shipping country, when known;
- `taxBehavior()` and `taxCode()` provide the effective shipping tax defaults for new options.

Each line item exposes `productReference()`, nullable `variantId()` and `sku()`, `quantity()`, effective `price()`, calculated `subtotal()`, `requiresShipping()`, selected `options()`, and safe project `metadata()`. `productRequest()` retains the canonical reference, quantity and selected option identifiers accepted for those resolved facts, without retaining the Product's mutable File handle.

It also exposes the local `name()`, `description()` and `imageUrls()`, plus `priceSource()`. Stripe-priced lines include `stripePriceId()` and `stripeProductId()`; Kirby-priced lines expose their optional local `taxCode()`. Stripe owns classification for Stripe Prices, so those lines return `null` from `taxCode()`.

These same resolved facts supply the initiating order snapshot without another Price lookup. Local descriptions are not replaced by Stripe's product descriptions. Lines contain image URLs only; use the Cart item's `image()` when you need a Kirby File for cropping.

## Adjusting a resolved quote

Use the `programmatordev.stripe-checkout.shipping.quote` Kirby hook when configured zones or a replacement resolver provide the correct starting point but one Checkout needs an adjustment. The hook receives the resolved quote and both contexts and must return a `ShippingQuote`:

```php
<?php

use Brick\Money\Money;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;

return [
    'hooks' => [
        'programmatordev.stripe-checkout.shipping.quote' => function (
            ShippingQuote $quote,
            CheckoutContext $checkout,
            ShippingContext $shipping,
        ): ShippingQuote {
            if ($quote->status() !== ShippingQuoteStatus::Available) {
                return $quote;
            }

            if ($checkout->subtotal()->isLessThan(Money::of('75.00', $checkout->currency()))) {
                return $quote;
            }

            return ShippingQuote::available([
                new ShippingOption(
                    key: 'free',
                    label: 'Free delivery',
                    amount: Money::zero($checkout->currency()),
                    taxBehavior: $shipping->taxBehavior(),
                    taxCode: $shipping->taxCode(),
                ),
            ]);
        },
    ],
];
```

The hook runs after built-in or custom resolution. Its result passes through the same currency and quote validation before it can reach Cart or Checkout Session code. Digital-only checkouts return no quote and do not invoke the resolver or hook.

## Quote outcomes

A resolver returns exactly one outcome:

```php
ShippingQuote::available([$standard, $express]);
ShippingQuote::countryRequired();
ShippingQuote::unavailable();
ShippingQuote::unavailable('shipping.carrier_unavailable');
```

Available quotes require one through five ordered options. Keys and labels must be unique inside the quote, amounts must be exact and non-negative, and every option must use the Checkout currency. The first option remains first for Stripe's preselection.

Reason codes are safe, language-neutral strings in the `shipping.*` namespace. Return a specific code when the storefront needs to distinguish a known unavailable condition. Do not put carrier messages, addresses, credentials, or other private data in a reason code.

`$cart->shippingQuote()` returns these same immutable outcomes after rebuilding trusted Checkout and shipping contexts from the current Cart. Empty and digital-only carts return `null`. A country-required outcome is informational; an unavailable outcome blocks Checkout. Shipping-resolution failures add one generic translated Cart error, while an existing product or configuration error is not duplicated. Resolver-specific reason codes remain on the quote for project logic without exposing exception messages.

The available options are preview information rather than Cart selection state. Stripe owns the final selection in Checkout and preselects the first ordered option. Checkout creation resolves the quote again from fresh product and configuration data.

Resolver exceptions are normalized to `shipping.resolver_failed`. Hook failures use `shipping.filter_failed`, while an invalid hook return uses `shipping.filter_invalid`. Original exception details are retained only as the previous cause for developer debugging; they are not copied into the safe public error code or message. Neither extension point receives a Stripe client, mutable Cart, order storage, or raw browser request. They must not trust browser-supplied amounts or create Stripe resources.

See [Configuration](configuration.md#shipping-configuration) for fixed zones, delivery estimates, translations, and shipping tax defaults.

## Mapping to Checkout

The Checkout creation service uses a fresh quote for each new attempt. A known shipping country restricts Checkout's address collection to that country so its shipping options remain valid. Without a country, only a quote that applies to every supported country can proceed. Digital-only orders omit address collection and shipping options.

Options are sent as inline shipping data, including their amount, label, optional delivery estimate, and shipping tax policy when Automatic Tax is enabled. Stripe creates backing Shipping Rates for that Session. They are historical references, not reusable store configuration; the plugin does not list, edit, or delete them.

The order retains the exact Session request and the generated Rate IDs. A permitted retry reuses that request instead of recalculating shipping from changed settings or products. In hosted and embedded Checkout, Stripe owns the buyer's final shipping-option selection. Address-dependent updates inside embedded Checkout are not currently supported; choose the country before starting Checkout when your rates depend on it.

The provider snapshot normalizer preserves the selected Rate, shipping address, and Stripe's shipping subtotal, tax, and final total, including free shipping. With inclusive tax, the quoted amount already includes tax; with exclusive tax, the final shipping total can be higher. These amounts are kept as returned by Stripe, not recalculated locally.

Selected-shipping normalization and authoritative retrieval and commitment through [signed webhooks](webhooks.md) are implemented. A browser return is never proof of payment.
