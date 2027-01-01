<?php

declare(strict_types=1);

use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Content\Field;
use Kirby\Http\Response;
use Kirby\Panel\Response\ViewResponse;
use Kirby\Toolkit\A;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\HousekeepingCommand;
use ProgrammatorDev\StripeCheckout\Kirby\CartRoutes;
use ProgrammatorDev\StripeCheckout\Kirby\CheckoutRoutes;
use ProgrammatorDev\StripeCheckout\Kirby\CustomFieldsField;
use ProgrammatorDev\StripeCheckout\Kirby\DiagnosticsField;
use ProgrammatorDev\StripeCheckout\Kirby\OptionsField;
use ProgrammatorDev\StripeCheckout\Kirby\OrderBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\OrdersPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderStatusField;
use ProgrammatorDev\StripeCheckout\Kirby\ProductBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\SettingsBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingZonesField;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPage;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\StripePriceField;
use ProgrammatorDev\StripeCheckout\Kirby\TaxCodeField;
use ProgrammatorDev\StripeCheckout\Kirby\WebhookRoutes;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Panel\OrdersSection;
use ProgrammatorDev\StripeCheckout\Panel\OrderViewController;
use ProgrammatorDev\StripeCheckout\Panel\OverviewSection;
use ProgrammatorDev\StripeCheckout\Panel\StripeCheckoutArea;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use ProgrammatorDev\StripeCheckout\Translation\Registration;

App::plugin(
    name: PluginMetadata::NAME,
    extends: [
        // Business defaults stay in the resolver.
        // This only enables Kirby's native caches for replaceable provider-derived data.
        'options' => [
            'cache' => [
                'diagnostics' => true,
                'prices' => true,
                'taxCodes' => true,
            ],
        ],
        'blueprints' => [
            'pages/stripe-checkout' => [SettingsBlueprint::class, 'load'],
            'pages/stripe-checkout-order' => [OrderBlueprint::class, 'load'],
            // A site override needs a separate extension target; extending its own pages/stripe-checkout-order name would resolve back to itself.
            PluginMetadata::NAME . '/pages/order' => [OrderBlueprint::class, 'load'],
            'pages/stripe-checkout-orders' => __DIR__ . '/blueprints/pages/stripe-checkout-orders.yml',
            'fields/stripe-checkout/name' => __DIR__ . '/blueprints/fields/stripe-checkout/name.yml',
            'fields/stripe-checkout/price' => [ProductBlueprint::class, 'price'],
            'fields/stripe-checkout/stripe-price' => [ProductBlueprint::class, 'stripePrice'],
            'fields/stripe-checkout/tax-code' => __DIR__ . '/blueprints/fields/stripe-checkout/tax-code.yml',
            'fields/stripe-checkout/description' => __DIR__ . '/blueprints/fields/stripe-checkout/description.yml',
            'fields/stripe-checkout/images' => __DIR__ . '/blueprints/fields/stripe-checkout/images.yml',
            'fields/stripe-checkout/sku' => __DIR__ . '/blueprints/fields/stripe-checkout/sku.yml',
            'fields/stripe-checkout/requires-shipping' => __DIR__ . '/blueprints/fields/stripe-checkout/requires-shipping.yml',
            'fields/stripe-checkout/options' => [ProductBlueprint::class, 'options'],
        ],
        'snippets' => [
            'stripe-checkout/error' => __DIR__ . '/snippets/error.php',
            'stripe-checkout/submission-fields' => __DIR__ . '/snippets/submission-fields.php',
        ],
        'pageModels' => [
            'stripe-checkout' => StripeCheckoutPage::class,
            'stripe-checkout-order' => OrderPage::class,
            'stripe-checkout-orders' => OrdersPage::class,
        ],
        'fields' => [
            'stripe-checkout-custom-fields' => CustomFieldsField::class,
            'stripe-checkout-diagnostics' => DiagnosticsField::class,
            'stripe-checkout-options' => OptionsField::class,
            'stripe-checkout-order-status' => OrderStatusField::class,
            'stripe-checkout-price' => StripePriceField::class,
            'stripe-checkout-shipping-zones' => ShippingZonesField::class,
            'stripe-checkout-tax-code' => TaxCodeField::class,
        ],
        'sections' => [
            'stripe-checkout-orders' => OrdersSection::definition(),
            'stripe-checkout-overview' => OverviewSection::definition(),
        ],
        'pageMethods' => [
            'toProduct' => function (): Product {
                // Kirby binds Page methods to the calling Page.
                /** @phpstan-ignore-next-line variable.undefined */
                $page = $this;
                /** @var Page $page */

                return (new RuntimeFactory($page->kirby()))->product($page->id());
            },
        ],
        // Kirby binds these closures to the calling Field, so they must remain non-static even though we only use $field.
        'fieldMethods' => [
            'toProductOptions' => function (Field $field): ProductOptions {
                $page = $field->parent();

                if ($page instanceof Page === false) {
                    throw new InvalidProductException(ProductErrorCode::FIELD_INVALID);
                }

                return (new RuntimeFactory($page->kirby()))->productOptionsFromField($page, $field);
            },
            'toProductStripePrice' => function (Field $field): ?StripePrice {
                $page = $field->parent();

                if ($page instanceof Page === false) {
                    throw new InvalidProductException(ProductErrorCode::FIELD_INVALID);
                }

                return (new RuntimeFactory($page->kirby()))->productStripePriceFromField($field);
            },
        ],
        'translations' => Catalogue::bundled(),
        'commands' => [
            'stripe-checkout:housekeeping' => HousekeepingCommand::class,
        ],
        'routes' => static fn(App $kirby): array => [...CartRoutes::definition($kirby), ...CheckoutRoutes::definition($kirby), ...WebhookRoutes::definition($kirby)],
        'permissions' => [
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
        ],
        'areas' => [
            // Orders retain the same Site access check as Kirby's native Page route.
            'site' => [
                'views' => [
                    'stripe-checkout.order' => [
                        'pattern' => OrderViewController::PATH . '(:any)',
                        'action' => OrderViewController::view(...),
                    ],
                ],
            ],
            'stripe-checkout' => [StripeCheckoutArea::class, 'definition'],
        ],
        'hooks' => [
            'panel.route:after' => function (?string $path, Response $response): Response {
                if (!str_starts_with($path ?? '', 'pages/') || !$response instanceof ViewResponse) {
                    return $response;
                }

                // Match the Page after Kirby resolves draft aliases and checks access.
                $view = $response->view();
                $id = A::get($view, 'props.id');
                $blueprint = A::get($view, 'props.blueprint');
                $kirby = App::instance();

                if (
                    $blueprint === OrderSchema::ORDER_PAGE_TEMPLATE
                    && is_string($id)
                    && dirname($id) === OrderSchema::ORDERS_PAGE_ID
                ) {
                    return Response::redirect($kirby->panel()->url(OrderViewController::PATH . basename($id), [
                        'query' => $kirby->request()->query()->toArray(),
                    ]));
                }

                if ($id !== StripeCheckoutPage::ID || $blueprint !== StripeCheckoutPage::TEMPLATE) {
                    return $response;
                }

                // Direct Settings Page views bypass the Area's PHP overrides.
                $query = $kirby->request()->query()->toArray();
                $query['tab'] ??= 'settings';

                return Response::redirect($kirby->panel()->url(StripeCheckoutPage::ID, ['query' => $query]));
            },
            'system.loadPlugins:after' => function (): void {
                // Kirby binds plugin hooks to the active App instance.
                // @phpstan-ignore variable.undefined, argument.type
                Registration::applyCustomOverrides($this);

                try {
                    // Create Settings first so a failed installation can retry before the Orders container exists.
                    // @phpstan-ignore variable.undefined, argument.type
                    (new StripeCheckoutPageStore($this))->initialize();
                    // @phpstan-ignore variable.undefined, argument.type
                    (new OrderPageStore($this))->initialize();
                } catch (ConfigurationException|OrderStorageException) {
                    // The Panel and Diagnostics report setup failures without interrupting unrelated requests.
                }
            },
        ],
        'siteMethods' => require __DIR__ . '/config/site-methods.php',
    ],
    version: '1.0.0-beta.1',
);
