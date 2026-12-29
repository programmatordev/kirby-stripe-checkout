<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Closure;
use InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutLineItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingCountryOptions;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Product\Internal\GuardedProductResolver;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\Internal\ShippingQuotePipeline;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceResolver;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;

/** @internal Resolves one operation's product, price and shipping facts without persistence. */
final class CheckoutResolver
{
    private ?ProductResolutionContext $productResolutionContext = null;

    private ?PurchaseItem $acceptedPurchaseItem = null;

    /** @var array<string, StripePrice> */
    private array $stripePrices = [];

    /**
     * These closures construct dependencies on demand:
     * shipping-only work needs no product context, and Kirby-priced lines need no Stripe Price resolver.
     * The product context is captured once per resolver operation, not per line.
     *
     * @param Closure(): ProductResolutionContext $productResolutionContextFactory
     * @param Closure(): PriceResolver $stripePriceResolverFactory
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly Closure $productResolutionContextFactory,
        private readonly GuardedProductResolver $productResolver,
        private readonly Closure $stripePriceResolverFactory,
        private readonly ShippingQuotePipeline $shippingQuotePipeline,
        private readonly ShippingCountryOptions $shippingCountryOptions,
        private readonly bool $customShippingResolver,
    ) {}

    public function currency(): string
    {
        return $this->settings->checkoutSettings()->requireCurrency();
    }

    public function resolveProduct(string $reference): Product
    {
        return $this->productResolver->resolve($reference, $this->productContext());
    }

    public function directCheckoutContext(DirectSelection $selection): CheckoutContext
    {
        return $this->purchaseContext($selection->items, CheckoutSource::Direct);
    }

    /** @param list<ProductRequest> $requests */
    public function purchaseContext(array $requests, CheckoutSource $checkoutSource): CheckoutContext
    {
        if ($requests === []) {
            throw new CheckoutInputException(SelectionErrorCode::INVALID);
        }

        $products = [];
        $purchaseItems = [];
        $this->stripePrices = [];

        // Check every selection before invoking the first purchase hook.
        foreach ($requests as $productRequest) {
            $product = $products[$productRequest->reference()] ??= $this->resolveProduct($productRequest->reference());
            $purchaseItems[] = PurchaseItem::select($product, $productRequest, fromSavedCart: $checkoutSource === CheckoutSource::Cart);
        }

        $lineItems = [];

        foreach ($purchaseItems as $purchaseItem) {
            $lineItems[] = $this->checkoutLineItem($purchaseItem->applyHooks($this->productContext()));
        }

        return $this->checkoutContext($lineItems, $checkoutSource);
    }

    public function checkoutLineItem(PurchaseItem $purchaseItem): CheckoutLineItem
    {
        $stripePrice = $purchaseItem->price instanceof StripePriceReference
            ? $this->resolveStripePrice($purchaseItem->price)
            : null;

        return new CheckoutLineItem($purchaseItem, $stripePrice);
    }

    public function acceptCartPurchaseItem(PurchaseItem $purchaseItem): void
    {
        $purchaseItem = $purchaseItem->applyHooks($this->productContext());

        if ($purchaseItem->price instanceof StripePriceReference) {
            $this->resolveStripePrice($purchaseItem->price);
        }

        // One mutation changes at most one selection. Its response reuses the accepted price.
        // A fresh resolver runs the hooks again when the customer submits Checkout.
        $this->acceptedPurchaseItem = $purchaseItem;
    }

    public function resolveCartPurchaseItem(ProductRequest $productRequest): PurchaseItem
    {
        $acceptedPurchaseItem = $this->acceptedPurchaseItem;

        if ($acceptedPurchaseItem !== null && $acceptedPurchaseItem->matches($productRequest)) {
            return $acceptedPurchaseItem;
        }

        $product = $this->resolveProduct($productRequest->reference());

        return PurchaseItem::select($product, $productRequest, fromSavedCart: true)->applyHooks($this->productContext());
    }

    /**
     * Builds current-request facts and validates invariants shared by Cart and direct Checkout.
     *
     * @param list<CheckoutLineItem> $lineItems
     */
    public function checkoutContext(array $lineItems, CheckoutSource $checkoutSource): CheckoutContext
    {
        $productResolutionContext = $this->productContext();
        $user = $productResolutionContext->user();
        $userUuid = $user?->uuid()?->toString();

        // Cart previews can request a shipping quote before Checkout checks its configuration.
        if ($user !== null && $userUuid === null) {
            throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'content.uuid');
        }

        $checkoutContext = new CheckoutContext(
            items: $lineItems,
            languageCode: $productResolutionContext->languageCode(),
            locale: $productResolutionContext->locale(),
            userUuid: $userUuid,
            checkoutSource: $checkoutSource,
            uiMode: $this->settings->uiMode(),
        );

        // Individually valid lines can still exceed provider-unit integer bounds when their subtotals are combined.
        (new StripeCurrencyRegistry())->fromMoney($checkoutContext->subtotal());

        return $checkoutContext;
    }

    public function directShippingContext(?string $shippingCountry = null): ShippingContext
    {
        try {
            return $this->shippingContext($shippingCountry);
        } catch (InvalidArgumentException $error) {
            // Tax settings come from enums, so only the submitted country can fail ShippingContext validation here.
            throw new CheckoutInputException(ShippingErrorCode::COUNTRY_INVALID, previous: $error);
        }
    }

    /** Applies the same shipping tax policy to Cart and Direct Checkout. */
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
        CheckoutContext $checkoutContext,
        ShippingContext $shippingContext,
    ): ?ShippingQuote {
        return $this->shippingQuotePipeline->resolve(
            $checkoutContext,
            $shippingContext,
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

    private function productContext(): ProductResolutionContext
    {
        return $this->productResolutionContext ??= ($this->productResolutionContextFactory)();
    }

    private function resolveStripePrice(StripePriceReference $stripePriceReference): StripePrice
    {
        // The resolver keeps one currency and Stripe configuration for the operation, so the Price ID is sufficient as the key.
        $priceId = $stripePriceReference->priceId();

        return $this->stripePrices[$priceId] ??= ($this->stripePriceResolverFactory)()->resolve($stripePriceReference, $this->currency());
    }
}
