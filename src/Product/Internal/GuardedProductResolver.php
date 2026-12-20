<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductException;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductErrorCode;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductResolverInterface;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;
use Throwable;

/**
 * Enforces the invariants shared by built-in and custom product resolvers.
 *
 * @internal
 */
final class GuardedProductResolver implements ProductResolverInterface
{
    /** @param Closure(StripePriceReference): StripePrice $stripePriceResolver */
    public function __construct(
        private readonly ProductResolverInterface $resolver,
        private readonly Closure $stripePriceResolver,
        private readonly ?TaxCodeValidator $taxCodeValidator,
    ) {}

    public function resolve(
        string $reference,
        ProductResolutionContext $context,
    ): Product {
        try {
            $product = $this->resolver->resolve($reference, $context);
        } catch (ProductException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new InvalidProductException(ProductErrorCode::RESOLVER_FAILED, $error);
        }

        $product->validatePriceSource($context);

        foreach ($product->variants() as $variant) {
            $variant->validatePriceSource($context);
        }

        // A stale Tax Code on another variant must not block reading or buying the selected one.
        return match (true) {
            $context->priceSource() === PriceSource::Stripe => $product->withStripePriceResolver($this->stripePriceResolver),
            $this->taxCodeValidator !== null => $product->withTaxCodeValidator($this->taxCodeValidator),
            default => $product,
        };
    }
}
