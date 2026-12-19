<?php

declare(strict_types=1);

use Brick\Money\Money;
use Composer\InstalledVersions;
use Kirby\Cms\App;
use Kirby\Content\Field;
use Kirby\Filesystem\Dir;
use Kirby\Plugin\Plugin;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingCommand;
use ProgrammatorDev\StripeCheckout\Kirby\CustomFieldsField;
use ProgrammatorDev\StripeCheckout\Kirby\OptionsField;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrdersPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderStatusField;
use ProgrammatorDev\StripeCheckout\Kirby\ProductBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\SettingsBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingZonesField;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPage;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripePriceField;
use ProgrammatorDev\StripeCheckout\Kirby\TaxCodeField;
use ProgrammatorDev\StripeCheckout\Panel\StripeCheckoutArea;
use ProgrammatorDev\StripeCheckout\Product\Price;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\StripeCheckout;

// Exercises only the exported package's Composer installation boundary.
// It is invoked by the package job and deliberately kept outside the PHPUnit suites.
$consumerRoot = realpath($argv[1] ?? '');

if ($consumerRoot === false) {
    throw new RuntimeException('The consumer project path does not exist.');
}

$bootstrap = $consumerRoot . '/kirby/bootstrap.php';

if (is_file($bootstrap) === false) {
    throw new RuntimeException('Kirby was not installed in the consumer project.');
}

require $bootstrap;

// Resolve Composer's recorded installation path so the check cannot pass by loading plugin code directly from the repository checkout.
$installedPluginRoot = InstalledVersions::getInstallPath(
    'programmatordev/kirby-stripe-checkout',
);
$installedPluginRoot = $installedPluginRoot === null
    ? false
    : realpath($installedPluginRoot);
$expectedPluginRoot = realpath(
    $consumerRoot . '/site/plugins/kirby-stripe-checkout',
);

if ($installedPluginRoot === false || $installedPluginRoot !== $expectedPluginRoot) {
    throw new RuntimeException(
        'Composer did not install the plugin in the expected Kirby plugin directory.',
    );
}

if (is_link($installedPluginRoot) === true) {
    throw new RuntimeException('The consumer must install a mirrored package, not a symlink.');
}

$runtimeRoot = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR)
    . DIRECTORY_SEPARATOR
    . 'kirby-stripe-checkout-consumer-'
    . bin2hex(random_bytes(8));

// Keep the consumer's site root for plugin discovery while redirecting Kirby's generated content and runtime state to disposable directories.
$runtimeRoots = [
    'index' => $consumerRoot,
    'content' => $runtimeRoot . '/content',
    'media' => $runtimeRoot . '/media',
    'site' => $consumerRoot . '/site',
    'accounts' => $runtimeRoot . '/accounts',
    'cache' => $runtimeRoot . '/cache',
    'logs' => $runtimeRoot . '/logs',
    'sessions' => $runtimeRoot . '/sessions',
];

$app = null;

try {
    foreach ($runtimeRoots as $name => $path) {
        if ($name !== 'index' && $name !== 'site' && Dir::make($path) !== true) {
            throw new RuntimeException('Unable to create consumer runtime directory: ' . $path);
        }
    }

    App::destroy();
    App::$enableWhoops = false;

    // Do not require the plugin bootstrap here: Kirby must discover the Composer-installed copy through the consumer's site/plugins directory.
    $app = new App([
        'roots' => $runtimeRoots,
        'options' => [
            'cache' => false,
            'debug' => false,
            'session' => [
                'cookieName' => 'kirby_consumer_' . bin2hex(random_bytes(8)),
                'gcInterval' => false,
            ],
            'whoops' => false,
        ],
        'urls' => [
            'index' => 'https://kirby-stripe-checkout-consumer.test',
        ],
    ]);

    $plugin = App::plugin('programmatordev/stripe-checkout');

    if ($plugin instanceof Plugin === false) {
        throw new RuntimeException('Kirby did not discover the installed plugin.');
    }

    if (realpath($plugin->root()) !== $installedPluginRoot) {
        throw new RuntimeException('Kirby loaded the plugin from an unexpected path.');
    }

    $extensions = $plugin->extends();
    $blueprints = $extensions['blueprints'] ?? null;
    $pageModels = $extensions['pageModels'] ?? null;
    $fields = $extensions['fields'] ?? null;
    $commands = $extensions['commands'] ?? null;
    $fieldMethods = $extensions['fieldMethods'] ?? null;
    $siteMethods = $extensions['siteMethods'] ?? null;
    $areas = $extensions['areas'] ?? null;
    $translations = $extensions['translations'] ?? null;
    $hubBlueprint = is_array($blueprints)
        ? ($blueprints['pages/stripe-checkout'] ?? null)
        : null;

    if (($extensions['options'] ?? null) !== [
        'cache' => [
            'diagnostics' => true,
            'prices' => true,
            'taxCodes' => true,
        ],
    ]) {
        throw new RuntimeException('The package registered an unexpected runtime extension.');
    }

    if ($commands !== ['stripe-checkout:housekeeping' => HousekeepingCommand::class]) {
        throw new RuntimeException('The package did not register its housekeeping command.');
    }

    if (is_file($consumerRoot . '/vendor/bin/kirby') === false) {
        throw new RuntimeException('The package did not install the Kirby CLI binary.');
    }

    if ($hubBlueprint !== [SettingsBlueprint::class, 'load']) {
        throw new RuntimeException('The package did not register its Stripe Checkout Page blueprint.');
    }

    $productBlueprints = [
        'fields/stripe-checkout/name' => [ProductBlueprint::class, 'name'],
        'fields/stripe-checkout/price' => [ProductBlueprint::class, 'price'],
        'fields/stripe-checkout/stripe-price' => [ProductBlueprint::class, 'stripePrice'],
        'fields/stripe-checkout/tax-code' => [ProductBlueprint::class, 'taxCode'],
        'fields/stripe-checkout/description' => [ProductBlueprint::class, 'description'],
        'fields/stripe-checkout/images' => [ProductBlueprint::class, 'images'],
        'fields/stripe-checkout/sku' => [ProductBlueprint::class, 'sku'],
        'fields/stripe-checkout/requires-shipping' => [ProductBlueprint::class, 'requiresShipping'],
        'fields/stripe-checkout/options' => [ProductBlueprint::class, 'options'],
    ];

    foreach ($productBlueprints as $name => $definition) {
        if (($blueprints[$name] ?? null) !== $definition) {
            throw new RuntimeException('The package did not register its individual product fields.');
        }
    }

    // The registry can grow independently of the fields this smoke test requires.
    $expectedFields = [
        'stripe-checkout-custom-fields' => CustomFieldsField::class,
        'stripe-checkout-options' => OptionsField::class,
        'stripe-checkout-order-status' => OrderStatusField::class,
        'stripe-checkout-price' => StripePriceField::class,
        'stripe-checkout-shipping-zones' => ShippingZonesField::class,
        'stripe-checkout-tax-code' => TaxCodeField::class,
    ];

    if (is_array($fields) === false) {
        throw new RuntimeException('The package did not register its Panel fields.');
    }

    foreach ($expectedFields as $fieldName => $fieldClass) {
        if (($fields[$fieldName] ?? null) !== $fieldClass) {
            throw new RuntimeException('The package did not register the expected Panel field ' . $fieldName . '.');
        }
    }

    if (
        is_array($fieldMethods) === false
        || array_keys($fieldMethods) !== ['toProductOptions', 'toProductStripePrice']
        || is_callable($fieldMethods['toProductOptions']) === false
        || is_callable($fieldMethods['toProductStripePrice']) === false
    ) {
        throw new RuntimeException('The package did not register its product field converters.');
    }

    $expectedPageModels = [
        'stripe-checkout' => StripeCheckoutPage::class,
        'stripe-checkout-order' => OrderPage::class,
        'stripe-checkout-orders' => OrdersPage::class,
    ];

    if ($pageModels !== $expectedPageModels) {
        throw new RuntimeException('The package registered an unexpected Page model set.');
    }

    if (
        is_array($siteMethods) === false
        || array_keys($siteMethods) !== ['stripeCheckout']
        || is_callable($siteMethods['stripeCheckout']) === false
    ) {
        throw new RuntimeException('The package did not register its Site entry point.');
    }

    if (
        is_array($areas) === false
        || ($areas['stripe-checkout'] ?? null) !== [StripeCheckoutArea::class, 'definition']
    ) {
        throw new RuntimeException('The package did not register its Panel area.');
    }

    if (
        ($extensions['permissions'] ?? null) !== [
            'settings.read' => false,
            'settings.update' => false,
            'diagnostics.read' => false,
            'prices.read' => false,
            'taxCodes.read' => false,
            'orders.read' => false,
            'orders.update' => false,
            'orders.reconcile' => false,
            'orders.delete' => false,
            'lifecycle.retry' => false,
            'housekeeping.run' => false,
        ]
    ) {
        throw new RuntimeException('The package did not register its Panel permissions.');
    }

    if (is_array($translations) === false || array_keys($translations) !== ['en', 'pt_PT']) {
        throw new RuntimeException('The package did not register its bundled translations.');
    }

    foreach ([
        'docs/configuration.md',
        'docs/index.md',
        'docs/money.md',
        'docs/panel.md',
        'docs/products.md',
        'docs/session-requests.md',
        'docs/translations.md',
        'translations/en.php',
        'translations/pt_PT.php',
    ] as $packageFile) {
        if (is_file($installedPluginRoot . '/' . $packageFile) === false) {
            throw new RuntimeException('The installed package is missing ' . $packageFile . '.');
        }
    }

    /** @phpstan-ignore-next-line method.notFound */
    $stripeCheckout = $app->site()->stripeCheckout();

    if ($stripeCheckout instanceof StripeCheckout === false) {
        throw new RuntimeException('The installed Site entry point returned an unexpected value.');
    }

    if ($stripeCheckout->settings()->priceSource() !== PriceSource::Kirby) {
        throw new RuntimeException('The installed package did not resolve its default Settings.');
    }

    if ($stripeCheckout->settings()->uiMode() !== UiMode::Hosted) {
        throw new RuntimeException('The installed package did not resolve its Checkout defaults.');
    }

    if (
        $stripeCheckout->settings()->currency() !== null
        || $stripeCheckout->settings()->defaultRequiresShipping() !== null
    ) {
        throw new RuntimeException('The installed package guessed commerce Settings defaults.');
    }

    if (
        $stripeCheckout->formatMoney('19.95', 'EUR', 'en_US')
        !== Money::of('19.95', 'EUR')->formatToLocale('en_US')
    ) {
        throw new RuntimeException('The installed package did not format exact money values.');
    }

    $hubPage = (new StripeCheckoutPageStore($app))->page();
    $storedPriceSource = $hubPage?->content()->get('priceSource');
    $storedUiMode = $hubPage?->content()->get('uiMode');

    if (
        $hubPage === null
        || $hubPage->id() !== StripeCheckoutPage::ID
        || $hubPage->isDraft() === false
        || $hubPage->intendedTemplate()->name() !== StripeCheckoutPage::TEMPLATE
        || $storedPriceSource instanceof Field === false
        || $storedPriceSource->value() !== PriceSource::Kirby->value
        || $storedUiMode instanceof Field === false
        || $storedUiMode->value() !== UiMode::Hosted->value
    ) {
        throw new RuntimeException('The installed package did not initialize its Stripe Checkout Page automatically.');
    }

    // Fixture writes require an authorized user; public product resolution does not.
    $app->impersonate('kirby');
    $hubPage->update([
        'currency' => 'EUR',
        'defaultRequiresShipping' => 'no',
    ]);
    $productPage = $app->site()->createChild([
        'slug' => 'consumer-product',
        'template' => 'default',
        'content' => [
            'title' => 'Consumer product',
            'price' => '16',
            'requiresShipping' => 'inherit',
        ],
    ])->changeStatus('listed');
    $app->impersonate(null);
    $product = $stripeCheckout->resolveProduct(new ProductRequest($productPage->id()));
    $price = $product->price();

    if (
        $product->request()->reference() !== $productPage->uuid()?->toString()
        || $product->name() !== 'Consumer product'
        || $product->requiresShipping() !== false
        || $price instanceof Price === false
        || $price->price()->getAmount()->toString() !== '16.00'
    ) {
        throw new RuntimeException('The installed package did not resolve a Kirby product correctly.');
    }

    fwrite(STDOUT, "Composer consumer smoke test passed.\n");
} finally {
    try {
        // Kirby may still write session state while the session is closing.
        if ($app instanceof App) {
            $app->session()->destroy();
        }
    } finally {
        App::destroy();

        if (is_dir($runtimeRoot) === true && Dir::remove($runtimeRoot) !== true) {
            throw new RuntimeException('Unable to remove the consumer runtime directory.');
        }
    }
}
