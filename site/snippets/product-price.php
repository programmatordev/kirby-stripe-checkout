<?php

use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\Product;

/** @var Product|null $product */
/** @var Kirby\Cms\Site $site */

try {
    $price = $product?->price();
} catch (ProductException) {
    $price = null;
}
?>
<p class="product-price" data-product-price><?= $price === null ? 'Price unavailable' : esc($site->stripeCheckout()->formatMoney($price)) ?></p>
