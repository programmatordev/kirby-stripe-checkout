<?php

use Kirby\Data\Json;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;

/** @var Kirby\Cms\Page $page */
/** @var Kirby\Cms\Site $site */

$stripeCheckout = $site->stripeCheckout();
$cart = $stripeCheckout->cart();

try {
    $product = $page->toProduct();
    $cover = $product->image();
} catch (ProductException) {
    $product = null;
    $cover = null;
}

$name = $product?->name() ?? $page->title()->value();
$options = $product?->options() ?? [];
$variants = [];
$initialSelection = $product;
$initialPrice = null;

if ($options !== []) {
    $initialOptions = [];

    // Match the first values rendered by both forms, including an unavailable initial combination.
    foreach ($options as $option) {
        $initialOptions[$option->id()] = $option->values()[0]->id();
    }

    $initialVariant = $product->matchVariant($initialOptions);
    $initialSelection = null;

    // Export only what the controls display. ProductOptions::toArray() would also resolve disabled variants and validate every Tax Code.
    foreach ($product->variants() as $variant) {
        if ($variant->enabled() === false) {
            continue;
        }

        try {
            $variantRequiresShipping = $variant->requiresShipping();
            $price = $variant->price();
            $canSubmit = $price !== null;
        } catch (ProductException $error) {
            if ($error->errorCode() !== ProductErrorCode::STRIPE_PRICE_UNAVAILABLE) {
                continue;
            }

            // The display catalogue can lag behind Stripe. Cart and Checkout retrieve the selected Price afresh.
            $price = null;
            $canSubmit = true;
        }

        $formattedPrice = $price === null ? null : $stripeCheckout->formatMoney($price);

        if ($variant === $initialVariant) {
            $initialSelection = $variant;
            $initialPrice = $formattedPrice;
        }

        $variants[] = [
            'options' => $variant->selectedOptions(),
            'canSubmit' => $canSubmit,
            'price' => $formattedPrice,
            'requiresShipping' => $variantRequiresShipping,
            'sku' => $variant->sku(),
        ];
    }
}

$requiresShipping = $initialSelection?->requiresShipping();
$shippingLabel = match ($requiresShipping) {
    true => 'Shipping required',
    false => 'No shipping required',
    null => $options === [] ? 'Shipping unavailable' : 'Choose an available combination',
};
$directCheckoutBootstrap = null;
$shippingCountryOptions = [];
$shippingRequirements = $options === [] ? [$requiresShipping] : array_column($variants, 'requiresShipping');
$mayRequireShipping = in_array(true, $shippingRequirements, true);

try {
    $directCheckoutBootstrap = $stripeCheckout->checkout(CheckoutSource::Direct);

    if ($mayRequireShipping) {
        $shippingCountryOptions = $stripeCheckout->shippingCountryOptions();
    }
} catch (CheckoutInputException|ConfigurationException) {
    $directCheckoutBootstrap = null;
}

snippet('layout', ['title' => $name, 'cart' => $cart], slots: true);
?>
<?php slot('content') ?>
    <a class="back-link" href="<?= esc($site->find('products')?->url(), 'attr') ?>">← All products</a>
    <article class="product-detail" data-product-detail data-variants="<?= esc(Json::encode($variants), 'attr') ?>">
        <div class="product-media">
            <div class="product-visual <?= $options === [] && $requiresShipping === false ? 'digital' : '' ?>">
                <?php if ($cover !== null): ?>
                    <img src="<?= esc($cover->resize(1000)->url(), 'attr') ?>" alt="<?= esc($name, 'attr') ?>">
                <?php else: ?>
                    <span class="product-monogram" aria-hidden="true"><?= esc(mb_substr($name, 0, 1)) ?></span>
                    <span class="image-caption">No product image</span>
                <?php endif ?>
            </div>
            <?php $gallery = $product?->images()->offset(1) ?>
            <?php if ($gallery?->isNotEmpty()): ?>
                <div class="gallery">
                    <?php foreach ($gallery as $image): ?>
                        <a href="<?= esc($image->url(), 'attr') ?>">
                            <img src="<?= esc($image->crop(240, 240)->url(), 'attr') ?>"
                                alt="<?= esc($image->alt()->or($name), 'attr') ?>"
                                width="240" height="240" loading="lazy">
                        </a>
                    <?php endforeach ?>
                </div>
            <?php endif ?>
        </div>
        <div>
            <p class="eyebrow" data-product-shipping><?= esc($shippingLabel) ?></p>
            <h1><?= esc($name) ?></h1>
            <?php if ($product?->description() !== null): ?>
                <p class="product-description"><?= esc($product->description()) ?></p>
            <?php endif ?>
            <?php if ($options === []): ?>
                <?php snippet('product-price', ['product' => $product, 'site' => $site]) ?>
            <?php else: ?>
                <p class="product-price" data-product-price><?= esc($initialPrice ?? 'Price unavailable') ?></p>
            <?php endif ?>

            <?php if ($product === null): ?>
                <p class="notice error">Product unavailable. Check the product and store configuration in the Panel.</p>
            <?php elseif ($cart === null): ?>
                <p class="notice">The cart is disabled in the site configuration. Direct Checkout remains available.</p>
            <?php else: ?>
                <form class="product-form" data-product-selection
                    action="<?= esc($site->url() . '/stripe-checkout/cart/items', 'attr') ?>"
                    method="post" data-cart-method="POST">
                    <fieldset disabled>
                        <input type="hidden" name="csrf" value="<?= esc(csrf(), 'attr') ?>">
                        <input type="hidden" name="reference" value="<?= esc($product->reference(), 'attr') ?>">
                        <?php if ($options !== []): ?>
                            <div class="option-fields">
                                <?php foreach ($options as $option): ?>
                                    <label>
                                        <?= esc($option->name()) ?>
                                        <select name="options[<?= esc($option->id(), 'attr') ?>]" data-option-id="<?= esc($option->id(), 'attr') ?>">
                                            <?php foreach ($option->values() as $value): ?>
                                                <option value="<?= esc($value->id(), 'attr') ?>"><?= esc($value->name()) ?></option>
                                            <?php endforeach ?>
                                        </select>
                                    </label>
                                <?php endforeach ?>
                            </div>
                            <p class="variant-status" data-variant-status role="status" aria-live="polite"></p>
                        <?php endif ?>
                        <div class="purchase-row">
                            <label>Quantity <input type="number" name="quantity" min="1" step="1" value="1" required></label>
                            <button type="submit" data-product-submit>Add to cart</button>
                        </div>
                    </fieldset>
                </form>
            <?php endif ?>
            <?php if ($directCheckoutBootstrap !== null): ?>
                <?php snippet('direct-checkout', [
                    'checkoutBootstrap' => $directCheckoutBootstrap,
                    'product' => $product,
                    'options' => $options,
                    'mixedShipping' => $mayRequireShipping && in_array(false, $shippingRequirements, true),
                    'requiresShipping' => $requiresShipping === true,
                    'shippingCountryOptions' => $shippingCountryOptions,
                ]) ?>
            <?php elseif ($product !== null): ?>
                <p class="notice error" role="alert">Direct Checkout is unavailable. Review the product and store configuration.</p>
            <?php endif ?>
            <details class="technical-details">
                <summary>Product details & testing</summary>
                <p>Reference: <code><?= esc($product?->reference() ?? $page->id()) ?></code></p>
                <p>SKU: <span data-product-sku><?= esc($initialSelection?->sku() ?? 'Not set') ?></span></p>
                <p><a href="<?= esc($page->panel()->url(), 'attr') ?>">Edit product in Panel ↗</a></p>
            </details>
        </div>
        <?php if ($options !== []): ?>
            <?php snippet('product-script') ?>
        <?php endif ?>
    </article>
<?php endslot() ?>
