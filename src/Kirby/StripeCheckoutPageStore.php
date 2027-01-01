<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use InvalidArgumentException;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Data\Yaml;
use Kirby\Exception\Exception as KirbyException;
use ProgrammatorDev\StripeCheckout\Configuration\PageSettings;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use Throwable;

/**
 * Initializes and reads the fixed Panel-managed Page through Kirby's APIs.
 *
 * Keeping the record as a Page lets Kirby provide persistence, permissions, multilingual content handling and its standard Panel editor.
 *
 * @internal
 */
final class StripeCheckoutPageStore
{
    public function __construct(
        private readonly App $kirby,
    ) {}

    public function initialize(): StripeCheckoutPage
    {
        $existing = $this->find();

        if ($existing !== null) {
            return $this->validate($existing);
        }

        // An existing Orders container rules out first-time setup. Recreating Settings could re-enable automatic deletion.
        if ((new OrderPageStore($this->kirby))->hasContainer()) {
            throw new ConfigurationException(PersistenceErrorCode::SETTINGS_MISSING, StripeCheckoutPage::ID);
        }

        try {
            $this->kirby->impersonate(
                'kirby',
                fn(): Page => Page::create([
                    'content' => [
                        'stripeCheckout' => Yaml::encode([
                            'owner' => StripeCheckoutPage::OWNER,
                            'schemaVersion' => StripeCheckoutPage::SCHEMA_VERSION,
                        ]),
                        'title' => 'Stripe Checkout',
                    ],
                    'isDraft' => true,
                    'parent' => null,
                    'site' => $this->kirby->site(),
                    'slug' => StripeCheckoutPage::ID,
                    'template' => StripeCheckoutPage::TEMPLATE,
                ]),
            );
        } catch (Throwable $error) {
            // A concurrent initializer may have completed between lookup and create.
            // Re-read through Kirby before classifying the failure.
            if (($created = $this->find()) !== null) {
                return $this->validate($created);
            }

            throw new ConfigurationException(
                PersistenceErrorCode::WRITE_FAILED,
                StripeCheckoutPage::ID,
                previous: $error,
            );
        }

        $created = $this->find();

        if ($created === null) {
            throw new ConfigurationException(
                PersistenceErrorCode::VERIFY_FAILED,
                StripeCheckoutPage::ID,
            );
        }

        return $this->validate($created);
    }

    /** A saved purchase uses its original delivery, collection and destination settings. */
    public function checkoutSettings(): ?PageSettings
    {
        $page = $this->page();

        return $page === null ? null : new PageSettings(
            currency: $this->fieldValue($page, 'currency'),
            uiMode: $this->fieldValue($page, 'uiMode'),
        );
    }

    /** Read only what PHP-defined zones inherit so unrelated invalid Page fields cannot hide them in the Panel. */
    public function shippingZoneDefaults(): ?PageSettings
    {
        $page = $this->page();

        return $page === null ? null : new PageSettings(
            currency: $this->fieldValue($page, 'currency'),
            shippingTaxBehavior: $this->fieldValue($page, 'shippingTaxBehavior'),
            shippingTaxCode: $this->fieldValue($page, 'shippingTaxCode'),
        );
    }

    public function settings(): ?PageSettings
    {
        $page = $this->page();

        if ($page === null) {
            return null;
        }

        return new PageSettings(
            priceSource: $this->fieldValue($page, 'priceSource'),
            currency: $this->fieldValue($page, 'currency'),
            defaultRequiresShipping: $this->fieldValue($page, 'defaultRequiresShipping'),
            uiMode: $this->fieldValue($page, 'uiMode'),
            successDestination: $this->fieldValue($page, 'successDestination', 'current'),
            cancelDestination: $this->fieldValue($page, 'cancelDestination', 'current'),
            returnDestination: $this->fieldValue($page, 'returnDestination', 'current'),
            billingAddressCollection: $this->fieldValue($page, 'billingAddressCollection'),
            individualNameCollection: $this->fieldValue($page, 'individualNameCollection'),
            businessNameCollection: $this->fieldValue($page, 'businessNameCollection'),
            phoneNumberCollection: $this->fieldValue($page, 'phoneNumberCollection'),
            taxIdCollection: $this->fieldValue($page, 'taxIdCollection'),
            termsOfServiceConsent: $this->fieldValue($page, 'termsOfServiceConsent'),
            promotionsConsent: $this->fieldValue($page, 'promotionsConsent'),
            customFields: $this->customFieldDefinitions($page),
            allowPromotionCodes: $this->fieldValue($page, 'allowPromotionCodes'),
            automaticTax: $this->fieldValue($page, 'automaticTax'),
            taxBehavior: $this->fieldValue($page, 'taxBehavior'),
            shippingZones: $this->shippingZoneDefinitions($page),
            shippingTaxBehavior: $this->fieldValue($page, 'shippingTaxBehavior'),
            shippingTaxCode: $this->fieldValue($page, 'shippingTaxCode'),
            cleanupIncompleteOrders: $this->fieldValue($page, 'cleanupIncompleteOrders'),
            incompleteOrderRetentionDays: $this->fieldValue($page, 'incompleteOrderRetentionDays'),
            cleanupUnpaidOrders: $this->fieldValue($page, 'cleanupUnpaidOrders'),
            unpaidOrderRetentionDays: $this->fieldValue($page, 'unpaidOrderRetentionDays'),
        );
    }

    public function page(): ?StripeCheckoutPage
    {
        $page = $this->find();

        return $page === null ? null : $this->validate($page);
    }

    private function find(): ?Page
    {
        $page = $this->kirby->site()->findPageOrDraft(StripeCheckoutPage::ID);

        // A failed Page::create() can leave Kirby's temporary model in memory.
        // Only persisted Pages can satisfy initialization or diagnostics.
        return $page?->exists() === true ? $page : null;
    }

    private function validate(Page $page): StripeCheckoutPage
    {
        if (
            $page->id() !== StripeCheckoutPage::ID
            || $page->isDraft() === false
            || $page->intendedTemplate()->name() !== StripeCheckoutPage::TEMPLATE
            || $page instanceof StripeCheckoutPage === false
        ) {
            throw new ConfigurationException(
                PersistenceErrorCode::MODEL_MISMATCH,
                StripeCheckoutPage::ID,
            );
        }

        try {
            $metadata = Yaml::decode(
                $this->fieldValue($page, 'stripeCheckout'),
            );
        } catch (Throwable) {
            throw new ConfigurationException(
                PersistenceErrorCode::CONTENT_INVALID,
                'stripeCheckout',
            );
        }

        if (($metadata['owner'] ?? null) !== StripeCheckoutPage::OWNER) {
            throw new ConfigurationException(
                PersistenceErrorCode::OWNER_MISMATCH,
                StripeCheckoutPage::ID,
            );
        }

        if (($metadata['schemaVersion'] ?? null) !== StripeCheckoutPage::SCHEMA_VERSION) {
            throw new ConfigurationException(
                PersistenceErrorCode::SCHEMA_UNSUPPORTED,
                StripeCheckoutPage::ID,
            );
        }

        if (array_diff(array_keys($metadata), ['owner', 'schemaVersion']) !== []) {
            throw new ConfigurationException(
                PersistenceErrorCode::CONTENT_INVALID,
                'stripeCheckout',
            );
        }

        return $page;
    }

    private function fieldValue(Page $page, string $fieldName, string $language = 'default'): mixed
    {
        try {
            return $page->content($language)->get($fieldName)->value();
        } catch (KirbyException $error) {
            // A translation can fail to load even after the default Settings Page was verified.
            throw new ConfigurationException(PersistenceErrorCode::CONTENT_INVALID, $fieldName, $error);
        }
    }

    /** @return list<array<string, mixed>>|null */
    private function customFieldDefinitions(Page $page): ?array
    {
        $canonicalValue = $this->fieldValue($page, 'customFields');

        if ($canonicalValue === null || $canonicalValue === '') {
            return null;
        }

        try {
            $adapter = new CustomFieldStructureAdapter();
            $canonical = $adapter->canonical($canonicalValue);

            if ($this->kirby->language()?->isDefault() === false) {
                $localized = $adapter->localized(
                    $canonical,
                    $this->fieldValue($page, 'customFields', 'current'),
                );

                return $adapter->definitions($localized);
            }

            return $adapter->definitions($canonical);
        } catch (InvalidArgumentException $error) {
            throw new ConfigurationException(
                PersistenceErrorCode::CONTENT_INVALID,
                'settings.customFields',
                previous: $error,
            );
        }
    }

    /** @return list<array<string, mixed>>|null */
    private function shippingZoneDefinitions(Page $page): ?array
    {
        $canonicalValue = $this->fieldValue($page, 'shippingZones');

        if ($canonicalValue === null || $canonicalValue === '') {
            return null;
        }

        try {
            $adapter = new ShippingZoneStructureAdapter();
            $canonical = $adapter->canonical($canonicalValue);

            if ($this->kirby->language()?->isDefault() === false) {
                $localized = $adapter->localized(
                    $canonical,
                    $this->fieldValue($page, 'shippingZones', 'current'),
                );

                return $adapter->definitions($localized);
            }

            return $adapter->definitions($canonical);
        } catch (InvalidArgumentException $error) {
            throw new ConfigurationException(
                PersistenceErrorCode::CONTENT_INVALID,
                'settings.shippingZones',
                previous: $error,
            );
        }
    }
}
