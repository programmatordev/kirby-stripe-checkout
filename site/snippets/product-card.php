<?php

use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;

/** @var Kirby\Cms\Page $productPage */
/** @var Kirby\Cms\Site $site */

try {
    $product = $productPage->toProduct();
    $image = $product->image();
} catch (ProductException|ConfigurationException) {
    // Keep an incomplete fixture accessible for editing without breaking the list.
    $product = null;
    $image = null;
}

$name = $product?->name() ?? $productPage->title()->value();
$hasOptions = $product !== null && $product->options() !== [];
$requiresShipping = $hasOptions ? null : $product?->requiresShipping();
$label = match ($requiresShipping) {
    true => 'Physical product',
    false => 'Digital & more',
    null => $hasOptions ? 'Product options' : 'Unavailable',
};
?>
<article class="product-card">
    <a class="product-card-link" href="<?= esc($productPage->url(), 'attr') ?>">
        <div class="product-visual <?= $requiresShipping === false ? 'digital' : '' ?>">
            <?php if ($image !== null): ?>
                <img src="<?= esc($image->crop(600, 450)->url(), 'attr') ?>" alt="" width="600" height="450" loading="lazy">
            <?php else: ?>
                <span class="product-monogram" aria-hidden="true"><?= esc(mb_substr($name, 0, 1)) ?></span>
                <span class="image-caption">No product image</span>
            <?php endif ?>
        </div>
        <div class="product-card-body">
            <span class="eyebrow"><?= esc($label) ?></span>
            <h2><?= esc($name) ?></h2>
            <?php if ($hasOptions): ?>
                <p class="product-price">Choose options for price</p>
            <?php else: ?>
                <?php snippet('product-price', ['product' => $product, 'site' => $site]) ?>
            <?php endif ?>
            <span class="product-card-action">View product <span aria-hidden="true">↗</span></span>
        </div>
    </a>
</article>
