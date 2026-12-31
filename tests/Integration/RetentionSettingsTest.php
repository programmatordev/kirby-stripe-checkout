<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Api\Controller\Changes;
use Kirby\Content\Version;
use Kirby\Content\VersionId;
use Kirby\Data\Yaml;
use Kirby\Exception\PermissionException;
use Kirby\Filesystem\F;
use Kirby\Form\Fields;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\SettingSource;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPage;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Panel\StripeCheckoutArea;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;
use ProgrammatorDev\StripeCheckout\Test\Support\TestWorkspace;

final class RetentionSettingsTest extends KirbyTestCase
{
    #[DataProvider('lockedSaveModes')]
    public function testNativeSavesPreserveMissingAndStoredLockedValues(bool $fullPayload, bool $storedToggle, bool $multilang): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout.settings' => [
                'priceSource' => 'stripe',
                'currency' => 'USD',
                'defaultRequiresShipping' => false,
                'cleanupUnpaidOrders' => false,
                'incompleteOrderRetentionDays' => 21,
            ],
        ], languages: $multilang ? [
            [
                'code' => 'en',
                'name' => 'English',
                'default' => true,
            ],
            [
                'code' => 'pt',
                'name' => 'Português',
            ],
        ] : null, beforeApp: static fn(TestWorkspace $workspace) => self::seedExistingSettings($workspace, [
            'currency' => 'EUR',
            'defaultRequiresShipping' => 'yes',
            'cleanupIncompleteOrders' => 'true',
            ...($storedToggle ? ['cleanupUnpaidOrders' => 'true'] : []),
        ], $multilang));
        $this->kirby = $this->environment->app();
        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize();
        $input = $fullPayload ? $this->viewVersions()['changes'] : [];
        Changes::publish($page, [...$input, 'cleanupincompleteorders' => false]);
        $settings = $store->settings();
        $this->assertNotNull($settings);
        $this->assertFalse($settings->value('cleanupIncompleteOrders'));
        $this->assertSame($storedToggle ? true : null, $settings->value('cleanupUnpaidOrders'));
        $this->assertNull($settings->value('incompleteOrderRetentionDays'));
        $this->assertSame('kirby', $settings->priceSource());
        $this->assertSame('EUR', $settings->currency());
        $this->assertTrue($settings->defaultRequiresShipping());
        $this->assertFalse($store->page()?->version('changes')->exists());

        if ($multilang) {
            $this->kirby->setCurrentLanguage('pt');
            $page = $store->page();
            Changes::publish($page, ['cleanupunpaidorders' => true]);
            $settings = $store->settings();
            $this->assertNotNull($settings);
            $this->assertSame($storedToggle ? true : null, $settings->value('cleanupUnpaidOrders'));
            $this->assertArrayNotHasKey('cleanupunpaidorders', $store->page()->version('latest')->read('pt') ?? []);
        }
    }

    /** @return iterable<string, array{bool, bool, bool}> */
    public static function lockedSaveModes(): iterable
    {
        yield 'partial, missing toggle' => [false, false, false];
        yield 'partial, stored toggle' => [false, true, false];
        yield 'complete, missing toggle' => [true, false, false];
        yield 'complete, stored toggle' => [true, true, false];
        yield 'multilang partial, missing toggle' => [false, false, true];
        yield 'multilang partial, stored toggle' => [false, true, true];
        yield 'multilang complete, missing toggle' => [true, false, true];
        yield 'multilang complete, stored toggle' => [true, true, true];
    }

    public function testPhpLocksReplaceStalePendingValuesWithoutLosingOtherEdits(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout.settings.cleanupUnpaidOrders' => false,
        ]);
        $this->kirby = $this->environment->app();
        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize();
        $latest = $page->version('latest')->read('default') ?? [];
        // Seed the raw native version as if an edit predated the PHP lock.
        $rawChanges = new Version($page, VersionId::from('changes'));
        $rawChanges->save([
            ...$latest,
            'cleanupunpaidorders' => 'false',
            'currency' => 'EUR',
            'defaultrequiresshipping' => 'no',
            'unpaidorderretentiondays' => '45',
        ]);
        Changes::save($page, []);
        $savedChanges = $rawChanges->read('default');
        $this->assertNotNull($savedChanges);
        $this->assertSame('true', $savedChanges['cleanupunpaidorders'] ?? null);
        $this->assertSame('45', $savedChanges['unpaidorderretentiondays'] ?? null);
        Changes::publish($page, []);
        $settings = $store->settings();
        $this->assertNotNull($settings);
        $this->assertTrue($settings->value('cleanupUnpaidOrders'));
        $this->assertSame(45, $settings->value('unpaidOrderRetentionDays'));
    }

    #[DataProvider('languageModes')]
    public function testExistingSettingsShowMissingDefaultsWithoutReinstallationOrWrites(bool $multilang): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(
            languages: $multilang ? [
                [
                    'code' => 'en',
                    'name' => 'English',
                    'default' => true,
                ],
                [
                    'code' => 'pt',
                    'name' => 'Português',
                ],
            ] : null,
            beforeApp: static fn(TestWorkspace $workspace) => self::seedExistingSettings($workspace, [], $multilang),
        );
        $this->kirby = $this->environment->app();

        if ($multilang) {
            $this->kirby->setCurrentLanguage('pt');
        }

        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize();
        $before = $page->version('latest')->read('default');
        $versions = $this->viewVersions();
        $this->assertSame($versions['latest'], $versions['changes']);
        $this->assertSame(7.0, $versions['latest']['incompleteorderretentiondays']);
        $this->assertSame(30.0, $versions['latest']['unpaidorderretentiondays']);
        $this->assertTrue($versions['latest']['cleanupincompleteorders']);
        $this->assertTrue($versions['latest']['cleanupunpaidorders']);
        $this->assertSame('hosted', $versions['latest']['uimode']);
        $this->assertFalse($versions['latest']['automatictax']);
        $this->assertSame('stripe_default', $versions['latest']['taxbehavior']);
        $this->assertSame($before, $page->version('latest')->read('default'));
        $this->assertFalse($page->version('changes')->exists('current'));
        $settings = (new ConfigurationResolver())->settings([], $store->settings());
        $this->assertSame(SettingSource::InternalDefault, $settings->setting('unpaidOrderRetentionDays')?->source());
        $this->assertSame(SettingSource::InternalDefault, $settings->setting('automaticTax')?->source());
        $this->assertSame(SettingSource::InternalDefault, $settings->setting('taxBehavior')?->source());

        if ($multilang) {
            // Store-wide settings use Kirby's normal default-language editing.
            $this->kirby->setCurrentLanguage('en');
        }

        Changes::publish($page, [
            ...$versions['changes'],
            'currency' => 'EUR',
            'defaultrequiresshipping' => 'no',
        ]);
        $pageSettings = $store->settings();
        $this->assertNotNull($pageSettings);
        $this->assertSame(7, $pageSettings->value('incompleteOrderRetentionDays'));
        $this->assertSame(30, $pageSettings->value('unpaidOrderRetentionDays'));

        if ($multilang) {
            $this->assertArrayNotHasKey('unpaidorderretentiondays', $page->version('latest')->read('pt') ?? []);
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function languageModes(): iterable
    {
        yield 'single language' => [false];
        yield 'secondary language' => [true];
    }

    public function testSavedAndPendingValuesAreNotReplacedByDefaults(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize()->update([
            'unpaidOrderRetentionDays' => 90,
            'cleanupUnpaidOrders' => false,
        ]);
        $latest = $page->version('latest')->read('default') ?? [];
        $page->version('changes')->save([
            ...$latest,
            'incompleteorderretentiondays' => '',
            'unpaidorderretentiondays' => '45',
            'cleanupincompleteorders' => 'false',
        ], 'default');
        $before = $page->version('changes')->read('default');
        $versions = $this->viewVersions();
        $this->assertSame(90.0, $versions['latest']['unpaidorderretentiondays']);
        $this->assertFalse($versions['latest']['cleanupunpaidorders']);
        // Kirby 6 represents a cleared Number field as null in the form and an empty string in storage.
        $this->assertNull($versions['changes']['incompleteorderretentiondays']);
        $this->assertSame(45.0, $versions['changes']['unpaidorderretentiondays']);
        $this->assertFalse($versions['changes']['cleanupincompleteorders']);
        $this->assertSame($before, $page->version('changes')->read('default'));
        $this->assertSame($latest, $page->version('latest')->read('default'));
    }

    public function testPhpLockedTogglesUseNativeBooleansAndKeepTheirSavedShadows(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout' => [
                'settings' => [
                    'cleanupIncompleteOrders' => true,
                    'cleanupUnpaidOrders' => false,
                    'defaultRequiresShipping' => false,
                    'incompleteOrderRetentionDays' => 21,
                ],
            ],
        ], beforeApp: static fn(TestWorkspace $workspace) => self::seedExistingSettings($workspace, [
            'cleanupIncompleteOrders' => 'false',
            'cleanupUnpaidOrders' => 'true',
            'defaultRequiresShipping' => 'yes',
        ]));
        $this->kirby = $this->environment->app();
        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize();
        $before = $page->version('latest')->read('default');
        $versions = $this->viewVersions();

        foreach ($versions as $content) {
            $this->assertTrue($content['cleanupincompleteorders']);
            $this->assertFalse($content['cleanupunpaidorders']);
            $this->assertSame('no', $content['defaultrequiresshipping']);
            $this->assertSame(21.0, $content['incompleteorderretentiondays']);

            // Kirby passes unknown fields through unchanged, which could hide a missing toggle.
            $values = Fields::for($page)->fill($content, passthrough: false)->toFormValues();
            $this->assertTrue($values['cleanupincompleteorders']);
            $this->assertFalse($values['cleanupunpaidorders']);
        }

        $this->assertSame($before, $page->version('latest')->read('default'));
        Changes::publish($page, [...$versions['changes'], 'currency' => 'EUR']);
        $settings = $store->settings();
        $this->assertNotNull($settings);
        $this->assertFalse($settings->value('cleanupIncompleteOrders'));
        $this->assertTrue($settings->value('cleanupUnpaidOrders'));
        $this->assertTrue($settings->defaultRequiresShipping());
        $this->assertNull($settings->value('incompleteOrderRetentionDays'));
    }

    /** @return array<string, array<string, mixed>> */
    private function viewVersions(): array
    {
        /** @var array{props: array{versions: array<string, \stdClass>}} $view */
        $view = StripeCheckoutArea::view($this->kirby);

        /** @var array<string, array<string, mixed>> */
        return array_map(static fn(\stdClass $content): array => (array) $content, $view['props']['versions']);
    }

    /** @param array<string, mixed> $values */
    private static function seedExistingSettings(TestWorkspace $workspace, array $values = [], bool $multilang = false): void
    {
        // Boot from content that predates the retention blueprint, rather than deleting fields from a model whose content Kirby has already cached.
        $workspace->writeDraftPage(StripeCheckoutPage::ID, StripeCheckoutPage::TEMPLATE, [
            'title' => 'Stripe Checkout',
            'uuid' => 'existingsettings',
            'priceSource' => 'kirby',
            'stripeCheckout' => Yaml::encode([
                'owner' => StripeCheckoutPage::OWNER,
                'schemaVersion' => StripeCheckoutPage::SCHEMA_VERSION,
            ]),
            ...$values,
        ]);

        if ($multilang) {
            $root = $workspace->roots()['content'] . '/_drafts/stripe-checkout/stripe-checkout';
            F::move($root . '.txt', $root . '.en.txt');
        }
    }

    public function testEachCleanupToggleControlsItsOwnRetentionPeriod(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $fields = Fields::for($page);

        $fields->fill([
            'cleanupIncompleteOrders' => true,
            'cleanupUnpaidOrders' => false,
        ]);
        $this->assertTrue($fields->field('incompleteOrderRetentionDays')->isActive());
        $this->assertFalse($fields->field('unpaidOrderRetentionDays')->isActive());

        $fields->fill([
            'cleanupIncompleteOrders' => false,
            'cleanupUnpaidOrders' => true,
        ]);
        $this->assertFalse($fields->field('incompleteOrderRetentionDays')->isActive());
        $this->assertTrue($fields->field('unpaidOrderRetentionDays')->isActive());
    }

    public function testNativePanelSavePersistsToggleAndNumberValues(): void
    {
        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize();
        $pageSettings = $store->settings();
        $this->assertNotNull($pageSettings);
        $this->assertTrue($pageSettings->value('cleanupIncompleteOrders'));
        $this->assertSame(7, $pageSettings->value('incompleteOrderRetentionDays'));
        Changes::publish($page, [
            'currency' => 'EUR',
            'defaultRequiresShipping' => 'no',
            'cleanupIncompleteOrders' => false,
            'incompleteOrderRetentionDays' => '14',
            'cleanupUnpaidOrders' => true,
            'unpaidOrderRetentionDays' => '45',
        ]);
        $settings = (new ConfigurationResolver())->settings([], $store->settings());
        $this->assertFalse($settings->cleanupIncompleteOrders());
        $this->assertSame(14, $settings->incompleteOrderRetentionDays());
        $this->assertTrue($settings->cleanupUnpaidOrders());
        $this->assertSame(45, $settings->unpaidOrderRetentionDays());
    }

    public function testPhpLockIsVisibleAndEnforcedWithoutLockingOtherPolicyFields(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'programmatordev.stripe-checkout.settings.incompleteOrderRetentionDays' => 21,
        ]);
        $this->kirby = $this->environment->app();
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        /** @var array<string, array<string, mixed>> $fields */
        $fields = $page->blueprint()->fields();
        $this->assertTrue($fields['incompleteOrderRetentionDays']['disabled']);
        $this->assertFalse($fields['unpaidOrderRetentionDays']['disabled'] ?? false);
        $page = $page->update(['unpaidOrderRetentionDays' => 60]);
        $this->expectException(PermissionException::class);
        $page->update(['incompleteOrderRetentionDays' => 1]);
    }

    public function testRetentionFieldsStayInDefaultLanguage(): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(languages: [
            [
                'code' => 'en',
                'name' => 'English',
                'default' => true,
            ],
            [
                'code' => 'pt',
                'name' => 'Português',
            ],
        ]);
        $this->kirby = $this->environment->app();
        $this->kirby->setCurrentLanguage('pt');
        $store = new StripeCheckoutPageStore($this->kirby);
        $page = $store->initialize()->update([
            'cleanupUnpaidOrders' => false,
            'unpaidOrderRetentionDays' => 90,
        ], 'pt');
        $settings = $store->settings();
        $this->assertNotNull($settings);
        $this->assertFalse($settings->value('cleanupUnpaidOrders'));
        $this->assertSame(90, $settings->value('unpaidOrderRetentionDays'));
        $this->assertArrayNotHasKey('unpaidorderretentiondays', $page->version('latest')->read('pt') ?? []);
    }

    public function testDirectSettingsUpdateCannotStoreInvalidRetentionDays(): void
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $this->expectException(ConfigurationException::class);
        $page->update([
            'cleanupUnpaidOrders' => false,
            'unpaidOrderRetentionDays' => 0,
        ]);
    }
}
