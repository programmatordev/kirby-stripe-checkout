<?php

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;

/** @var Kirby\Cms\Site $site */
/** @var ProgrammatorDev\StripeCheckout\Cart\Cart|null $cart */
/** @var ProgrammatorDev\StripeCheckout\Cart\CartRenderContext|null $context */

$endpoint = $site->url() . '/stripe-checkout/cart';
$error = isset($context) ? $context->error() : null;
$stripeCheckout = $site->stripeCheckout();
$cartAvailable = $cart?->isAvailable() ?? false;
$uiMode = $cartAvailable ? $stripeCheckout->settings()->uiMode() : null;
$checkoutBootstrap = null;
$embeddedCheckoutPage = null;

if ($uiMode === UiMode::Embedded) {
    $embeddedCheckoutPage = $site->find('checkout-embedded');
} elseif ($uiMode === UiMode::Hosted && (!$cart->isEmpty() || $site->kirby()->request()->url()->query()->isNotEmpty())) {
    // A Hosted redirect can carry an error even after completion cleared the Cart.
    try {
        $checkoutBootstrap = $stripeCheckout->checkout(CheckoutSource::Cart);
    } catch (CheckoutInputException|ConfigurationException) {
        // Keep the Cart available when Checkout cannot issue a form.
    }
}
?>
<details
    class="cart-panel"
    data-cart-view
    data-cart-url="<?= esc($endpoint, 'attr') ?>"
    open
>
    <summary>
        <span class="cart-title">Your cart</span>
        <?php if ($cartAvailable): ?>
            <span class="cart-count"><?= $cart->totalQuantity() ?></span>
        <?php endif ?>
        <span class="cart-chevron" aria-hidden="true">⌄</span>
    </summary>
    <div class="cart-content">
        <?php if ($cart === null): ?>
            <p class="notice error" role="alert"><?= esc($error?->message() ?? 'The cart is unavailable. Reload the page or check the store configuration.') ?></p>
        <?php elseif ($cartAvailable && $error !== null): ?>
            <p class="notice error" role="alert"><?= esc($error->message()) ?></p>
        <?php endif ?>
        <?php foreach ($cart?->errors() ?? [] as $cartError): ?>
            <p class="notice error" role="alert"><?= esc($cartError->message()) ?></p>
        <?php endforeach ?>
        <?php if ($cartAvailable): ?>
            <?php if ($cart->isEmpty()): ?>
                <?php if ($checkoutError = $checkoutBootstrap?->error()): ?>
                    <p class="notice error" data-checkout-error role="alert"><?= esc($checkoutError->message()) ?></p>
                <?php endif ?>
                <div class="cart-empty">
                    <strong>Your cart is empty.</strong>
                    <p>Find something you like.<br>It will appear here when you add it.</p>
                </div>
            <?php endif ?>
            <?php foreach ($cart->items() as $cartItem): ?>
                <article class="cart-item">
                    <div class="cart-item-heading">
                        <?php if ($image = $cartItem->image()): ?>
                            <img src="<?= esc($image->crop(96, 96)->url(), 'attr') ?>" alt="" width="48" height="48">
                        <?php endif ?>
                        <div>
                            <h3><?= esc($cartItem->product()?->name() ?? 'Unavailable product') ?></h3>
                            <?php foreach ($cartItem->options() as $option): ?>
                                <p class="cart-options"><?= esc($option->optionName()) ?>: <?= esc($option->valueName()) ?></p>
                            <?php endforeach ?>
                            <?php if ($cartItem->price() !== null): ?>
                                <p class="cart-unit-price"><?= esc($stripeCheckout->formatMoney($cartItem->price())) ?> each</p>
                            <?php endif ?>
                        </div>
                        <?php if ($cartItem->subtotal() !== null): ?>
                            <span class="cart-item-total"><?= esc($stripeCheckout->formatMoney($cartItem->subtotal())) ?></span>
                        <?php endif ?>
                    </div>
                    <div class="cart-item-controls">
                        <form action="<?= esc($endpoint . '/items/' . rawurlencode($cartItem->id()), 'attr') ?>" method="post" data-cart-method="PATCH">
                            <fieldset class="quantity-controls">
                                <input type="hidden" name="csrf" value="<?= esc(csrf(), 'attr') ?>">
                                <input type="hidden" name="revision" value="<?= esc($cart->revision(), 'attr') ?>">
                                <label>Quantity <input type="number" name="quantity" value="<?= $cartItem->quantity() ?>" min="1" step="1" required></label>
                                <button type="submit" aria-label="Update quantity for <?= esc($cartItem->product()?->name() ?? 'item', 'attr') ?>">Update</button>
                            </fieldset>
                        </form>
                        <form action="<?= esc($endpoint . '/items/' . rawurlencode($cartItem->id()), 'attr') ?>" method="post" data-cart-method="DELETE">
                            <fieldset>
                                <input type="hidden" name="csrf" value="<?= esc(csrf(), 'attr') ?>">
                                <input type="hidden" name="revision" value="<?= esc($cart->revision(), 'attr') ?>">
                                <button class="text-button" type="submit" aria-label="Remove <?= esc($cartItem->product()?->name() ?? 'item', 'attr') ?>">Remove</button>
                            </fieldset>
                        </form>
                    </div>
                </article>
            <?php endforeach ?>
            <div class="cart-total">
                <span>Subtotal</span>
                <span><?= $cart->subtotal() === null ? 'Unavailable' : esc($stripeCheckout->formatMoney($cart->subtotal())) ?></span>
            </div>
            <?php if ($shippingQuote = $cart->shippingQuote()): ?>
                <section class="cart-shipping" aria-labelledby="cart-shipping-title">
                    <h3 id="cart-shipping-title">Shipping preview</h3>
                    <?php if ($shippingCountryOptions = $cart->shippingCountryOptions()): ?>
                        <form action="<?= esc($endpoint, 'attr') ?>" method="post" data-cart-method="PATCH" data-cart-success="Shipping country updated.">
                            <fieldset>
                                <input type="hidden" name="csrf" value="<?= esc(csrf(), 'attr') ?>">
                                <input type="hidden" name="revision" value="<?= esc($cart->revision(), 'attr') ?>">
                                <label>
                                    Shipping country
                                    <select name="shippingCountry">
                                        <option value="">Choose a country</option>
                                        <?php foreach ($shippingCountryOptions as $country => $name): ?>
                                            <option value="<?= esc($country, 'attr') ?>"<?= $cart->shippingCountry() === $country ? ' selected' : '' ?>><?= esc($name) ?></option>
                                        <?php endforeach ?>
                                    </select>
                                </label>
                                <button type="submit">Update shipping</button>
                            </fieldset>
                        </form>
                    <?php endif ?>
                    <?php if ($shippingQuote->status() === ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus::CountryRequired): ?>
                        <p class="cart-note">Choose a shipping country to preview the available options.</p>
                    <?php elseif ($shippingQuote->status() === ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus::Available): ?>
                        <ul class="cart-shipping-options">
                            <?php foreach ($shippingQuote->options() as $shippingOption): ?>
                                <li>
                                    <span>
                                        <strong><?= esc($shippingOption->label()) ?></strong>
                                        <?php if ($deliveryEstimate = $shippingOption->deliveryEstimate()): ?>
                                            <?php
                                            $bounds = array_values(array_filter([
                                                $deliveryEstimate->minimum(),
                                                $deliveryEstimate->maximum(),
                                            ], static fn(?int $bound): bool => $bound !== null));
                                            $unit = str_replace('_', ' ', $deliveryEstimate->unit()->value);
                                            $plural = max($bounds) === 1 ? $unit : $unit . 's';
                                            $range = match (true) {
                                                $deliveryEstimate->minimum() === null => 'Up to ' . $deliveryEstimate->maximum(),
                                                $deliveryEstimate->maximum() === null => 'From ' . $deliveryEstimate->minimum(),
                                                default => implode('–', array_unique($bounds)),
                                            };
                                            ?>
                                            <small><?= esc($range . ' ' . $plural) ?></small>
                                        <?php endif ?>
                                    </span>
                                    <strong><?= esc($stripeCheckout->formatMoney($shippingOption->amount())) ?></strong>
                                </li>
                            <?php endforeach ?>
                        </ul>
                        <p class="cart-note">The customer chooses the final shipping option in Checkout.</p>
                    <?php endif ?>
                </section>
            <?php endif ?>
            <p class="cart-note">Tax is calculated later in Checkout when configured.</p>
            <?php if (!$cart->isEmpty()): ?>
                <?php if ($uiMode === UiMode::Embedded): ?>
                    <?php if ($embeddedCheckoutPage === null): ?>
                        <p class="notice error" role="alert">The Embedded Checkout fixture is unavailable.</p>
                    <?php else: ?>
                        <a class="button cart-checkout" href="<?= esc($embeddedCheckoutPage->url(), 'attr') ?>">Open Embedded Checkout</a>
                    <?php endif ?>
                <?php elseif ($checkoutBootstrap === null): ?>
                    <p class="notice error" role="alert">Checkout is unavailable. Check the store configuration and Stripe credentials.</p>
                <?php else: ?>
                    <?php
                    // Only a full page render gives native form errors a storefront URL to return to.
                    snippet('hosted-checkout', [
                        'checkoutBootstrap' => $checkoutBootstrap,
                        'showNativeCheckout' => !isset($context),
                    ]);
                    ?>
                <?php endif ?>
                <form class="cart-clear" action="<?= esc($endpoint, 'attr') ?>" method="post" data-cart-method="DELETE">
                    <fieldset>
                        <input type="hidden" name="csrf" value="<?= esc(csrf(), 'attr') ?>">
                        <input type="hidden" name="revision" value="<?= esc($cart->revision(), 'attr') ?>">
                        <button class="text-button" type="submit">Clear cart</button>
                    </fieldset>
                </form>
            <?php endif ?>
        <?php endif ?>
    </div>
</details>
