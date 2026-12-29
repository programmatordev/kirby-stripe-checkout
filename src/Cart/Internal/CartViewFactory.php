<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart\Internal;

use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\CartError;
use ProgrammatorDev\StripeCheckout\Cart\CartErrorCode;
use ProgrammatorDev\StripeCheckout\Cart\CartItem;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResolver;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Exception\MoneyException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\ShippingException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;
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

    public function isCurrent(CartView $cartView): bool
    {
        // A login or language switch can change prices and labels without changing the saved Cart revision.
        return $cartView->userId === $this->kirby->user()?->id()
            && $cartView->languageCode === $this->kirby->languageCode();
    }

    public function create(CartSnapshot $cartSnapshot, ?CheckoutResolver $checkoutResolver = null): CartView
    {
        $userId = $this->kirby->user()?->id();
        $languageCode = $this->kirby->languageCode();
        $shippingQuote = null;
        $shippingCountryOptions = [];
        $errors = [];
        $cartItems = [];
        $checkoutLineItems = [];

        try {
            $checkoutResolver ??= $this->createCheckoutResolver();
            $currency = Currency::of($checkoutResolver->currency());
            $subtotal = Money::zero($currency);
        } catch (Throwable $error) {
            return new CartView(
                userId: $userId,
                languageCode: $languageCode,
                available: false,
                items: [],
                currency: null,
                subtotal: null,
                shippingQuote: null,
                shippingCountryOptions: [],
                errors: [$this->error($error)],
            );
        }

        foreach ($cartSnapshot->entries() as $cartEntry) {
            $itemErrors = [];

            try {
                $purchaseItem = $checkoutResolver->resolveCartPurchaseItem($cartEntry->request());
                $checkoutLineItem = $checkoutResolver->checkoutLineItem($purchaseItem);
                $checkoutLineItems[] = $checkoutLineItem;
            } catch (Throwable $error) {
                $purchaseItem = null;
                $checkoutLineItem = null;
                $cartError = $this->error($error, $cartEntry->id());
                $itemErrors[] = $cartError;
                $errors[] = $cartError;
            }

            $cartItems[] = new CartItem(
                id: $cartEntry->id(),
                request: $cartEntry->request(),
                product: $purchaseItem?->product,
                variant: $purchaseItem?->productVariant,
                lineItem: $checkoutLineItem,
                errors: $itemErrors,
            );
        }

        $checkoutContext = null;

        if ($cartSnapshot->entries() !== [] && $errors === []) {
            try {
                $checkoutContext = $checkoutResolver->checkoutContextFromLineItems(
                    $checkoutLineItems,
                    CheckoutSource::Cart,
                );
                $subtotal = $checkoutContext->subtotal();
            } catch (Throwable $error) {
                $errors[] = $this->error($error);
            }
        }

        // Shipping availability does not change the resolved merchandise subtotal.
        $resolvedSubtotal = $errors === [] ? $subtotal : null;

        if ($checkoutContext !== null) {
            if ($checkoutContext->shippableItems() !== []) {
                $shippingCountryOptions = $checkoutResolver->shippingCountryOptions();
            }

            try {
                $shippingQuote = $checkoutResolver->resolveShippingQuote(
                    $checkoutContext,
                    $checkoutResolver->shippingContext($cartSnapshot->shippingCountry()),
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

        // Keep readable lines, but never present their partial sum as the whole cart.
        return new CartView(
            userId: $userId,
            languageCode: $languageCode,
            available: true,
            items: $cartItems,
            currency: $currency,
            subtotal: $resolvedSubtotal,
            shippingQuote: $shippingQuote,
            shippingCountryOptions: $shippingCountryOptions,
            errors: $errors,
        );
    }

    public function error(Throwable $error, ?string $itemId = null): CartError
    {
        $code = match (true) {
            $error instanceof ConfigurationException => CartErrorCode::CONFIGURATION_INVALID,
            $error instanceof MoneyException => CartErrorCode::AMOUNT_INVALID,
            $error instanceof ProductException => match ($error->errorCode()) {
                ProductErrorCode::CURRENCY_MISSING => CartErrorCode::CONFIGURATION_INVALID,
                ProductErrorCode::STRIPE_PRICE_UNAVAILABLE,
                ProductErrorCode::RESOLVER_FAILED,
                ProductErrorCode::PURCHASE_HOOK_FAILED => CartErrorCode::PROVIDER_UNAVAILABLE,
                ProductErrorCode::REQUEST_INVALID => CartErrorCode::SELECTION_INVALID,
                default => CartErrorCode::PRODUCT_UNAVAILABLE,
            },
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
        return new CartError(
            code: $code,
            message: Catalogue::translate($code, $this->kirby),
            itemId: $itemId,
            field: $field,
        );
    }
}
