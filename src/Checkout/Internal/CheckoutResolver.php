<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingCountryOptions;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Internal\GuardedProductResolver;
use ProgrammatorDev\StripeCheckout\Product\Internal\TaxCodeValidator;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ShippingQuotePipeline;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\StripeShippingCountryRegistry;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceResolver;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;

/** @internal Resolves one operation's product, price and shipping facts without persistence. */
final class CheckoutResolver
{
    private ?ProductResolutionContext $context = null;

    private ?PurchaseItem $acceptedPurchaseItem = null;

    /** @var array<string, StripePrice>|null */
    private ?array $stripePrices;

    /**
     * These closures construct dependencies on demand:
     * shipping-only work needs no product context, and Kirby-priced lines need no Stripe Price resolver.
     * The product context is captured once per resolver operation, not per line.
     *
     * @param Closure(): ProductResolutionContext $productContextFactory
     * @param Closure(): PriceResolver $stripePriceResolverFactory
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Closure $productContextFactory,
        private readonly GuardedProductResolver $productResolver,
        private readonly Closure $stripePriceResolverFactory,
        private readonly TaxCodeValidator $taxCodeValidator,
        private readonly ShippingQuotePipeline $shippingQuotes,
        private readonly ShippingCountryOptions $shippingCountryOptions,
        private readonly bool $customShippingResolver,
        bool $reuseStripePrices = false,
    ) {
        // Only a Cart operation shares Price facts between selection validation and presentation.
        $this->stripePrices = $reuseStripePrices ? [] : null;
    }

    public function currency(): string
    {
        return $this->settings->currency()
            ?? throw new ConfigurationException(ConfigurationErrorCode::REQUIRED_MISSING, 'settings.currency');
    }

    public function resolveProduct(ProductRequest $request): Product
    {
        $context = $this->productContext();
        $product = $this->productResolver->resolve(
            $request,
            $context,
        );

        $this->taxCodeValidator->validate($product->taxCode(), $context);

        return $product;
    }

    /** Resolves untrusted cartless product input into the shared trusted context. */
    public function directCheckoutContext(mixed $items): CheckoutContext
    {
        return $this->directCheckoutContextFromRequests(ProductRequestData::parseList($items));
    }

    /** @param non-empty-list<ProductRequest> $requests Parsed at the owning input boundary. */
    public function directCheckoutContextFromRequests(array $requests): CheckoutContext
    {
        $products = (new ProductRequestNormalizer($this->resolveProduct(...)))
            ->normalizeDirectRequests($requests);
        $lineItems = [];

        foreach ($products as $product) {
            $lineItems[] = $this->checkoutLineItem(PurchaseItem::resolve($product, $this->productContext()));
        }

        return $this->checkoutContext($lineItems, CheckoutSource::Direct);
    }

    public function checkoutLineItem(PurchaseItem $purchaseItem): CheckoutLineItem
    {
        $stripePrice = $purchaseItem->price instanceof StripePriceReference
            ? $this->resolveStripePrice($purchaseItem->price)
            : null;

        return new CheckoutLineItem(
            product: $purchaseItem->product,
            stripePrice: $stripePrice,
            purchasePrice: $purchaseItem->price,
        );
    }

    public function acceptCartPurchase(Product $product): void
    {
        $purchaseItem = PurchaseItem::resolve($product, $this->productContext());

        if ($purchaseItem->price instanceof StripePriceReference) {
            $this->resolveStripePrice($purchaseItem->price);
        }

        // One mutation changes at most one selection. Its response reuses the accepted price.
        // A fresh resolver runs the hooks again when the customer submits Checkout.
        $this->acceptedPurchaseItem = $purchaseItem;
    }

    public function resolveCartPurchase(ProductRequest $request): PurchaseItem
    {
        $acceptedPurchaseItem = $this->acceptedPurchaseItem;

        if ($acceptedPurchaseItem !== null && $acceptedPurchaseItem->matches($request)) {
            return $acceptedPurchaseItem;
        }

        $product = $this->resolveProduct($request);

        // A stored Cart selection must never silently become another product.
        if (ProductRequestData::sameItem($request, $product->request()) === false) {
            throw new InvalidProductException(ProductErrorCode::RESOLVER_CHANGED_REQUEST);
        }

        return PurchaseItem::resolve($product, $this->productContext());
    }

    /**
     * Builds current-request facts and validates invariants shared by Cart and direct Checkout.
     *
     * @param list<CheckoutLineItem> $lineItems
     */
    public function checkoutContext(array $lineItems, CheckoutSource $checkoutSource): CheckoutContext
    {
        $productContext = $this->productContext();
        $user = $productContext->user();
        $userUuid = $user?->uuid()?->toString();

        // Cart previews can request a shipping quote before Checkout checks its configuration.
        if ($user !== null && $userUuid === null) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'content.uuid');
        }

        $context = new CheckoutContext(
            items: $lineItems,
            languageCode: $productContext->languageCode(),
            locale: $productContext->locale(),
            userUuid: $userUuid,
            checkoutSource: $checkoutSource,
            uiMode: $this->settings->uiMode(),
        );

        // Individually valid lines can still exceed provider-unit integer bounds when their subtotals are combined.
        (new StripeCurrencyRegistry())->fromMoney($context->subtotal());

        return $context;
    }

    /** Maps the optional direct-input country to the same trusted policy used by Cart Checkout. */
    public function directShippingContext(mixed $shippingCountry = null): ShippingContext
    {
        if (
            $shippingCountry !== null
            && (
                is_string($shippingCountry) === false
                || (new StripeShippingCountryRegistry())->supports($shippingCountry) === false
            )
        ) {
            throw new CheckoutInputException(ShippingErrorCode::COUNTRY_INVALID);
        }

        return $this->shippingContext($shippingCountry);
    }

    /** Applies the settings-owned tax policy to a trusted shipping country. */
    public function shippingContext(?string $shippingCountry): ShippingContext
    {
        $settings = $this->settings;
        $automaticTax = $settings->automaticTax();

        return new ShippingContext(
            shippingCountry: $shippingCountry,
            taxBehavior: $automaticTax
                ? $settings->shippingTaxBehavior()
                : TaxBehavior::StripeDefault,
            taxCode: $automaticTax
                ? $settings->shippingTaxCode()->taxCode()
                : null,
        );
    }

    public function resolveShippingQuote(
        CheckoutContext $checkout,
        ShippingContext $shipping,
    ): ?ShippingQuote {
        return $this->shippingQuotes->resolve(
            $checkout,
            $shipping,
        );
    }

    /** @return array<string, string> */
    public function shippingCountryOptions(): array
    {
        return $this->shippingCountryOptions->forCheckout(
            shippingZones: $this->settings->shippingZones(),
            customShippingResolver: $this->customShippingResolver,
        );
    }

    public function validateTaxCode(TaxCode $taxCode): void
    {
        // Inactive local classification must not require a current product context just to map an already frozen order into a Session request.
        if ($this->settings->automaticTax() === false || $this->settings->priceSource() !== PriceSource::Kirby) {
            return;
        }

        $this->taxCodeValidator->validate($taxCode, $this->productContext());
    }

    private function productContext(): ProductResolutionContext
    {
        return $this->context ??= ($this->productContextFactory)();
    }

    private function resolveStripePrice(StripePriceReference $reference): StripePrice
    {
        // The resolver keeps one currency and Stripe configuration for the operation, so the Price ID is sufficient as the key.
        $priceId = $reference->priceId();

        if (isset($this->stripePrices[$priceId])) {
            return $this->stripePrices[$priceId];
        }

        $stripePrice = ($this->stripePriceResolverFactory)()->resolve($reference, $this->currency());

        if ($this->stripePrices !== null) {
            $this->stripePrices[$priceId] = $stripePrice;
        }

        return $stripePrice;
    }
}
