<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Cart\CartError;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Cart\CartItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Kirby\ShippingCountryOptions;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\ShippingException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;
use ProgrammatorDev\StripeCheckout\Tax\TaxErrorCode;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
use ProgrammatorDev\StripeCheckout\Translation\LocaleResolver;
use Throwable;

/** @internal Resolves presentation afresh without making it stored cart authority. */
final class CartViewFactory
{
    /**
     * The closure creates a fresh resolver when the Cart operation has no resolver yet.
     * Keeping one resolver here would retain user, language and Price facts across operations.
     *
     * @param Closure(): CheckoutResolver $checkoutResolverFactory
     */
    public function __construct(
        private readonly App $kirby,
        private readonly Closure $checkoutResolverFactory,
    ) {}

    public function createCheckoutResolver(): CheckoutResolver
    {
        return ($this->checkoutResolverFactory)();
    }

    public function create(CartSnapshot $snapshot, CartMutator $mutator, bool $resolve = true, ?CheckoutResolver $checkoutResolver = null): Cart
    {
        if ($resolve === false) {
            return new Cart(
                snapshot: $snapshot,
                items: [],
                currency: null,
                subtotal: null,
                shippingQuote: null,
                shippingCountryOptions: [],
                errors: [],
                mutator: $mutator,
                views: $this,
                presentationResolved: false,
            );
        }

        $currency = null;
        $subtotal = null;
        $shippingQuote = null;
        $shippingCountryOptions = [];
        $errors = [];
        $items = [];
        $checkoutItems = [];

        try {
            $checkoutResolver ??= $this->createCheckoutResolver();
            $currency = Currency::of($checkoutResolver->currency());
            $subtotal = Money::zero($currency);
        } catch (Throwable $error) {
            $errors[] = $this->error($error);
        }

        foreach ($snapshot->entries() as $entry) {
            $product = null;
            $itemPrice = null;
            $itemSubtotal = null;
            $itemErrors = [];

            try {
                $checkoutResolver ??= $this->createCheckoutResolver();
                $product = $checkoutResolver->resolveProduct($entry->request());

                // A saved selection may become unavailable, never a different product.
                if (ProductRequestData::sameItem($entry->request(), $product->request()) === false) {
                    throw new InvalidProductException(ProductErrorCode::RESOLVER_CHANGED_REQUEST);
                }

                $checkoutItem = $checkoutResolver->checkoutLineItem($product);
                $itemPrice = $checkoutItem->price();
                $itemSubtotal = $checkoutItem->subtotal();
                $checkoutItems[] = $checkoutItem;
            } catch (Throwable $error) {
                $product = null;
                $itemPrice = null;
                $itemSubtotal = null;
                $itemErrors[] = $this->error($error, $entry->id());
            }

            $items[] = new CartItem($entry->id(), $entry->request(), $product, $itemPrice, $itemSubtotal, $itemErrors);
            array_push($errors, ...$itemErrors);
        }

        $checkoutContext = null;

        if ($snapshot->entries() !== [] && $errors === [] && $checkoutResolver !== null) {
            try {
                $checkoutContext = $checkoutResolver->checkoutContext(
                    $checkoutItems,
                    CheckoutSource::Cart,
                );
                $subtotal = $checkoutContext->subtotal();
            } catch (Throwable $error) {
                $errors[] = $this->error($error);
            }
        }

        // Shipping availability does not change the resolved merchandise subtotal.
        $resolvedSubtotal = $errors === [] ? $subtotal : null;

        if ($snapshot->entries() !== []) {
            if ($checkoutContext === null) {
                // Without one complete valid Checkout context, neither the need for shipping nor its available options can be trusted.
                $shippingQuote = ShippingQuote::unavailable();
            } else {
                if ($checkoutContext->shippableItems() !== []) {
                    $shippingCountryOptions = (new ShippingCountryOptions())->forCodes(
                        $checkoutResolver->shippingCountryCodes(),
                    );
                }

                try {
                    $shippingQuote = $checkoutResolver->resolveShippingQuote(
                        $checkoutContext,
                        $checkoutResolver->shippingContext($snapshot->shippingCountry()),
                    );

                    if ($shippingQuote?->status() === ShippingQuoteStatus::Unavailable) {
                        $errors[] = $this->translatedError(ShippingErrorCode::UNAVAILABLE);
                    }
                } catch (Throwable $error) {
                    $shippingQuote = ShippingQuote::unavailable(
                        $error instanceof ShippingException
                            ? $error->errorCode()
                            : ShippingErrorCode::UNAVAILABLE,
                    );
                    $errors[] = $this->translatedError(ShippingErrorCode::UNAVAILABLE);
                }
            }
        }

        // Keep readable lines, but never present their partial sum as the whole cart.
        return new Cart(
            snapshot: $snapshot,
            items: $items,
            currency: $currency,
            subtotal: $resolvedSubtotal,
            shippingQuote: $shippingQuote,
            shippingCountryOptions: $shippingCountryOptions,
            errors: $errors,
            mutator: $mutator,
            views: $this,
        );
    }

    public function error(Throwable $error, ?string $itemId = null): CartError
    {
        $code = match (true) {
            $error instanceof ConfigurationException => CartErrorCode::CONFIGURATION_INVALID,
            $error instanceof MoneyException => CartErrorCode::AMOUNT_INVALID,
            $error instanceof ProductException && in_array($error->errorCode(), [ProductErrorCode::STRIPE_PRICE_UNAVAILABLE, TaxErrorCode::CATALOGUE_UNAVAILABLE], true) => CartErrorCode::PROVIDER_UNAVAILABLE,
            $error instanceof ProductException && $error->errorCode() === ProductErrorCode::REQUEST_INVALID => CartErrorCode::SELECTION_INVALID,
            $error instanceof ProductException => CartErrorCode::PRODUCT_UNAVAILABLE,
            $error instanceof CheckoutInputException => match ($error->errorCode()) {
                SelectionErrorCode::QUANTITY_INVALID => CartErrorCode::QUANTITY_INVALID,
                SelectionErrorCode::LINE_LIMIT_EXCEEDED => CartErrorCode::LINE_LIMIT_EXCEEDED,
                ShippingErrorCode::COUNTRY_INVALID => ShippingErrorCode::COUNTRY_INVALID,
                default => CartErrorCode::SELECTION_INVALID,
            },
            $error instanceof CartMutationException && $error->errorCode() === CartErrorCode::REVISION_CONFLICT => CartErrorCode::REVISION_CONFLICT,
            $error instanceof CartMutationException && $error->errorCode() === CartErrorCode::ITEM_NOT_FOUND => CartErrorCode::ITEM_NOT_FOUND,
            default => CartErrorCode::UNAVAILABLE,
        };

        return $this->translatedError($code, itemId: $itemId);
    }

    /** Only call with plugin-owned codes, never raw exception/provider messages. */
    public function translatedError(string $code, ?string $field = null, ?string $itemId = null): CartError
    {
        // Only plugin-owned codes cross this edge.
        // Even a custom resolver's exception code/message can contain arbitrary, sensitive provider data.
        $key = Catalogue::PREFIX . $code;
        $locale = 'en';

        try {
            $locale = (new LocaleResolver($this->kirby))->resolve();
        } catch (Throwable) {
        }

        $language = $this->kirby->language()?->code();
        $message = null;

        foreach (array_unique(array_filter([$language, $locale, explode('_', $locale)[0], 'en'])) as $candidate) {
            $message = $this->kirby->translation($candidate)->get($key);

            if ($message !== null) {
                break;
            }
        }

        return new CartError($code, $message ?? Catalogue::bundled()['en'][$key], $itemId, $field);
    }
}
