<?php

/** @var ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap $checkoutBootstrap */

$isResuming = $checkoutBootstrap->isResuming();
?>
<form
    class="checkout-form"
    action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>"
    method="post"
    data-embedded-checkout="<?= esc($checkoutBootstrap->checkoutSource()->value, 'attr') ?>"
    <?php if ($isResuming): ?>data-embedded-checkout-resume<?php endif ?>
    data-publishable-key="<?= esc($checkoutBootstrap->publishableKey(), 'attr') ?>"
>
    <p class="notice error" data-checkout-error role="alert" tabindex="-1" hidden></p>
    <fieldset disabled <?= $isResuming ? 'hidden' : '' ?>>
        <?php snippet('stripe-checkout/submission-fields', ['checkoutBootstrap' => $checkoutBootstrap]) ?>
        <button type="submit"><?= $isResuming ? 'Resume Checkout' : 'Start Checkout' ?></button>
    </fieldset>
</form>
<div id="embedded-checkout" data-embedded-checkout-mount hidden></div>
<?php
// Stripe's current Embedded Checkout browser integration:
// https://docs.stripe.com/payments/accept-a-payment?payment-ui=checkout&ui=embedded-page#mount-checkout
?>
<script src="https://js.stripe.com/endive/stripe.js"></script>
<?php snippet('embedded-checkout-script') ?>
