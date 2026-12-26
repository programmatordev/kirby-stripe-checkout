<?php

use ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;

/** @var CheckoutBootstrap $checkoutBootstrap */
/** @var Product|null $product */
/** @var list<ProductOption> $options */
/** @var bool $mixedShipping */
/** @var bool $requiresShipping */
/** @var array<string, string> $shippingCountryOptions */

$checkoutError = $checkoutBootstrap->error();
$submissionData = $checkoutBootstrap->submissionData();
$retainsAcceptedSubmission = isset($submissionData['items']);

// An accepted retry already has its own items, even if the current product can no longer be resolved.
if (!$retainsAcceptedSubmission && $product === null) {
    return;
}

$embeddedCheckout = $checkoutBootstrap->uiMode() === UiMode::Embedded;

// Without JavaScript the country picker cannot follow variant changes.
// Keep it optional for mixed products and let Checkout enforce the submitted variant's shipping requirement.
$showShippingCountry = $shippingCountryOptions !== [];
$requireShippingCountry = $showShippingCountry && !$mixedShipping;
?>
<section class="direct-checkout" aria-labelledby="direct-checkout-title">
    <h2 id="direct-checkout-title">Direct Checkout</h2>
    <p class="checkout-note">Checkout this product without adding it to the cart.</p>
    <form
        class="checkout-form direct-checkout-form"
        action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>"
        method="post"
        <?php if ($embeddedCheckout): ?>
            data-embedded-checkout="<?= esc($checkoutBootstrap->checkoutSource()->value, 'attr') ?>"
            data-publishable-key="<?= esc($checkoutBootstrap->publishableKey(), 'attr') ?>"
        <?php else: ?>
            data-hosted-checkout
        <?php endif ?>
        <?php if (!$retainsAcceptedSubmission): ?>
            data-product-selection
        <?php endif ?>
    >
        <p class="notice error" data-checkout-error role="alert" tabindex="-1" <?= $checkoutError === null ? 'hidden' : '' ?>><?= $checkoutError === null ? '' : esc($checkoutError->message()) ?></p>
        <fieldset <?= $embeddedCheckout ? 'disabled' : '' ?>>
            <div hidden <?= $retainsAcceptedSubmission ? '' : 'data-direct-checkout-submission-fields' ?>>
                <?php snippet('stripe-checkout/submission-fields', ['checkoutBootstrap' => $checkoutBootstrap]) ?>
            </div>
            <?php if ($retainsAcceptedSubmission): ?>
                <p class="checkout-note">This action keeps the product selection accepted by the previous Checkout attempt.</p>
            <?php else: ?>
                <input type="hidden" name="items[0][reference]" value="<?= esc($product->reference(), 'attr') ?>">
                <?php if ($options !== []): ?>
                    <div class="option-fields">
                        <?php foreach ($options as $option): ?>
                            <label>
                                <?= esc($option->name()) ?>
                                <select name="items[0][options][<?= esc($option->id(), 'attr') ?>]" data-option-id="<?= esc($option->id(), 'attr') ?>">
                                    <?php foreach ($option->values() as $value): ?>
                                        <option value="<?= esc($value->id(), 'attr') ?>"><?= esc($value->name()) ?></option>
                                    <?php endforeach ?>
                                </select>
                            </label>
                        <?php endforeach ?>
                    </div>
                    <p class="variant-status" data-variant-status role="status" aria-live="polite"></p>
                <?php endif ?>
                <div class="direct-checkout-inputs">
                    <label>Quantity <input type="number" name="items[0][quantity]" min="1" step="1" value="1" required></label>
                    <label data-direct-shipping="<?= $requiresShipping ? 'true' : 'false' ?>" <?= $showShippingCountry ? '' : 'hidden' ?>>
                        Shipping country
                        <?php if ($mixedShipping): ?>
                            <noscript>(only for products that need shipping)</noscript>
                        <?php endif ?>
                        <select name="shippingCountry" <?= $requireShippingCountry ? 'required' : '' ?> <?= $showShippingCountry ? '' : 'disabled' ?>>
                            <option value="">Choose a country</option>
                            <?php foreach ($shippingCountryOptions as $country => $name): ?>
                                <option value="<?= esc($country, 'attr') ?>"><?= esc($name) ?></option>
                            <?php endforeach ?>
                        </select>
                    </label>
                </div>
            <?php endif ?>
            <?php if ($embeddedCheckout): ?>
                <button type="submit" data-product-submit>Open Embedded Checkout</button>
            <?php else: ?>
                <div class="checkout-actions">
                    <button type="submit" data-checkout-transport="json" data-product-submit>Checkout with JavaScript</button>
                    <button class="checkout-native" type="submit" data-checkout-transport="html" data-product-submit>Checkout without JavaScript</button>
                </div>
            <?php endif ?>
        </fieldset>
    </form>
    <?php if ($embeddedCheckout): ?>
        <div id="embedded-checkout" data-embedded-checkout-mount hidden></div>
        <?php // https://docs.stripe.com/payments/accept-a-payment?payment-ui=checkout&ui=embedded-page#mount-checkout ?>
        <script src="https://js.stripe.com/endive/stripe.js"></script>
        <?php snippet('embedded-checkout-script') ?>
    <?php else: ?>
        <p class="checkout-note">Both options submit the same Direct purchase. The native form lets the server redirect directly to Stripe Checkout.</p>
    <?php endif ?>
</section>
