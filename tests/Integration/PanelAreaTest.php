<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Cms\Permissions;
use Kirby\Exception\NotFoundException;
use Kirby\Exception\PermissionException;
use Kirby\Form\Fields;
use Kirby\Http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Kirby\PluginPermissions;
use ProgrammatorDev\StripeCheckout\Kirby\SettingsBlueprint;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Panel\DiagnosticsSection;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;

final class PanelAreaTest extends KirbyTestCase
{
    public function testPermissionDefaultsAreDeniedAndAdminReceivesAllActions(): void
    {
        $defaults = (new Permissions())->toArray()[PluginPermissions::CATEGORY];
        $admin = $this->kirby->user()?->role()->permissions();

        $this->assertSame([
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
        ], $defaults);
        $this->assertNotNull($admin);
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'settings.read'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'settings.update'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'diagnostics.read'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'prices.read'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'orders.reconcile'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'orders.delete'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'lifecycle.retry'));
        $this->assertTrue($admin->for(PluginPermissions::CATEGORY, 'housekeeping.run'));
    }

    public function testMenuHidesTheAreaWithoutReadPermission(): void
    {
        $this->restartWithPermissions(['settings.update' => true]);
        $panel = $this->kirby->panel();

        $this->assertNull($panel->menu('site')->item('stripe-checkout'));
        $this->expectException(PermissionException::class);
        $this->view();
    }

    public function testMenuShowsTheAreaWithAnyReadPermission(): void
    {
        $readPermissions = ['settings.read', 'orders.read', 'diagnostics.read'];

        foreach ($readPermissions as $permission) {
            $this->restartWithPermissions([$permission => true]);

            $this->assertNotNull($this->kirby->panel()->menu('site')->item('stripe-checkout'), $permission);
        }
    }

    public function testOrderSyncButtonIsHiddenWithoutReconcilePermission(): void
    {
        $this->restartWithPermissions([
            'orders.read' => true,
            'orders.reconcile' => false,
        ]);
        $area = $this->area();
        /** @var callable(?string, ?string): mixed $button */
        $button = $area['buttons']['page.stripeCheckoutOrderSync'];

        $this->assertNull($button('abc123def456ghi7', 'cs_test_panel'));
    }

    public function testDiagnosticSectionActionsReflectCurrentConfigurationEligibility(): void
    {
        $this->restartWithPermissions([
            'settings.read' => false,
            'orders.read' => false,
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ]);
        $sections = array_column(DiagnosticsSection::response($this->kirby)['sections'], null, 'name');
        $stripeAction = $sections['stripe']['action'];
        $housekeepingAction = $sections['operations']['action'];
        $this->assertNotNull($stripeAction);
        $this->assertNotNull($housekeepingAction);
        $this->assertTrue($stripeAction['disabled']);
        $this->assertNull($stripeAction['dialog']);
        $this->assertFalse($housekeepingAction['disabled']);
        $this->assertSame('stripe-checkout/housekeeping/run', $housekeepingAction['dialog']);
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame($housekeepingAction['dialog'], $attention['housekeepingRun']['buttons'][0]['dialog'] ?? null);

        $this->restartWithPermissions([
            'settings.read' => false,
            'orders.read' => false,
            'diagnostics.read' => true,
            'housekeeping.run' => true,
        ], [
            'programmatordev.stripe-checkout' => [
                'stripe' => ['secretKey' => 'sk_test_panel_diagnostics'],
                'housekeeping' => ['batchSize' => 0],
            ],
        ]);
        $sections = array_column(DiagnosticsSection::response($this->kirby)['sections'], null, 'name');
        $stripeAction = $sections['stripe']['action'];
        $housekeepingAction = $sections['operations']['action'];
        $this->assertNotNull($stripeAction);
        $this->assertNotNull($housekeepingAction);
        $this->assertFalse($stripeAction['disabled']);
        $this->assertSame('stripe-checkout/diagnostics/run', $stripeAction['dialog']);
        $this->assertTrue($housekeepingAction['disabled']);
        $this->assertNull($housekeepingAction['dialog']);
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([], $attention['housekeepingRun']['buttons']);
    }

    public function testHousekeepingSectionActionRequiresItsPermission(): void
    {
        $this->restartWithPermissions([
            'settings.read' => false,
            'orders.read' => false,
            'diagnostics.read' => true,
            'housekeeping.run' => false,
        ]);
        $sections = array_column(DiagnosticsSection::response($this->kirby)['sections'], null, 'name');

        $this->assertNull($sections['operations']['action']);
        $attention = array_column($sections['attention']['items'], null, 'id');
        $this->assertSame([], $attention['housekeepingRun']['buttons']);
    }

    public function testLifecycleRetryButtonIsHiddenWithoutRetryPermission(): void
    {
        $this->restartWithPermissions([
            'orders.read' => true,
            'lifecycle.retry' => false,
        ]);
        $area = $this->area();
        /** @var callable(?string, bool): mixed $button */
        $button = $area['buttons']['page.stripeCheckoutOrderRetryLifecycleDelivery'];

        $this->assertNull($button('abc123def456ghi7', true));
    }

    public function testOrderDeletionButtonIsHiddenWithoutDeletePermission(): void
    {
        $this->restartWithPermissions([
            'orders.read' => true,
            'orders.delete' => false,
        ]);
        $area = $this->area();
        /** @var callable(?string, bool): mixed $button */
        $button = $area['buttons']['page.stripeCheckoutOrderDelete'];

        $this->assertNull($button('abc123def456ghi7', true));
    }

    public function testRegisteredAreaRendersNativeTranslatedTabsThroughKirbysRouter(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            languages: [
                [
                    'code' => 'en',
                    'name' => 'English',
                    'default' => true,
                ],
                [
                    'code' => 'pt',
                    'name' => 'Portuguese',
                ],
            ],
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.com',
                'language' => 'pt_PT',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
            request: [
                'method' => 'GET',
                'query' => ['_json' => '1'],
                'url' => 'https://kirby-stripe-checkout.test/panel/stripe-checkout',
            ],
        );
        $this->kirby = $this->environment->app();
        $response = $this->panelRequest('stripe-checkout');

        $this->assertSame(200, $response->code());
        /** @var array{view: array{component: string, title: string, props: array{buttons: list<array{component: string}>, tabs: list<array{label: string, link: string}>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('k-page-view', $body['view']['component']);
        $this->assertSame('Stripe Checkout', $body['view']['title']);
        $this->assertSame(['k-languages-dropdown'], array_column($body['view']['props']['buttons'], 'component'));
        $this->assertSame(
            ['Visão geral', 'Encomendas', 'Definições', 'Diagnóstico'],
            array_column($body['view']['props']['tabs'], 'label'),
        );
        $this->assertSame(
            [
                $this->kirby->panel()->url('stripe-checkout'),
                $this->kirby->panel()->url('stripe-checkout') . '?tab=orders',
                $this->kirby->panel()->url('stripe-checkout') . '?tab=settings',
                $this->kirby->panel()->url('stripe-checkout') . '?tab=diagnostics',
            ],
            array_column($body['view']['props']['tabs'], 'link'),
        );
    }

    public function testRegisteredDiagnosticsTabKeepsOperationalActionsInTheirSections(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: [
                'programmatordev.stripe-checkout' => [
                    'stripe' => ['secretKey' => 'sk_test_panel_diagnostics'],
                ],
            ],
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.com',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
            request: [
                'method' => 'GET',
                'query' => [
                    '_json' => '1',
                    'tab' => 'diagnostics',
                ],
                'url' => 'https://kirby-stripe-checkout.test/panel/stripe-checkout?tab=diagnostics',
            ],
        );
        $this->kirby = $this->environment->app();
        $response = $this->panelRequest('stripe-checkout');

        $this->assertSame(200, $response->code());
        /** @var array{view: array{props: array{buttons: list<array{props: array{text?: string, dialog?: string}}>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $buttons = $body['view']['props']['buttons'];
        $buttonLabels = array_map(
            static fn(array $button): mixed => $button['props']['text'] ?? null,
            $buttons,
        );

        $this->assertNotContains('Run Stripe diagnostics', $buttonLabels);
        $this->assertNotContains('Run housekeeping', $buttonLabels);
    }

    public function testSettingsReaderGetsOnlySettingsAndCannotLoadTheOrdersOverview(): void
    {
        $this->restartWithPermissions([
            'settings.read' => true,
            'settings.update' => false,
            'diagnostics.read' => false,
        ]);
        $blueprint = SettingsBlueprint::load($this->kirby);
        $view = $this->view();
        /** @var array{tabs: list<array{name: string}>} $props */
        $props = $view['props'];
        /** @var array{access: bool, list: bool, read: bool, update: bool} $options */
        $options = $blueprint['options'];

        $this->assertSame('k-page-view', $view['component']);
        $this->assertSame(['settings'], array_column($props['tabs'], 'name'));
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $this->assertNull($page->blueprint()->tab('overview'));
        $this->assertTrue($options['access']);
        $this->assertFalse($options['list']);
        $this->assertTrue($options['read']);
        $this->assertFalse($options['update']);
        $this->assertSame(['languages'], $blueprint['buttons']);
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function readersWithoutSettingsAccess(): iterable
    {
        yield 'Diagnostics' => ['diagnostics.read', ['diagnostics']];
        yield 'Orders' => ['orders.read', ['overview', 'orders']];
    }

    /** @param list<string> $tabs */
    #[DataProvider('readersWithoutSettingsAccess')]
    public function testOtherReadersCanOpenTheirTabsWithoutReceivingSettings(string $permission, array $tabs): void
    {
        $this->restartWithPermissions([
            $permission => true,
            'settings.update' => true,
        ], ['api.allowImpersonation' => true]);
        $this->kirby->impersonate('kirby', function (): void {
            $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
            $page->version('changes')->save(['currency' => 'EUR'], 'default');
        });

        $response = $this->panelRequest('stripe-checkout');
        $this->assertSame(200, $response->code());
        /** @var array{view: array{props: array{tabs: list<array{name: string}>, tab: array{name: string}, permissions: array{update: bool}, versions: array<string, mixed>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $props = $body['view']['props'];
        $this->assertSame($tabs, array_column($props['tabs'], 'name'));
        $this->assertSame($tabs[0], $props['tab']['name']);
        $this->assertFalse($props['permissions']['update']);
        $this->assertSame([], $props['versions']['latest']);
        $this->assertSame([], $props['versions']['changes']);

        $this->assertSame(404, $this->panelRequest('pages/stripe-checkout')->code());
        $this->expectException(NotFoundException::class);
        $this->kirby->api()->call('pages/stripe-checkout', 'GET');
    }

    public function testExplicitAreaDenialAlsoProtectsTheSettingsPage(): void
    {
        $this->restartWithPermissions(
            permissions: ['settings.read' => true],
            options: ['api.allowImpersonation' => true],
            areaAccess: false,
        );

        $this->assertSame(403, $this->panelRequest('stripe-checkout')->code());
        $this->assertSame(404, $this->panelRequest('pages/stripe-checkout')->code());
        $this->expectException(NotFoundException::class);
        $this->kirby->api()->call('pages/stripe-checkout', 'GET');
    }

    public function testSettingsPageOpensTheAreaWithEffectiveValuesAndTheNativePageApi(): void
    {
        $this->restartWithPermissions(['settings.read' => true], [
            'programmatordev.stripe-checkout' => [
                'settings' => ['priceSource' => 'stripe'],
            ],
        ]);
        $paths = ['pages/stripe-checkout', 'pages/_drafts+stripe-checkout'];
        $settingsUrl = $this->kirby->panel()->url('stripe-checkout') . '?_json=1&tab=settings';

        foreach ($paths as $path) {
            $response = $this->panelRequest($path);
            $this->assertSame(302, $response->code(), $path);
            $this->assertSame($settingsUrl, $response->header('Location'), $path);
        }

        $response = $this->panelRequest('stripe-checkout');
        /** @var array{view: array{props: array{api: string, versions: array<string, array<string, mixed>>}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $props = $body['view']['props'];
        $this->assertSame('/pages/stripe-checkout', $props['api']);
        $this->assertSame('stripe', $props['versions']['latest']['pricesource']);
        $this->assertSame('stripe', $props['versions']['changes']['pricesource']);
    }

    public function testRequestedNativeTabRemainsInsideTheArea(): void
    {
        $this->restartWithPermissions([
            'orders.read' => true,
            'settings.read' => true,
        ]);
        $response = $this->panelRequest('stripe-checkout');
        /** @var array{view: array{props: array{tab: array{name: string, link: string}, prev: mixed, next: mixed}}} $body */
        $body = json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
        $props = $body['view']['props'];

        $this->assertSame('settings', $props['tab']['name']);
        $this->assertSame(
            $this->kirby->panel()->url('stripe-checkout') . '?tab=settings',
            $props['tab']['link'],
        );
        $this->assertNull($props['prev']);
        $this->assertNull($props['next']);
    }

    public function testViewRepeatsPermissionCheckServerSide(): void
    {
        $area = $this->area();
        $this->kirby->impersonate('nobody');

        try {
            $area['views'][0]['action']();
            $this->fail('The Panel action did not enforce its permission.');
        } catch (PermissionException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNotNull((new StripeCheckoutPageStore($this->kirby))->page());
    }

    public function testSettingsEditorCanSaveThroughKirbysApiRoute(): void
    {
        $this->restartWithPermissions([
            'settings.read' => true,
            'settings.update' => true,
            'diagnostics.read' => false,
        ], ['api.allowImpersonation' => true]);

        $this->kirby->api()->call(
            'pages/stripe-checkout',
            'PATCH',
            ['body' => [
                'priceSource' => 'stripe',
                'currency' => 'EUR',
                'defaultRequiresShipping' => 'no',
            ]],
        );

        $page = (new StripeCheckoutPageStore($this->kirby))->page();

        $this->assertNotNull($page);
        $priceSource = $page->content()->get('priceSource');
        $currency = $page->content()->get('currency');
        $shipping = $page->content()->get('defaultRequiresShipping');
        $this->assertSame('stripe', $priceSource->value());
        $this->assertSame('EUR', $currency->value());
        $this->assertSame('no', $shipping->value());
    }

    public function testPhpLockedSettingCannotBeChangedThroughKirbysApiRoute(): void
    {
        $this->restartWithPermissions([
            'settings.read' => true,
            'settings.update' => true,
            'diagnostics.read' => false,
        ], [
            'api.allowImpersonation' => true,
            'programmatordev.stripe-checkout' => [
                'settings' => ['priceSource' => 'stripe'],
            ],
        ]);

        $this->expectException(PermissionException::class);
        $this->expectExceptionMessage('locked by PHP configuration');
        $this->kirby->api()->call(
            'pages/stripe-checkout',
            'PATCH',
            ['body' => ['priceSource' => 'stripe']],
        );
    }

    public function testViewReportsAnExistingPageCollisionWithoutChangingIt(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writeDraftPage(
                    'stripe-checkout',
                    'default',
                    [
                        'marker' => 'preserved',
                        'title' => 'Existing page',
                    ],
                );
            },
        );
        $this->kirby = $this->environment->app();
        $page = $this->kirby->site()->findPageOrDraft('stripe-checkout');
        $this->assertNotNull($page);
        $view = $this->view();
        /** @var array{error: string} $props */
        $props = $view['props'];

        $this->assertSame('k-error-view', $view['component']);
        $this->assertStringContainsString('unexpected model or location', $props['error']);
        $marker = $page->content()->get('marker');
        $this->assertSame('preserved', $marker->value());
    }

    public function testPhpOverridesDisableFieldsAndKeepTheirOriginalHelp(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'settings' => [
                    'priceSource' => 'stripe',
                    'currency' => 'USD',
                    'defaultRequiresShipping' => false,
                    'phoneNumberCollection' => true,
                ],
            ],
        ]);
        $this->kirby = $this->environment->app();
        $view = $this->view();
        $blueprint = $this->kirby->site()
            ->findPageOrDraft('stripe-checkout')
            ?->blueprint();
        /** @var array{versions: array{latest: \stdClass}} $props */
        $props = $view['props'];

        $this->assertSame('k-page-view', $view['component']);
        $this->assertSame('stripe', $props['versions']['latest']->pricesource);
        $this->assertSame('USD', $props['versions']['latest']->currency);
        $this->assertSame('no', $props['versions']['latest']->defaultrequiresshipping);
        $this->assertTrue($props['versions']['latest']->phonenumbercollection);
        $this->assertNotNull($blueprint);
        $lockedFields = ['priceSource', 'currency', 'defaultRequiresShipping', 'phoneNumberCollection'];

        foreach ($lockedFields as $fieldName) {
            $lockedField = $blueprint->field($fieldName);
            $this->assertTrue($lockedField['disabled'] ?? false);
            $this->assertSame("programmatordev.stripe-checkout.settings.$fieldName.help", $lockedField['help'] ?? null);
        }
    }

    public function testPageOwnedShippingZonesRenderInTheArea(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $page->update([
            'currency' => 'EUR',
            'shippingZones' => [[
                'name' => 'Worldwide',
                'scope' => 'fallback',
                'countries' => [],
                'options' => [[
                    'key' => 'standard',
                    'label' => 'Standard delivery',
                    'amount' => '4.00',
                    'deliveryEstimate' => null,
                ]],
            ]],
        ]);
        $view = $this->view();
        /** @var array{versions: array{latest: \stdClass}} $props */
        $props = $view['props'];
        $shippingZones = $props['versions']['latest']->shippingzones;

        $this->assertSame('k-page-view', $view['component']);
        $this->assertIsArray($shippingZones);
        $shippingZone = $shippingZones[0] ?? null;
        $this->assertIsArray($shippingZone);
        $shippingOptions = $shippingZone['options'] ?? null;
        $this->assertIsArray($shippingOptions);
        $shippingOption = $shippingOptions[0] ?? null;
        $this->assertIsArray($shippingOption);
        $this->assertSame('standard', $shippingOption['key'] ?? null);
    }

    public function testSettingsRequireOnlyTheDestinationsForTheSelectedCheckoutMode(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $fields = Fields::for($page)->fill(['uiMode' => 'hosted']);
        $successDestination = $fields->field('successDestination');
        $cancelDestination = $fields->field('cancelDestination');
        $returnDestination = $fields->field('returnDestination');

        $this->assertArrayHasKey('required', $successDestination->errors());
        $this->assertArrayHasKey('required', $cancelDestination->errors());
        $this->assertSame([], $returnDestination->errors());

        $fields->fill(['uiMode' => 'embedded']);
        $this->assertArrayHasKey('required', $successDestination->errors());
        $this->assertSame([], $cancelDestination->errors());
        $this->assertArrayHasKey('required', $returnDestination->errors());
    }

    public function testSettingsBlueprintCannotBeReplacedByTheProject(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            beforeApp: static function (TestWorkspace $workspace): void {
                $workspace->writePageBlueprint('stripe-checkout', [
                    'title' => 'Custom store settings',
                    'sections' => [
                        'custom' => [
                            'type' => 'fields',
                            'fields' => [
                                'projectField' => ['type' => 'text'],
                            ],
                        ],
                    ],
                ]);
            },
        );
        $this->kirby = $this->environment->app();
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $blueprint = $page->blueprint();
        $fields = $blueprint->fields();
        $this->assertArrayHasKey('priceSource', $fields);
        $this->assertArrayHasKey('currency', $fields);
        $this->assertArrayHasKey('defaultRequiresShipping', $fields);
        $this->assertArrayHasKey('uiMode', $fields);
        $this->assertArrayHasKey('billingAddressCollection', $fields);
        $this->assertArrayHasKey('individualNameCollection', $fields);
        $this->assertArrayHasKey('businessNameCollection', $fields);
        $this->assertArrayHasKey('phoneNumberCollection', $fields);
        $this->assertArrayHasKey('taxIdCollection', $fields);
        $this->assertArrayHasKey('termsOfServiceConsent', $fields);
        $this->assertArrayHasKey('promotionsConsent', $fields);
        $this->assertArrayHasKey('customFields', $fields);
        $this->assertArrayHasKey('allowPromotionCodes', $fields);
        $this->assertArrayHasKey('automaticTax', $fields);
        $this->assertArrayHasKey('taxBehavior', $fields);
        $this->assertArrayNotHasKey('projectField', $fields);
        $priceSource = $fields['priceSource'];
        $uiMode = $fields['uiMode'];
        $billingAddressCollection = $fields['billingAddressCollection'];
        $individualNameCollection = $fields['individualNameCollection'];
        $businessNameCollection = $fields['businessNameCollection'];
        $phoneNumberCollection = $fields['phoneNumberCollection'];
        $taxIdCollection = $fields['taxIdCollection'];
        $termsOfServiceConsent = $fields['termsOfServiceConsent'];
        $promotionsConsent = $fields['promotionsConsent'];
        $customFields = $fields['customFields'];
        $allowPromotionCodes = $fields['allowPromotionCodes'];
        $automaticTax = $fields['automaticTax'];
        $taxBehavior = $fields['taxBehavior'];
        $incompleteOrderRetentionDays = $fields['incompleteOrderRetentionDays'];
        $unpaidOrderRetentionDays = $fields['unpaidOrderRetentionDays'];
        $this->assertTrue($priceSource['required']);
        $this->assertSame('kirby', $priceSource['default']);
        $this->assertSame('hosted', $uiMode['default']);
        $this->assertSame('auto', $billingAddressCollection['default']);
        $this->assertSame('optional', $individualNameCollection['default']);
        $this->assertSame('off', $businessNameCollection['default']);
        $this->assertFalse($phoneNumberCollection['default']);
        $this->assertSame('off', $taxIdCollection['default']);
        $this->assertFalse($termsOfServiceConsent['default']);
        $this->assertFalse($promotionsConsent['default']);
        $this->assertSame([], $customFields['default']);
        $this->assertSame('stripe-checkout-custom-fields', $customFields['type']);
        $this->assertFalse($allowPromotionCodes['default']);
        $this->assertSame('toggle', $automaticTax['type']);
        $this->assertFalse($automaticTax['default']);
        $this->assertFalse($automaticTax['translate']);
        $this->assertTrue($taxBehavior['required']);
        $this->assertFalse($taxBehavior['translate']);
        $this->assertSame('stripe_default', $taxBehavior['default']);
        $this->assertSame([
            'automaticTax' => true,
            'priceSource' => 'kirby',
        ], $taxBehavior['when']);
        $this->assertSame([
            'stripe_default' => ['*' => 'programmatordev.stripe-checkout.settings.taxBehavior.stripeDefault'],
            'inclusive' => ['*' => 'programmatordev.stripe-checkout.settings.taxBehavior.inclusive'],
            'exclusive' => ['*' => 'programmatordev.stripe-checkout.settings.taxBehavior.exclusive'],
        ], $taxBehavior['options']);
        $this->assertSame(
            ['cleanupIncompleteOrders' => true],
            $incompleteOrderRetentionDays['when'],
        );
        $this->assertSame(
            ['cleanupUnpaidOrders' => true],
            $unpaidOrderRetentionDays['when'],
        );
        $this->assertSame('Stripe Checkout', $blueprint->title());
    }

    public function testPriceSourceOptionsAreTranslated(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.com',
                'language' => 'pt_PT',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
        );
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentTranslation('pt_PT');
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $field = Fields::for($page)->field('priceSource')->toArray();
        /** @var list<array{text: string, value: string}> $options */
        $options = $field['options'];

        $this->assertSame(
            ['Geridos no Kirby', 'Geridos no Stripe'],
            array_column($options, 'text'),
        );
        $this->assertSame(['kirby', 'stripe'], array_column($options, 'value'));
        $this->assertStringNotContainsString(
            'programmatordev.stripe-checkout.settings.priceSource',
            implode(' ', array_column($options, 'text')),
        );
    }

    public function testStoreSettingOptionsAreLocalizedAndUseStableValues(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            users: [[
                'id' => 'panel-admin',
                'email' => 'panel-admin@example.com',
                'language' => 'pt_PT',
                'role' => 'admin',
            ]],
            impersonate: 'panel-admin',
        );
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentTranslation('pt_PT');
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $currency = Fields::for($page)->field('currency')->toArray();
        $shipping = Fields::for($page)->field('defaultRequiresShipping')->toArray();
        $individualName = Fields::for($page)->field('individualNameCollection')->toArray();
        $taxId = Fields::for($page)->field('taxIdCollection')->toArray();
        $taxBehavior = Fields::for($page)->field('taxBehavior')->toArray();
        /** @var list<array{text: string, value: string}> $currencyOptions */
        $currencyOptions = $currency['options'];
        /** @var list<array{text: string, value: string}> $shippingOptions */
        $shippingOptions = $shipping['options'];
        /** @var list<array{text: string, value: string}> $individualNameOptions */
        $individualNameOptions = $individualName['options'];
        /** @var list<array{text: string, value: string}> $taxIdOptions */
        $taxIdOptions = $taxId['options'];
        /** @var list<array{text: string, value: string}> $taxBehaviorOptions */
        $taxBehaviorOptions = $taxBehavior['options'];
        $eur = array_values(array_filter(
            $currencyOptions,
            static fn(array $option): bool => $option['value'] === 'EUR',
        ));

        $this->assertCount(1, $eur);
        $this->assertStringStartsWith('EUR — ', $eur[0]['text']);
        $this->assertSame(['Sim', 'Não'], array_column($shippingOptions, 'text'));
        $this->assertSame(['yes', 'no'], array_column($shippingOptions, 'value'));
        $this->assertSame(['Desativado', 'Opcional', 'Obrigatório'], array_column($individualNameOptions, 'text'));
        $this->assertSame(['off', 'optional', 'required'], array_column($individualNameOptions, 'value'));
        $this->assertSame(['Desativada', 'Opcional', 'Obrigatória quando suportada'], array_column($taxIdOptions, 'text'));
        $this->assertSame(['off', 'optional', 'required_if_supported'], array_column($taxIdOptions, 'value'));
        $this->assertSame('Impostos nos preços', $taxBehavior['label']);
        $this->assertSame([
            'Usar a predefinição do Stripe',
            'Impostos incluídos',
            'Impostos adicionados ao preço',
        ], array_column($taxBehaviorOptions, 'text'));
        $this->assertSame(['stripe_default', 'inclusive', 'exclusive'], array_column($taxBehaviorOptions, 'value'));
    }

    /**
     * @param array<string, bool>  $permissions
     * @param array<string, mixed> $options
     */
    private function restartWithPermissions(
        array $permissions,
        array $options = [],
        bool $areaAccess = true,
    ): void {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            options: $options,
            roles: [[
                'name' => 'store-manager',
                'permissions' => [
                    'access' => [
                        'panel' => true,
                        'stripe-checkout' => $areaAccess,
                    ],
                    PluginPermissions::CATEGORY => $permissions,
                ],
            ]],
            users: [[
                'id' => 'store-manager',
                'email' => 'manager@example.com',
                'role' => 'store-manager',
            ]],
            impersonate: 'store-manager',
            request: [
                'method' => 'GET',
                'query' => [
                    '_json' => '1',
                    'tab' => 'settings',
                ],
                'url' => 'https://kirby-stripe-checkout.test/panel/stripe-checkout?tab=settings',
            ],
        );
        $this->kirby = $this->environment->app();
    }

    private function panelRequest(string $path): Response
    {
        $response = $this->kirby->panel()->router()?->call($path);
        $this->assertNotNull($response);

        return $response;
    }

    /** @return array<string, mixed> */
    private function view(): array
    {
        return $this->area()['views'][0]['action']();
    }

    /**
     * @return array{
     *   buttons: array<string, callable>,
     *   views: array{0: array{pattern: string, action: callable(): array<string, mixed>}}
     * }
     */
    private function area(): array
    {
        /** @var array{
         *   buttons: array<string, callable>,
         *   views: array{0: array{pattern: string, action: callable(): array<string, mixed>}}
         * } $area
         */
        $area = $this->kirby->load()->areas()['stripe-checkout'];

        return $area;
    }
}
