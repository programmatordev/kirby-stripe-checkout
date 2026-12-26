<?php

/** @var Kirby\Cms\Site $site */
/** @var ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap $checkoutBootstrap */

// Only a verified return can mount automatically. A plain page load issues a fresh action.
$resume = $site->stripeCheckout()->checkoutResult()?->resumableCheckoutSource() === $checkoutBootstrap->checkoutSource();
?>
<form
    class="checkout-form"
    action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>"
    method="post"
    data-embedded-checkout="<?= esc($checkoutBootstrap->checkoutSource()->value, 'attr') ?>"
    <?php if ($resume): ?>data-embedded-checkout-resume<?php endif ?>
    data-publishable-key="<?= esc($checkoutBootstrap->publishableKey(), 'attr') ?>"
>
    <p class="notice error" data-checkout-error role="alert" tabindex="-1" hidden></p>
    <fieldset disabled <?= $resume ? 'hidden' : '' ?>>
        <?php snippet('stripe-checkout/submission-fields', ['checkoutBootstrap' => $checkoutBootstrap]) ?>
        <button type="submit"><?= $resume ? 'Resume Checkout' : 'Start Checkout' ?></button>
    </fieldset>
</form>
<div id="embedded-checkout" data-embedded-checkout-mount hidden></div>
<?php
// Stripe's current Embedded Checkout browser integration:
// https://docs.stripe.com/payments/accept-a-payment?payment-ui=checkout&ui=embedded-page#mount-checkout
?>
<script src="https://js.stripe.com/endive/stripe.js"></script>
<?php snippet('embedded-checkout-script') ?>
