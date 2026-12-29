<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Configuration;

use Closure;
use Kirby\Toolkit\A;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Collection\BillingAddressCollection;
use ProgrammatorDev\StripeCheckout\Collection\NameCollectionMode;
use ProgrammatorDev\StripeCheckout\Collection\TaxIdCollection;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\ProductResolverInterface;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingResolverInterface;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingTaxCode;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use SensitiveParameter;

/**
 * Validates the options requested by each operation. Diagnostics checks all sections.
 *
 * @internal
 */
final class ConfigurationResolver
{
    private const PREFIX = 'programmatordev.stripe-checkout';

    public function __construct(
        private readonly StripeCurrencyRegistry $stripeCurrencyRegistry = new StripeCurrencyRegistry(),
        private readonly ?string $languageCode = null,
    ) {}

    /**
     * Resolve the structural switch independently so broken product settings cannot prevent customers from removing stale selections.
     *
     * @param array<mixed> $options
     */
    public function cartEnabled(#[SensitiveParameter] array $options): bool
    {
        $this->validateGroup($options, 'cart');
        $enabled = $this->optionWithDefault($options, 'cart', 'enabled', true);

        if (is_bool($enabled) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'cart.enabled');
        }

        return $enabled;
    }

    /**
     * Returns explicit non-null PHP setting leaves without resolving values that may depend on their Page-owned peers.
     *
     * @param array<mixed> $options
     * @return list<string>
     */
    public function lockedSettingNames(#[SensitiveParameter] array $options): array
    {
        return array_keys($this->phpSettings($options));
    }

    /** @param array<mixed> $options */
    public function housekeepingBatchSize(#[SensitiveParameter] array $options): int
    {
        $this->validateGroup($options, 'housekeeping');
        $batchSize = $this->optionWithDefault($options, 'housekeeping', 'batchSize', Defaults::HOUSEKEEPING_BATCH_SIZE);

        if (is_int($batchSize) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'housekeeping.batchSize');
        }

        if ($batchSize < 1 || $batchSize > 100) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'housekeeping.batchSize');
        }

        return $batchSize;
    }

    /** @param array<mixed> $options */
    public function lifecycleDeliveryPayloadRetentionDays(#[SensitiveParameter] array $options): int
    {
        $this->validateGroup($options, 'housekeeping');
        $lifecycleDeliveryPayloadRetentionDays = $this->optionWithDefault(
            $options,
            'housekeeping',
            'lifecycleDeliveryPayloadRetentionDays',
            Defaults::LIFECYCLE_DELIVERY_PAYLOAD_RETENTION_DAYS,
        );

        if (is_int($lifecycleDeliveryPayloadRetentionDays) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'housekeeping.lifecycleDeliveryPayloadRetentionDays');
        }

        if ($lifecycleDeliveryPayloadRetentionDays < 1) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'housekeeping.lifecycleDeliveryPayloadRetentionDays');
        }

        return $lifecycleDeliveryPayloadRetentionDays;
    }

    /** @param array<mixed> $options */
    public function orderNumberFormatter(#[SensitiveParameter] array $options): ?Closure
    {
        $this->validateGroup($options, 'orders');
        $formatter = A::get($options, self::PREFIX . '.orders.numberFormatter');

        if ($formatter !== null && $formatter instanceof Closure === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'orders.numberFormatter');
        }

        return $formatter;
    }

    /** @param array<mixed> $options */
    public function cartRenderer(#[SensitiveParameter] array $options): ?Closure
    {
        $this->validateGroup($options, 'cart');
        $renderer = A::get($options, self::PREFIX . '.cart.renderer');

        if ($renderer !== null && $renderer instanceof Closure === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'cart.renderer');
        }

        return $renderer;
    }

    /** @param array<mixed> $options */
    public function products(#[SensitiveParameter] array $options): ProductConfiguration
    {
        $this->validateGroup($options, 'products');
        $productResolver = A::get($options, self::PREFIX . '.products.resolver');

        if ($productResolver !== null && $productResolver instanceof ProductResolverInterface === false && $productResolver instanceof Closure === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'products.resolver');
        }

        $fields = [
            'name' => 'title',
            'description' => 'description',
            'images' => ['productImages'],
            'sku' => 'sku',
            'price' => 'price',
            'stripePrice' => 'stripePrice',
            'taxCode' => 'taxCode',
            'requiresShipping' => 'requiresShipping',
            'options' => 'options',
        ];
        $fieldMappings = A::get($options, self::PREFIX . '.products.fields', []);

        if (is_array($fieldMappings) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'products.fields');
        }

        foreach ($fields as $key => $default) {
            $value = $this->optionWithDefault($options, 'products.fields', $key, $default);

            if ($key === 'description' && $value === null) {
                $fields[$key] = null;

                continue;
            }

            if ($key === 'images') {
                $fields[$key] = $this->resolveImageFields($value);

                continue;
            }

            if ($this->validFieldHandle($value) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'products.fields.' . $key);
            }

            $fields[$key] = $value;
        }

        /** @var array{name: string, description: ?string, images: list<string>, sku: string, price: string, stripePrice: string, taxCode: string, requiresShipping: string, options: string} $fields */
        return new ProductConfiguration(
            productResolver: $productResolver,
            productFields: new ProductFields(
                name: $fields['name'],
                description: $fields['description'],
                images: $fields['images'],
                sku: $fields['sku'],
                price: $fields['price'],
                stripePrice: $fields['stripePrice'],
                taxCode: $fields['taxCode'],
                requiresShipping: $fields['requiresShipping'],
                options: $fields['options'],
            ),
        );
    }

    /** @param array<mixed> $options */
    public function shippingResolver(#[SensitiveParameter] array $options): ShippingResolverInterface|Closure|null
    {
        $this->validateGroup($options, 'shipping');
        $shippingResolver = A::get($options, self::PREFIX . '.shipping.resolver');

        if (
            $shippingResolver !== null
            && $shippingResolver instanceof ShippingResolverInterface === false
            && $shippingResolver instanceof Closure === false
        ) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'shipping.resolver');
        }

        return $shippingResolver;
    }

    /** @return list<string> */
    private function resolveImageFields(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        $values = is_string($value) ? [$value] : $value;

        if (is_array($values) === false || array_is_list($values) === false || $values === []) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'products.fields.images');
        }

        $normalized = [];

        foreach ($values as $field) {
            if (is_string($field) === false || $this->validFieldHandle($field) === false || isset($normalized[$field])) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'products.fields.images');
            }

            $normalized[$field] = true;
        }

        return array_keys($normalized);
    }

    private function validFieldHandle(mixed $value): bool
    {
        return is_string($value)
            && preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/D', $value) === 1;
    }

    /** @param array<mixed> $options */
    public function stripe(#[SensitiveParameter] array $options): StripeConfiguration
    {
        return new StripeConfiguration(
            secretKey: $this->stripeSecretKey($options),
            publishableKey: $this->stripePublishableKey($options),
            webhookSecret: $this->stripeWebhookSecret($options),
        );
    }

    /** @param array<mixed> $options */
    public function stripeSecretKey(#[SensitiveParameter] array $options): ?string
    {
        $secretKey = $this->stripeCredential($options, 'secretKey');

        // The SDK rejects whitespace during client construction. Diagnostics must detect it without building a client.
        // https://github.com/stripe/stripe-php/blob/v23.1.0/lib/BaseStripeClient.php#L506-L510
        if ($secretKey !== null && preg_match('/\s/', $secretKey) === 1) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'stripe.secretKey');
        }

        return $secretKey;
    }

    /** @param array<mixed> $options */
    public function stripePublishableKey(#[SensitiveParameter] array $options): ?string
    {
        return $this->stripeCredential($options, 'publishableKey');
    }

    /** @param array<mixed> $options */
    public function stripeWebhookSecret(#[SensitiveParameter] array $options): ?string
    {
        return $this->stripeCredential($options, 'webhookSecret');
    }

    /** @param array<mixed> $options */
    private function stripeCredential(#[SensitiveParameter] array $options, string $key): ?string
    {
        $this->validateGroup($options, 'stripe');
        $path = 'stripe.' . $key;
        $value = A::get($options, self::PREFIX . '.' . $path);

        if ($value !== null && is_string($value) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, $path);
        }

        if ($value !== null && ($value === '' || trim($value) !== $value)) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
        }

        // A public key cannot authenticate server requests or verify webhook signatures.
        if ($value !== null && $key !== 'publishableKey' && str_starts_with($value, 'pk_')) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, $path);
        }

        return $value;
    }

    /**
     * @param array<mixed> $options
     * @return array<string, mixed>
     */
    private function phpSettings(#[SensitiveParameter] array $options, string ...$names): array
    {
        $this->validateGroup($options, 'settings');
        $settings = [];

        // A dotted override can sit outside the settings array. Resolve each path the same way for Panel locks and runtime values.
        foreach ($names ?: array_keys(Defaults::SETTINGS) as $name) {
            $value = A::get($options, self::PREFIX . '.settings.' . $name);

            if ($value !== null) {
                $settings[$name] = $value;
            }
        }

        return $settings;
    }

    /** @param array<mixed> $options */
    public function checkoutSettings(#[SensitiveParameter] array $options, ?PageSettings $pageSettings): CheckoutSettings
    {
        return $this->resolveCheckoutSettings($this->phpSettings($options, 'currency', 'uiMode'), $pageSettings);
    }

    /** @param array<string, mixed> $settings */
    private function resolveCheckoutSettings(array $settings, ?PageSettings $pageSettings): CheckoutSettings
    {
        $currency = $settings['currency'] ?? null;

        if ($currency !== null && is_string($currency) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.currency');
        }

        if (
            $currency !== null
            && $this->stripeCurrencyRegistry->supports($currency) === false
        ) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.currency');
        }

        $uiMode = $settings['uiMode'] ?? null;

        if ($uiMode !== null && is_string($uiMode) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.uiMode');
        }

        if ($uiMode !== null && UiMode::tryFrom($uiMode) === null) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.uiMode');
        }

        return new CheckoutSettings(
            uiModeSetting: $this->resolveSetting($uiMode, $pageSettings?->uiMode(), Defaults::SETTINGS['uiMode']),
            currencySetting: $this->resolveSetting($currency, $pageSettings?->currency(), Defaults::SETTINGS['currency']),
        );
    }

    /**
     * Store settings can depend on one another across PHP and the Settings Page.
     * For example, PHP shipping zones can use the currency saved in the Panel.
     *
     * @param array<mixed> $options
     */
    public function settings(
        #[SensitiveParameter]
        array $options,
        ?PageSettings $pageSettings = null,
        ?CheckoutSettings $checkoutSettings = null,
    ): Settings {
        $settings = $this->phpSettings($options);
        $checkoutSettings ??= $this->resolveCheckoutSettings($settings, $pageSettings);
        $priceSource = $settings['priceSource'] ?? null;

        if ($priceSource !== null && is_string($priceSource) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.priceSource');
        }

        if (
            $priceSource !== null
            && PriceSource::tryFrom($priceSource) === null
        ) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.priceSource');
        }

        if (isset($settings['defaultRequiresShipping']) && is_bool($settings['defaultRequiresShipping']) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.defaultRequiresShipping');
        }

        foreach (['successDestination', 'cancelDestination', 'returnDestination'] as $name) {
            $destination = $settings[$name] ?? null;

            if ($destination !== null && is_string($destination) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.' . $name);
            }

            if ($destination !== null && ($destination === '' || trim($destination) !== $destination)) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.' . $name);
            }
        }

        $choiceSettings = [
            'billingAddressCollection' => array_column(BillingAddressCollection::cases(), 'value'),
            'individualNameCollection' => array_column(NameCollectionMode::cases(), 'value'),
            'businessNameCollection' => array_column(NameCollectionMode::cases(), 'value'),
            'taxIdCollection' => array_column(TaxIdCollection::cases(), 'value'),
            'taxBehavior' => array_column(TaxBehavior::cases(), 'value'),
            'shippingTaxBehavior' => array_column(TaxBehavior::cases(), 'value'),
            'shippingTaxCode' => array_column(ShippingTaxCode::cases(), 'value'),
        ];

        foreach ($choiceSettings as $name => $allowedValues) {
            $value = $settings[$name] ?? null;

            if ($value !== null && is_string($value) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.' . $name);
            }

            if ($value !== null && in_array($value, $allowedValues, true) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.' . $name);
            }
        }

        $booleanSettings = [
            'phoneNumberCollection',
            'termsOfServiceConsent',
            'promotionsConsent',
            'allowPromotionCodes',
            'automaticTax',
        ];

        foreach ($booleanSettings as $name) {
            if (isset($settings[$name]) && is_bool($settings[$name]) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.' . $name);
            }
        }

        if (isset($settings['customFields']) && is_array($settings['customFields']) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.customFields');
        }

        if (isset($settings['shippingZones']) && is_array($settings['shippingZones']) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.shippingZones');
        }

        foreach (Defaults::RETENTION as $name => $default) {
            $value = $settings[$name] ?? null;

            if ($value !== null && (is_bool($default) ? is_bool($value) === false : is_int($value) === false)) {
                throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.' . $name);
            }

            if (is_int($value) && $value < 1) {
                throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'settings.' . $name);
            }
        }

        /** @var array<string, Setting> $effective */
        $effective = [];

        foreach (Defaults::SETTINGS as $name => $default) {
            $effective[$name] = match ($name) {
                'currency' => $checkoutSettings->currencySetting,
                'uiMode' => $checkoutSettings->uiModeSetting,
                default => $this->resolveSetting($settings[$name] ?? null, $pageSettings?->value($name), $default),
            };
        }

        $shippingTaxBehavior = $effective['shippingTaxBehavior']->value();
        $shippingTaxCode = $effective['shippingTaxCode']->value();
        $currency = $checkoutSettings->currency;

        if (
            is_string($shippingTaxBehavior) === false
            || is_string($shippingTaxCode) === false
        ) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.shippingZones');
        }

        $rawShippingZones = $effective['shippingZones']->value();

        if (is_array($rawShippingZones) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.shippingZones');
        }

        $shippingZoneFactory = new ShippingZoneFactory(
            currency: $currency,
            defaultTaxBehavior: TaxBehavior::from($shippingTaxBehavior),
            defaultTaxCode: ShippingTaxCode::from($shippingTaxCode)->taxCode(),
            languageCode: $this->languageCode,
        );
        $shippingZoneResolution = $shippingZoneFactory->resolve($rawShippingZones);
        $shippingZonesSetting = $effective['shippingZones'];
        $effective['shippingZones'] = new Setting(
            settingValue: $shippingZoneResolution->definitions(),
            settingSource: $shippingZonesSetting->source(),
            shadowed: $shippingZonesSetting->hasShadowedValue(),
            pageShadow: $shippingZonesSetting->shadowedValue(),
        );

        $customFields = $effective['customFields']->value();

        if (is_array($customFields) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'settings.customFields');
        }

        $customFieldFactory = new CustomFieldFactory($this->languageCode);
        $customFieldResolution = $customFieldFactory->resolve($customFields);
        $customFieldsSetting = $effective['customFields'];
        $effective['customFields'] = new Setting(
            settingValue: $customFieldResolution->definitions(),
            settingSource: $customFieldsSetting->source(),
            shadowed: $customFieldsSetting->hasShadowedValue(),
            pageShadow: $customFieldsSetting->shadowedValue(),
        );

        return new Settings(
            settings: $effective,
            checkoutSettings: $checkoutSettings,
            customFields: $customFieldResolution->items(),
            shippingZones: $shippingZoneResolution->items(),
        );
    }

    private function resolveSetting(
        mixed $phpValue,
        mixed $pageValue,
        mixed $internalDefault = null,
    ): Setting {
        // Null is deliberately "unset" and therefore cannot create a PHP lock.
        return match (true) {
            $phpValue !== null => new Setting(
                settingValue: $phpValue,
                settingSource: SettingSource::Php,
                shadowed: $pageValue !== null,
                pageShadow: $pageValue,
            ),
            $pageValue !== null => new Setting(
                settingValue: $pageValue,
                settingSource: SettingSource::Page,
            ),
            default => new Setting(
                settingValue: $internalDefault,
                settingSource: SettingSource::InternalDefault,
            ),
        };
    }

    /**
     * @param array<mixed> $options
     * @return array<string, array<string, string>>
     */
    public function translations(#[SensitiveParameter] array $options): array
    {
        $root = $this->pluginOptions($options);
        $translationKey = self::PREFIX . '.translations';

        // Translation registration runs before Kirby's App::bakeOptions() merges these two maps.
        if (array_key_exists($translationKey, $options)) {
            $root = array_replace_recursive($root, ['translations' => $options[$translationKey]]);
        }

        $translations = A::get($root, 'translations', array_key_exists('translations', $root) ? null : []);

        if (is_array($translations) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, 'translations');
        }

        $translationOverrides = [];
        $knownSuffixes = array_fill_keys(Catalogue::suffixes(), true);

        foreach ($translations as $locale => $overrides) {
            if (
                is_string($locale) === false
                || preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $locale) !== 1
            ) {
                throw new ConfigurationException(ConfigurationErrorCode::TRANSLATION_INVALID, 'translations');
            }

            if (is_array($overrides) === false) {
                throw new ConfigurationException(ConfigurationErrorCode::TRANSLATION_INVALID, 'translations.' . $locale);
            }

            foreach ($overrides as $key => $value) {
                $path = 'translations.' . $locale;

                if (is_string($key) === false || trim($key) === '') {
                    throw new ConfigurationException(ConfigurationErrorCode::TRANSLATION_INVALID, $path);
                }

                $path .= '.' . $key;

                if (isset($knownSuffixes[$key]) === false) {
                    throw new ConfigurationException(ConfigurationErrorCode::TRANSLATION_INVALID, $path);
                }

                if (
                    is_string($value) === false
                    || trim($value) === ''
                    || TextValidator::isSingleLine($value) === false
                ) {
                    throw new ConfigurationException(ConfigurationErrorCode::TRANSLATION_INVALID, $path);
                }

                $translationOverrides[$locale][$key] = $value;
            }
        }

        ksort($translationOverrides);

        foreach ($translationOverrides as $locale => $overrides) {
            ksort($overrides);
            $translationOverrides[$locale] = $overrides;
        }

        return $translationOverrides;
    }

    /**
     * @param array<mixed> $options
     * @return array<mixed>
     */
    private function pluginOptions(#[SensitiveParameter] array $options): array
    {
        $root = A::get($options, self::PREFIX, array_key_exists(self::PREFIX, $options) ? null : []);

        if (is_array($root) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::ROOT_INVALID);
        }

        return $root;
    }

    /** @param array<mixed> $options */
    private function validateGroup(#[SensitiveParameter] array $options, string $section): void
    {
        $root = $this->pluginOptions($options);
        $path = self::PREFIX . '.' . $section;
        $declared = array_key_exists($section, $root) || array_key_exists($path, $options);
        $values = A::get($options, $path, $declared ? null : []);

        if (is_array($values) === false) {
            throw new ConfigurationException(ConfigurationErrorCode::TYPE_INVALID, $section);
        }
    }

    /**
     * Kirby treats null as missing. Only use the default when the option was omitted entirely.
     * For example, a null image mapping explicitly disables product images.
     *
     * @param array<mixed> $options
     */
    private function optionWithDefault(#[SensitiveParameter] array $options, string $section, string $key, mixed $default): mixed
    {
        $path = self::PREFIX . '.' . $section;
        $value = A::get($options, $path . '.' . $key);

        if ($value !== null || array_key_exists($path . '.' . $key, $options)) {
            return $value;
        }

        $group = A::get($options, $path);

        if (is_array($group) && array_key_exists($key, $group)) {
            return null;
        }

        if (isset($options[$path])) {
            return $default;
        }

        $root = $this->pluginOptions($options);

        if (array_key_exists($section . '.' . $key, $root)) {
            return null;
        }

        // A dotted field map replaces the mappings inside products, including keys like fields.images.
        if ($section !== 'products.fields' || isset($root[$section])) {
            return $default;
        }

        $products = A::get($options, self::PREFIX . '.products');

        return is_array($products) && array_key_exists('fields.' . $key, $products) ? null : $default;
    }
}
