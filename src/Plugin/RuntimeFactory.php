<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Plugin;

use Closure;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Content\Field;
use Kirby\Uuid\Uuid;
use Kirby\Uuid\Uuids;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartViewFactory;
use ProgrammatorDev\StripeCheckout\Cart\Internal\KirbySessionCartStore;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptContextResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\BrowserAttemptStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CartSubmissionFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutBootstrapFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutFormFailureStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutPreparationFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultResponse;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultStore;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionCreator;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionReconciler;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSessionRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionInput;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutSubmissionResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutUrlBuilder;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CompletedCheckoutCartClearer;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSubmissionFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DisputeRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\RefundRetriever;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestBuilder;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestContextFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\SessionRequestCustomizer;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Configuration\CheckoutSettings;
use ProgrammatorDev\StripeCheckout\Configuration\Configuration;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationResolver;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Configuration\StripeConfiguration;
use ProgrammatorDev\StripeCheckout\Diagnostics\Internal\DiagnosticReportStore;
use ProgrammatorDev\StripeCheckout\Diagnostics\RemoteDiagnostics;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingRunner;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\HousekeepingStateStore;
use ProgrammatorDev\StripeCheckout\Housekeeping\Internal\OrderReferenceSelector;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingCountryOptions;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Kirby\WebhookRoutes;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderNumberFormatter;
use ProgrammatorDev\StripeCheckout\Order\Internal\RetentionPolicy;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Internal\ClosureProductResolver;
use ProgrammatorDev\StripeCheckout\Product\Internal\GuardedProductResolver;
use ProgrammatorDev\StripeCheckout\Product\Internal\KirbyPageProductResolver;
use ProgrammatorDev\StripeCheckout\Product\Internal\ProductOptionsFactory;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductResolverInterface;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Product\Support\ProductData;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ClosureShippingResolver;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ShippingQuotePipeline;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ShippingZoneResolver;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingResolverInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\CheckoutSessionGatewayInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Checkout\StripeApiCheckoutSessionGateway;
use ProgrammatorDev\StripeCheckout\Stripe\Diagnostics\StripeApiDiagnosticsGateway;
use ProgrammatorDev\StripeCheckout\Stripe\Dispute\StripeApiDisputeGateway;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceCatalogue;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceProviderInterface;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceResolver;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripeApiPriceProvider;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Stripe\Refund\StripeApiRefundGateway;
use ProgrammatorDev\StripeCheckout\Stripe\StripeApiClientFactory;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\StripeApiTaxProvider;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogue;
use ProgrammatorDev\StripeCheckout\Translation\LocaleResolver;
use Stripe\StripeClient;
use Stripe\Util\ApiVersion;

/**
 * Builds and owns the service graph for one public plugin operation.
 *
 * @internal
 */
final class RuntimeFactory
{
    private readonly ConfigurationResolver $configurationResolver;

    private ?Settings $settings = null;

    private ?StripeConfiguration $stripeServerConfiguration = null;

    private ?Configuration $checkoutConfiguration = null;

    private ?CheckoutSettings $checkoutSettings = null;

    private ?CheckoutPreparationFactory $checkoutPreparationFactory = null;

    private ?CheckoutSessionCreator $checkoutSessionCreator = null;

    private ?CheckoutSessionReconciler $checkoutSessionReconciler = null;

    private ?StripeClient $stripeClient = null;

    public function __construct(
        private readonly App $kirby,
    ) {
        $this->configurationResolver = new ConfigurationResolver(languageCode: $kirby->languageCode());
    }

    public function settings(): Settings
    {
        return $this->settings ??= $this->configurationResolver->settings(
            $this->kirby->options(),
            (new StripeCheckoutPageStore($this->kirby))->settings(),
            $this->checkoutSettings,
        );
    }

    public function stripeServerConfiguration(): StripeConfiguration
    {
        return $this->stripeServerConfiguration ??= new StripeConfiguration(
            secretKey: $this->configurationResolver->stripeSecretKey($this->kirby->options()),
        );
    }

    /** @return array<string, string> */
    public function shippingCountryOptions(): array
    {
        return (new ShippingCountryOptions($this->kirby))->forCheckout(
            shippingZones: $this->settings()->shippingZones(),
            customShippingResolver: $this->configurationResolver->shippingResolver($this->kirby->options()) !== null,
        );
    }

    /** @param Closure(): ?Cart $currentCart */
    public function checkoutBootstrapFactory(Closure $currentCart): CheckoutBootstrapFactory
    {
        return new CheckoutBootstrapFactory(
            kirby: $this->kirby,
            checkoutSettings: $this->checkoutSettings(),
            checkoutConfiguration: $this->checkoutConfiguration(...),
            presentationCredentials: $this->presentationCredentials(...),
            sessionRequestContextFactory: new SessionRequestContextFactory($this->kirby),
            checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
            currentCart: $currentCart,
            browserAttemptStore: $this->browserAttemptStore(),
            checkoutFormFailureStore: $this->checkoutFormFailureStore(),
        );
    }

    public function browserAttemptStore(): BrowserAttemptStore
    {
        return new BrowserAttemptStore($this->kirby->session());
    }

    public function checkoutFormFailureStore(): CheckoutFormFailureStore
    {
        return new CheckoutFormFailureStore($this->kirby->session());
    }

    public function checkoutResultStore(): CheckoutResultStore
    {
        return new CheckoutResultStore($this->kirby->session());
    }

    public function checkoutResultResponse(string $destinationUrl, ?string $languageCode): CheckoutResultResponse
    {
        return new CheckoutResultResponse(
            checkoutResultStoreFactory: $this->checkoutResultStore(...),
            checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
            destinationUrl: $destinationUrl,
            languageCode: $languageCode,
        );
    }

    public function checkoutResultResolver(): CheckoutResultResolver
    {
        return new CheckoutResultResolver(
            kirby: $this->kirby,
            results: $this->checkoutResultStore(),
            orders: $this->orderPageStore(),
        );
    }

    public function orderPageStore(): OrderPageStore
    {
        return new OrderPageStore($this->kirby);
    }

    public function checkoutSubmissionResolver(CheckoutSubmissionInput $checkoutSubmissionInput): CheckoutSubmissionResolver
    {
        // Missing credentials must fail before form recovery can issue a replacement for an unverified purchase.
        $checkoutSessionCreator = $this->checkoutSessionCreator();
        $browserAttemptStore = $this->browserAttemptStore();
        $submissionFactory = match ($checkoutSubmissionInput->checkoutSource()) {
            CheckoutSource::Direct => new DirectSubmissionFactory($browserAttemptStore),
            CheckoutSource::Cart => $this->cartSubmissionFactory($browserAttemptStore),
        };

        return new CheckoutSubmissionResolver(
            kirby: $this->kirby,
            checkoutSettings: $this->checkoutSettings(),
            checkoutConfiguration: $this->checkoutConfiguration(...),
            checkoutPreparationFactory: $this->checkoutPreparationFactory(...),
            sessionRequestContextFactory: new SessionRequestContextFactory($this->kirby),
            browserAttemptStore: $browserAttemptStore,
            orderPageStore: $this->orderPageStore(),
            checkoutSessionCreator: $checkoutSessionCreator,
            checkoutSubmissionInput: $checkoutSubmissionInput,
            submissionFactory: $submissionFactory,
        );
    }

    private function cartSubmissionFactory(BrowserAttemptStore $browserAttemptStore): CartSubmissionFactory
    {
        $session = $this->kirby->session();
        $cartStore = new KirbySessionCartStore($session, Uuid::generate(...));

        return new CartSubmissionFactory(
            cartEnabled: $this->configurationResolver->cartEnabled($this->kirby->options()),
            session: $session,
            cartStore: $cartStore,
            completedCheckoutCartClearer: $this->createCompletedCheckoutCartClearer(
                $cartStore,
                new CartMutator($cartStore, Uuid::generate(...)),
                $browserAttemptStore,
            ),
            browserAttemptStore: $browserAttemptStore,
        );
    }

    public function checkoutSettings(): CheckoutSettings
    {
        if ($this->checkoutSettings !== null) {
            return $this->checkoutSettings;
        }

        // UUIDs can be disabled between rendering and submitting a form.
        // Both requests need stable Order identity and must distinguish signed-in customers from guests.
        if (Uuids::enabled() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'content.uuid');
        }

        return $this->checkoutSettings = $this->settings?->checkoutSettings() ?? $this->configurationResolver->checkoutSettings(
            $this->kirby->options(),
            (new StripeCheckoutPageStore($this->kirby))->checkoutSettings(),
        );
    }

    public function checkoutConfiguration(): Configuration
    {
        return $this->checkoutConfiguration ??= new Configuration(
            settings: $this->settings(),
            stripeConfiguration: $this->configurationResolver->stripe($this->kirby->options()),
        );
    }

    private function presentationCredentials(): StripeConfiguration
    {
        $stripe = $this->stripeServerConfiguration();

        if ($this->checkoutSettings()->uiMode === UiMode::Hosted) {
            return $stripe;
        }

        return new StripeConfiguration(
            secretKey: $stripe->secretKey(),
            publishableKey: $this->configurationResolver->stripePublishableKey($this->kirby->options()),
        );
    }

    public function cart(): ?Cart
    {
        // Disabled carts must not open a browser session just to return null.
        if ($this->configurationResolver->cartEnabled($this->kirby->options()) === false) {
            return null;
        }

        $cartStore = new KirbySessionCartStore($this->kirby->session(), Uuid::generate(...));
        $cartMutator = new CartMutator($cartStore, Uuid::generate(...));

        return new Cart(
            kirby: $this->kirby,
            completedCheckoutCartClearer: $this->createCompletedCheckoutCartClearer(
                $cartStore,
                $cartMutator,
                new BrowserAttemptStore($this->kirby->session()),
            ),
            cartMutator: $cartMutator,
            cartViewFactory: $this->cartViewFactory(),
        );
    }

    /** Browser-return cleanup uses the same guarded mutation without depending on current cart enablement. */
    public function cartMutator(): CartMutator
    {
        $cartStore = new KirbySessionCartStore($this->kirby->session(), Uuid::generate(...));

        return new CartMutator($cartStore, Uuid::generate(...));
    }

    private function createCompletedCheckoutCartClearer(
        KirbySessionCartStore $cartStore,
        CartMutator $cartMutator,
        BrowserAttemptStore $browserAttemptStore,
    ): CompletedCheckoutCartClearer {
        return new CompletedCheckoutCartClearer(
            cartStore: $cartStore,
            cartMutator: $cartMutator,
            browserAttemptStore: $browserAttemptStore,
            browserAttemptContextResolver: new BrowserAttemptContextResolver($this->kirby, $browserAttemptStore),
            orderPageStore: $this->orderPageStore(),
        );
    }

    public function product(string $reference): Product
    {
        $productResolver = $this->productResolver();

        return $productResolver->resolve(ProductData::reference($reference), $this->productResolutionContext());
    }

    public function productOptionsFromField(Page $page, Field $field): ProductOptions
    {
        $productResolutionContext = $this->productResolutionContext();
        $productConfiguration = $this->configurationResolver->products($this->kirby->options());
        $productOptionsFactory = new ProductOptionsFactory($productConfiguration, $productResolutionContext);
        $productOptions = $productOptionsFactory->fromField($page->content('default'), $field);

        if ($productResolutionContext->priceSource() === PriceSource::Stripe) {
            return $productOptions->withStripePriceResolver($this->displayPriceResolver());
        }

        return $productOptions;
    }

    public function productStripePriceFromField(Field $field): ?StripePrice
    {
        $value = $field->value();

        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value) === false) {
            throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_INVALID);
        }

        return $this->productStripePrice($value);
    }

    public function productStripePrice(StripePriceReference|string $reference): StripePrice
    {
        $reference = is_string($reference)
            ? new StripePriceReference($reference)
            : $reference;
        $currency = $this->settings()->currency();

        if ($currency === null) {
            throw new ConfigurationException(
                ConfigurationErrorCode::REQUIRED_MISSING,
                'settings.currency',
            );
        }

        return $this->stripePriceCatalogue()->find($reference->priceId(), $currency)
            ?? throw new InvalidProductException(ProductErrorCode::STRIPE_PRICE_UNAVAILABLE);
    }

    public function stripePriceCatalogue(): PriceCatalogue
    {
        $priceProvider = $this->configuredStripePriceProvider();
        $stripe = $this->stripeServerConfiguration();

        // Partition by credentials and currency so key rotation cannot reuse another account's or mode's last-good catalogue.
        return new PriceCatalogue(
            cache: $this->kirby->cache('programmatordev.stripe-checkout.prices'),
            priceProvider: $priceProvider,
            priceResolver: $priceProvider === null ? null : new PriceResolver($priceProvider),
            cacheKey: $stripe->hasSecretKey() ? $stripe->secretKeyFingerprint('prices') : 'unconfigured',
        );
    }

    public function stripePriceResolver(): PriceResolver
    {
        $priceProvider = $this->configuredStripePriceProvider();

        if ($priceProvider === null) {
            throw new ConfigurationException(
                ConfigurationErrorCode::CREDENTIAL_MISSING,
                'stripe.secretKey',
            );
        }

        return new PriceResolver($priceProvider);
    }

    public function taxCodeCatalogue(): TaxCodeCatalogue
    {
        $stripe = $this->stripeServerConfiguration();

        return new TaxCodeCatalogue(
            cache: $this->kirby->cache('programmatordev.stripe-checkout.taxCodes'),
            provider: $stripe->hasSecretKey() ? new StripeApiTaxProvider($this->stripeClient()) : null,
            cacheKey: $stripe->hasSecretKey() ? $stripe->secretKeyFingerprint('tax-codes') : 'unconfigured',
        );
    }

    public function checkoutSessionGateway(): CheckoutSessionGatewayInterface
    {
        return new StripeApiCheckoutSessionGateway($this->stripeClient());
    }

    public function cartViewFactory(): CartViewFactory
    {
        return new CartViewFactory(
            kirby: $this->kirby,
            // A retained Cart can survive login/logout and language changes in the same request.
            // Capture current inputs and create a fresh Price lookup for each Cart operation.
            checkoutResolverFactory: fn(): CheckoutResolver => (new self($this->kirby))->cartPricingResolver(),
        );
    }

    private function cartPricingResolver(): CheckoutResolver
    {
        $settings = $this->settings();
        $settings->checkoutSettings()->requireCurrency();

        if ($settings->priceSource() === PriceSource::Stripe && $this->stripeServerConfiguration()->hasSecretKey() === false) {
            throw new ConfigurationException(ConfigurationErrorCode::CREDENTIAL_MISSING, 'stripe.secretKey');
        }

        return $this->checkoutResolver();
    }

    public function checkoutResolver(): CheckoutResolver
    {
        $shippingResolver = $this->configurationResolver->shippingResolver($this->kirby->options());

        return new CheckoutResolver(
            settings: $this->settings(),
            productResolutionContextFactory: $this->productResolutionContext(...),
            productResolver: $this->productResolver(),
            stripePriceResolverFactory: $this->stripePriceResolver(...),
            shippingQuotePipeline: new ShippingQuotePipeline($this->kirby, $this->shippingResolver($shippingResolver)),
            shippingCountryOptions: new ShippingCountryOptions($this->kirby),
            customShippingResolver: $shippingResolver !== null,
        );
    }

    public function checkoutPreparationFactory(): CheckoutPreparationFactory
    {
        return $this->checkoutPreparationFactory ??= new CheckoutPreparationFactory(
            checkoutResolver: $this->checkoutResolver(),
            orderNumberFormatter: new OrderNumberFormatter($this->configurationResolver->orderNumberFormatter($this->kirby->options())),
            sessionRequestBuilder: new SessionRequestBuilder(
                kirby: $this->kirby,
                settings: $this->settings(),
                checkoutUrlBuilder: new CheckoutUrlBuilder($this->kirby),
            ),
            sessionRequestCustomizer: new SessionRequestCustomizer($this->kirby),
        );
    }

    public function checkoutSessionCreator(): CheckoutSessionCreator
    {
        return $this->checkoutSessionCreator ??= new CheckoutSessionCreator(
            checkoutSettings: $this->checkoutSettings(),
            stripeConfiguration: $this->stripeServerConfiguration(),
            sessionRequestContextFactory: new SessionRequestContextFactory($this->kirby),
            orderPageStore: new OrderPageStore($this->kirby),
            browserAttemptStore: $this->browserAttemptStore(),
            sessionGateway: $this->checkoutSessionGateway(),
            checkoutPreparationFactory: $this->checkoutPreparationFactory(...),
            stripeApiVersion: ApiVersion::CURRENT,
        );
    }

    /** Reconciliation uses the saved Order and can run when current storefront settings are invalid. */
    public function checkoutSessionReconciler(): CheckoutSessionReconciler
    {
        return $this->checkoutSessionReconciler ??= new CheckoutSessionReconciler(
            orderPageStore: $this->orderPageStore(),
            checkoutSessionRetriever: new CheckoutSessionRetriever($this->checkoutSessionGateway()),
            credentialMode: $this->stripeServerConfiguration()->secretKeyMode(),
            refundRetriever: new RefundRetriever(new StripeApiRefundGateway($this->stripeClient())),
            disputeRetriever: new DisputeRetriever(new StripeApiDisputeGateway($this->stripeClient())),
        );
    }

    public function housekeepingRunner(): HousekeepingRunner
    {
        $batchSize = $this->configurationResolver->housekeepingBatchSize($this->kirby->options());
        $orderPageStore = $this->orderPageStore();

        return new HousekeepingRunner(
            kirby: $this->kirby,
            orderPageStore: $orderPageStore,
            orderReferenceSelector: new OrderReferenceSelector($orderPageStore),
            housekeepingStateStore: new HousekeepingStateStore($this->kirby),
            retentionPolicy: $this->retentionPolicy(),
            checkoutSessionReconcilerFactory: $this->checkoutSessionReconciler(...),
            batchSize: $batchSize,
        );
    }

    private function retentionPolicy(): ?RetentionPolicy
    {
        try {
            $pageSettings = (new StripeCheckoutPageStore($this->kirby))->settings();

            // Only a readable Settings Page can authorize deletion, including when defaults apply.
            return $pageSettings === null
                ? null
                : new RetentionPolicy($this->configurationResolver->settings($this->kirby->options(), $pageSettings));
        } catch (ConfigurationException) {
            // Invalid Settings must never activate deletion defaults. The runner can still prune by saved deadline.
            return null;
        }
    }

    public function hasValidHousekeepingBatchSize(): bool
    {
        try {
            $this->configurationResolver->housekeepingBatchSize($this->kirby->options());

            return true;
        } catch (ConfigurationException) {
            return false;
        }
    }

    public function hasStripeServerKey(): bool
    {
        try {
            return $this->stripeServerConfiguration()->hasSecretKey();
        } catch (ConfigurationException) {
            return false;
        }
    }

    public function remoteDiagnostics(): RemoteDiagnostics
    {
        $stripe = $this->stripeServerConfiguration();

        return new RemoteDiagnostics(
            gateway: new StripeApiDiagnosticsGateway($this->stripeClient()),
            store: $this->diagnosticReportStore(),
            configuredMode: $stripe->secretKeyMode(),
            canonicalWebhookUrl: WebhookRoutes::url($this->kirby),
        );
    }

    /** Resolves the cached report's scope without constructing a Stripe client. */
    public function diagnosticReportStore(): DiagnosticReportStore
    {
        // An SDK upgrade can change the expected webhook API version while the Stripe configuration stays the same.
        $scope = $this->hasStripeServerKey()
            ? $this->stripeServerConfiguration()->secretKeyFingerprint('diagnostics:' . ApiVersion::CURRENT . ':' . WebhookRoutes::url($this->kirby))
            : null;

        return new DiagnosticReportStore(
            cache: $this->kirby->cache('programmatordev.stripe-checkout.diagnostics'),
            scope: $scope,
        );
    }

    private function productResolver(): GuardedProductResolver
    {
        $productConfiguration = $this->configurationResolver->products($this->kirby->options());
        $configured = $productConfiguration->resolver();

        $productResolver = match (true) {
            $configured instanceof ProductResolverInterface => $configured,
            $configured instanceof Closure => new ClosureProductResolver($configured),
            default => new KirbyPageProductResolver($productConfiguration),
        };

        return new GuardedProductResolver(
            productResolver: $productResolver,
            stripePriceResolver: $this->displayPriceResolver(),
        );
    }

    private function shippingResolver(ShippingResolverInterface|Closure|null $configured): ShippingResolverInterface
    {
        return match (true) {
            $configured instanceof ShippingResolverInterface => $configured,
            $configured instanceof Closure => new ClosureShippingResolver($configured),
            default => new ShippingZoneResolver($this->settings()->shippingZones()),
        };
    }

    private function productResolutionContext(): ProductResolutionContext
    {
        $settings = $this->settings();

        return new ProductResolutionContext(
            site: $this->kirby->site(),
            user: $this->kirby->user(),
            languageCode: $this->kirby->languageCode(),
            locale: (new LocaleResolver($this->kirby))->resolve(),
            priceSource: $settings->priceSource(),
            settings: $settings,
        );
    }

    /** @return Closure(StripePriceReference): StripePrice */
    private function displayPriceResolver(): Closure
    {
        // Several variants can inherit the same Stripe Price. Share display lookups only within this catalogue read.
        $stripePrices = [];

        return function (StripePriceReference $stripePriceReference) use (&$stripePrices): StripePrice {
            return $stripePrices[$stripePriceReference->priceId()] ??= $this->productStripePrice($stripePriceReference);
        };
    }

    private function configuredStripePriceProvider(): ?PriceProviderInterface
    {
        $stripe = $this->stripeServerConfiguration();
        $secretKey = $stripe->secretKey();

        return $secretKey === null
            ? null
            : new StripeApiPriceProvider($this->stripeClient());
    }

    private function stripeClient(): StripeClient
    {
        if ($this->stripeClient !== null) {
            return $this->stripeClient;
        }

        $configuration = $this->checkoutConfiguration?->stripe() ?? $this->stripeServerConfiguration();
        $version = App::plugin(PluginMetadata::NAME)?->version();

        return $this->stripeClient = (new StripeApiClientFactory())->create(
            $configuration,
            $version,
        );
    }
}
