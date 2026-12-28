<?php

/** @var ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap $checkoutBootstrap */
/** @var bool $showNativeCheckout */

$checkoutError = $checkoutBootstrap->error();
?>
<form class="checkout-form" action="<?= esc($checkoutBootstrap->actionUrl(), 'attr') ?>" method="post" data-hosted-checkout>
    <p class="notice error" data-checkout-error role="alert" tabindex="-1" <?= $checkoutError === null ? 'hidden' : '' ?>><?= $checkoutError === null ? '' : esc($checkoutError->message()) ?></p>
    <fieldset <?= $checkoutBootstrap->canSubmit() ? '' : 'disabled' ?>>
        <?php snippet('stripe-checkout/submission-fields', ['checkoutBootstrap' => $checkoutBootstrap]) ?>
        <div class="checkout-actions">
            <button class="cart-checkout" type="submit">Checkout with JavaScript</button>
            <?php if ($showNativeCheckout): ?>
                <button class="cart-checkout checkout-native" type="submit" data-checkout-transport="html">Checkout without JavaScript</button>
            <?php endif ?>
        </div>
    </fieldset>
    <?php if ($showNativeCheckout): ?>
        <p class="checkout-note">Both options submit the same data. The native form lets the server redirect directly to Stripe Checkout.</p>
    <?php endif ?>
</form>
