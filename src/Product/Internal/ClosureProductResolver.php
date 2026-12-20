<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Closure;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductResolutionContext;
use ProgrammatorDev\StripeCheckout\Product\ProductResolverInterface;

/**
 * Adapts the PHP configuration Closure to the public resolver contract.
 *
 * @internal
 */
final class ClosureProductResolver implements ProductResolverInterface
{
    /** @var Closure(string, ProductResolutionContext): Product */
    private readonly Closure $resolver;

    /** @param Closure(string, ProductResolutionContext): Product $resolver */
    public function __construct(Closure $resolver)
    {
        $this->resolver = $resolver;
    }

    public function resolve(
        string $reference,
        ProductResolutionContext $context,
    ): Product {
        return ($this->resolver)($reference, $context);
    }
}
