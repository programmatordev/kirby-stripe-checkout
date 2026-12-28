<?php

use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @var ProgrammatorDev\StripeCheckout\Checkout\CheckoutError $error */
?>
<!doctype html>
<html<?= Kirby\Toolkit\Html::attr('lang', kirby()->languageCode(), ' ') ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc(site()->content()->get('title')->toString()) ?></title>
</head>
<body>
    <main>
        <p><?= esc($error->message()) ?></p>
        <a href="<?= esc(site()->url(), 'attr') ?>">
            <?= esc(Catalogue::translate('checkout.returnToStore')) ?>
        </a>
    </main>
</body>
</html>
