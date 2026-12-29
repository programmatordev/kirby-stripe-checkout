<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Shipping\Internal;

use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutContext;
use ProgrammatorDev\StripeCheckout\Shipping\Exception\InvalidShippingQuoteException;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingContext;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuoteStatus;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingResolverInterface;
use Throwable;

/** Resolves, customizes, and validates one effective quote for a Checkout. */
final readonly class ShippingQuotePipeline
{
    public const FILTER = 'programmatordev.stripe-checkout.shipping.quote';

    public function __construct(
        private App $kirby,
        private ShippingResolverInterface $shippingResolver,
    ) {}

    public function resolve(
        CheckoutContext $checkoutContext,
        ShippingContext $shippingContext,
    ): ?ShippingQuote {
        if ($checkoutContext->shippableItems() === []) {
            return null;
        }

        try {
            $shippingQuote = $this->shippingResolver->resolve($checkoutContext, $shippingContext);
        } catch (Throwable $error) {
            // Expected customer-facing failures are explicit unavailable quotes;
            // thrown resolver details must never cross this boundary.
            throw new InvalidShippingQuoteException(ShippingErrorCode::RESOLVER_FAILED, $error);
        }

        $this->validate($shippingQuote, $checkoutContext);

        try {
            $shippingQuote = $this->kirby->apply(self::FILTER, [
                'quote' => $shippingQuote,
                'checkout' => $checkoutContext,
                'shipping' => $shippingContext,
            ], 'quote');
        } catch (Throwable $error) {
            throw new InvalidShippingQuoteException(
                ShippingErrorCode::FILTER_FAILED,
                previous: $error,
            );
        }

        if ($shippingQuote instanceof ShippingQuote === false) {
            throw new InvalidShippingQuoteException(ShippingErrorCode::FILTER_INVALID);
        }

        $this->validate($shippingQuote, $checkoutContext);

        return $shippingQuote;
    }

    private function validate(ShippingQuote $shippingQuote, CheckoutContext $checkoutContext): void
    {
        if ($shippingQuote->status() !== ShippingQuoteStatus::Available) {
            return;
        }

        $currency = $checkoutContext->currency()->getCurrencyCode();

        foreach ($shippingQuote->options() as $shippingOption) {
            if ($shippingOption->amount()->getCurrency()->getCurrencyCode() !== $currency) {
                throw new InvalidShippingQuoteException(ShippingErrorCode::CURRENCY_MISMATCH);
            }
        }
    }
}
