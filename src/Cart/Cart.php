<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Cart;

use Brick\Money\Currency;
use Brick\Money\Money;
use Closure;
use DateTimeImmutable;
use Kirby\Cms\App;
use ProgrammatorDev\StripeCheckout\Cart\Exception\CartException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutationException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartView;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartViewFactory;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResolver;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CompletedCheckoutCartClearer;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\PurchaseItem;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingQuote;
use Throwable;

/**
 * Reads and changes the current browser's cart.
 * Successful mutations refresh this object's presentation; previously returned CartItems remain immutable.
 * Revision-bound mutations default to this view's revision.
 * HTTP callers must pass the revision submitted by the visitor, not one freshly read on the server.
 */
final class Cart
{
    private ?string $lastCheckedUserId;
    private CartSnapshot $cartSnapshot;
    private ?CartView $cartView = null;

    /** @internal */
    public function __construct(
        private readonly App $kirby,
        private readonly CompletedCheckoutCartClearer $completedCheckoutCartClearer,
        private readonly CartMutator $cartMutator,
        private readonly CartViewFactory $cartViewFactory,
    ) {
        $this->lastCheckedUserId = $this->kirby->user()?->id();
        $this->cartSnapshot = $this->completedCheckoutCartClearer->clearIfCheckoutCompleted(new DateTimeImmutable());
    }

    /** @internal Checkout captures the Cart identity and revision without resolving its items. */
    public function snapshot(): CartSnapshot
    {
        return $this->cartSnapshot;
    }

    /** @param array<string, string> $options */
    public function add(string $reference, int $quantity = 1, array $options = []): self
    {
        return $this->mutate(fn(ProductRequestNormalizer $productRequestNormalizer): CartSnapshot => $this->cartMutator->add(
            productRequest: ProductRequestData::parse([
                'reference' => $reference,
                'quantity' => $quantity,
                'selectedOptions' => $options,
            ]),
            productRequestNormalizer: $productRequestNormalizer,
        ));
    }

    public function update(string $itemId, int $quantity, ?string $revision = null): self
    {
        return $this->mutate(fn(ProductRequestNormalizer $productRequestNormalizer): CartSnapshot => $this->cartMutator->update(
            itemId: $itemId,
            quantity: $quantity,
            revision: $revision ?? $this->revision(),
            productRequestNormalizer: $productRequestNormalizer,
        ));
    }

    public function remove(string $itemId, ?string $revision = null): self
    {
        return $this->mutate(fn(): CartSnapshot => $this->cartMutator->remove($itemId, $revision ?? $this->revision()));
    }

    public function updateShippingCountry(?string $shippingCountry, ?string $revision = null): self
    {
        return $this->mutate(fn(): CartSnapshot => $this->cartMutator->updateShippingCountry(
            $shippingCountry,
            $revision ?? $this->revision(),
        ));
    }

    public function clear(?string $revision = null): self
    {
        return $this->mutate(fn(): CartSnapshot => $this->cartMutator->clear($revision ?? $this->revision()));
    }

    /** @return list<CartItem> */
    public function items(): array
    {
        return $this->cartView()->items;
    }

    public function item(string $id): ?CartItem
    {
        foreach ($this->items() as $item) {
            if ($item->id() === $id) {
                return $item;
            }
        }

        return null;
    }

    public function revision(): string
    {
        return $this->cartSnapshot->revision();
    }

    public function shippingCountry(): ?string
    {
        return $this->cartSnapshot->shippingCountry();
    }

    /** @return array<string, string> Supported code-to-name choices for this Cart. */
    public function shippingCountryOptions(): array
    {
        return $this->cartView()->shippingCountryOptions;
    }

    public function count(): int
    {
        return count($this->cartSnapshot->entries());
    }

    public function totalQuantity(): int
    {
        return $this->cartSnapshot->totalQuantity();
    }

    public function currency(): ?Currency
    {
        return $this->cartView()->currency;
    }

    public function subtotal(): ?Money
    {
        return $this->cartView()->subtotal;
    }

    /** Preview only; Checkout resolves shipping again before creating a Session. */
    public function shippingQuote(): ?ShippingQuote
    {
        return $this->cartView()->shippingQuote;
    }

    public function isEmpty(): bool
    {
        return $this->count() === 0;
    }

    /** An available Cart can still have individual item or shipping errors. */
    public function isAvailable(): bool
    {
        return $this->cartView()->available;
    }

    public function hasErrors(): bool
    {
        return $this->errors() !== [];
    }

    /** @return list<CartError> */
    public function errors(): array
    {
        return $this->cartView()->errors;
    }

    /** @param Closure(ProductRequestNormalizer): CartSnapshot $operation */
    private function mutate(Closure $operation): self
    {
        $checkoutResolver = null;
        // Removal and clearing must remain possible without a working catalogue.
        $getCheckoutResolver = function () use (&$checkoutResolver): CheckoutResolver {
            return $checkoutResolver ??= $this->cartViewFactory->createCheckoutResolver();
        };
        $productRequestNormalizer = new ProductRequestNormalizer(
            resolveProduct: static fn(string $reference): Product => $getCheckoutResolver()->resolveProduct($reference),
            acceptCartPurchaseItem: static function (PurchaseItem $purchaseItem) use ($getCheckoutResolver): void {
                $getCheckoutResolver()->acceptCartPurchaseItem($purchaseItem);
            },
        );

        try {
            $userId = $this->kirby->user()?->id();

            if ($userId !== $this->lastCheckedUserId) {
                // Clear completed items before an add can merge them.
                // A skipped clear can return another tab's Cart, so keep the displayed revision for conflict checks.
                $this->completedCheckoutCartClearer->clearIfCheckoutCompleted(new DateTimeImmutable(), $this->cartSnapshot);
                $this->lastCheckedUserId = $userId;
            }

            $this->applySnapshot($operation($productRequestNormalizer));

            // Pass this write's resolver so the updated line reuses its accepted price and validation.
            $this->cartView($checkoutResolver);
        } catch (Throwable $error) {
            $currentCartSnapshot = $error instanceof CartMutationException ? $error->current() : null;
            $cart = null;

            if ($currentCartSnapshot !== null) {
                // Use the snapshot from the locked write without retrying the rejected change.
                $this->applySnapshot($currentCartSnapshot);
                $cart = $this;
            }

            throw new CartException($this->cartViewFactory->error($error), $cart);
        }

        return $this;
    }

    private function applySnapshot(CartSnapshot $cartSnapshot): void
    {
        $this->cartSnapshot = $cartSnapshot;
        $this->cartView = null;
    }

    private function cartView(?CheckoutResolver $checkoutResolver = null): CartView
    {
        if ($this->cartView !== null && $this->cartViewFactory->isCurrent($this->cartView)) {
            return $this->cartView;
        }

        $this->cartView = null;
        $revision = $this->revision();
        $cartView = $this->cartViewFactory->create($this->cartSnapshot, $checkoutResolver);

        // A nested write can build a newer view, but a revision conflict refreshes only the snapshot.
        if ($this->revision() !== $revision) {
            return $this->cartView();
        }

        return $this->cartView ??= $cartView;
    }
}
