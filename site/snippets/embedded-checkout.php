<?php

/** @var ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap $checkoutBootstrap */
?>
<form
    class="checkout-form"
    action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>"
    method="post"
    data-embedded-checkout="auto"
    data-publishable-key="<?= esc($checkoutBootstrap->publishableKey(), 'attr') ?>"
>
    <p class="notice error" data-checkout-error role="alert" tabindex="-1" hidden></p>
    <fieldset disabled hidden>
        <?php snippet('stripe-checkout/submission-fields', ['checkoutBootstrap' => $checkoutBootstrap]) ?>
        <button type="submit">Try again</button>
    </fieldset>
</form>
<?php snippet('embedded-checkout-mount') ?>
