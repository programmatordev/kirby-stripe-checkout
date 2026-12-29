<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Cart;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartEntry;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutationException;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\PurchaseItem;
use ProgrammatorDev\StripeCheckout\Product\Exception\ProductUnavailableException;
use ProgrammatorDev\StripeCheckout\Product\Product;
use ProgrammatorDev\StripeCheckout\Product\ProductOption;
use ProgrammatorDev\StripeCheckout\Product\ProductOptions;
use ProgrammatorDev\StripeCheckout\Product\ProductOptionValue;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\Product\ProductVariant;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingErrorCode;
use ProgrammatorDev\StripeCheckout\Test\Support\Cart\InMemoryCartStore;
use ProgrammatorDev\StripeCheckout\Test\Support\ProductFixture;

final class CartMutatorTest extends TestCase
{
    private InMemoryCartStore $cartStore;
    private CartMutator $cartMutator;
    private ProductRequestNormalizer $productRequestNormalizer;
    private bool $available = true;
    private ?int $maximum = null;
    private int $resolutions = 0;
    private int $nextId = 0;
    private int $nextRevision = 0;

    protected function setUp(): void
    {
        $this->cartStore = new InMemoryCartStore(new CartSnapshot('cart-id', 'revision-0', [], 100, 100));
        $this->productRequestNormalizer = new ProductRequestNormalizer(
            resolveProduct: function (string $reference): Product {
                $this->resolutions++;

                if ($this->available === false) {
                    throw new ProductUnavailableException();
                }

                $price = new StripePriceReference('price_fixture');
                $reference = $reference === 'shirt' ? 'page://shirt' : $reference;
                $productOptions = match ($reference) {
                    'page://shirt' => ProductFixture::singleVariant([
                        new SelectedOption('size', 'Size', 'large', 'Large'),
                        new SelectedOption('colour', 'Colour', 'blue', 'Blue'),
                    ], $price, false, 'large-blue'),
                    'sized-shirt' => new ProductOptions([
                        new ProductOption('size', 'Size', [
                            new ProductOptionValue('small', 'Small'),
                            new ProductOptionValue('large', 'Large'),
                        ]),
                    ], [
                        new ProductVariant('small', ['size' => 'small'], true, $price, false),
                        new ProductVariant('large', ['size' => 'large'], true, $price, false),
                    ]),
                    default => new ProductOptions([], []),
                };

                return new Product($reference, 'Product', false, $price, $productOptions);
            },
            acceptCartPurchaseItem: function (PurchaseItem $purchaseItem): void {
                if ($this->maximum !== null && $purchaseItem->productRequest->quantity() > $this->maximum) {
                    throw new ProductUnavailableException();
                }
            },
        );
        $this->cartMutator = $this->cartMutator();
    }

    private function cartMutator(): CartMutator
    {
        return new CartMutator(
            $this->cartStore,
            fn(): string => 'item-' . ++$this->nextId,
            fn(): string => 'revision-' . ++$this->nextRevision,
            static fn(): int => 200,
        );
    }

    public function testEquivalentLocatorsAndOptionOrderMergeWithoutChangingIdentityOrPosition(): void
    {
        $empty = $this->cartStore->read();
        $first = $this->cartMutator->add(new ProductRequest('shirt', 2, ['size' => 'large', 'colour' => 'blue']), $this->productRequestNormalizer);
        $this->cartMutator->add(new ProductRequest('other'), $this->productRequestNormalizer);
        $merged = $this->cartMutator->add(new ProductRequest('page://shirt', 3, ['colour' => 'blue', 'size' => 'large']), $this->productRequestNormalizer);

        $this->assertSame([], $empty->entries());
        $this->assertSame(2, $first->entries()[0]->request()->quantity());
        $this->assertCount(2, $merged->entries());
        $this->assertSame($first->entries()[0]->id(), $merged->entries()[0]->id());
        $this->assertSame('page://shirt', $merged->entries()[0]->request()->reference());
        $this->assertSame(5, $merged->entries()[0]->request()->quantity());
        $this->assertSame('other', $merged->entries()[1]->request()->reference());
        $this->assertSame($empty->id(), $merged->id());
        $this->assertSame(100, $merged->createdAt());
        $this->assertSame(200, $merged->updatedAt());
        $this->assertNotSame($first->revision(), $merged->revision());
    }

    public function testDifferentOptionsRemainSeparateAndReaddingCreatesANewLastItem(): void
    {
        $first = $this->cartMutator->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'small']), $this->productRequestNormalizer);
        $second = $this->cartMutator->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'large']), $this->productRequestNormalizer);
        $removed = $this->cartMutator->remove($first->entries()[0]->id(), $second->revision());
        $readded = $this->cartMutator->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'small']), $this->productRequestNormalizer);

        $this->assertCount(1, $removed->entries());
        $this->assertSame(['size' => 'large'], $readded->entries()[0]->request()->selectedOptions());
        $this->assertNotSame($first->entries()[0]->id(), $readded->entries()[1]->id());
    }

    public function testSemanticNoOpsPreserveTheEntireSnapshot(): void
    {
        $empty = $this->cartStore->read();
        $this->assertSame($empty, $this->cartMutator->clear($empty->revision()));
        $added = $this->cartMutator->add(new ProductRequest('simple', 2), $this->productRequestNormalizer);
        $this->assertSame($added, $this->cartMutator->update($added->entries()[0]->id(), 2, $added->revision(), $this->productRequestNormalizer));
        $updated = $this->cartMutator->update($added->entries()[0]->id(), 4, $added->revision(), $this->productRequestNormalizer);
        $this->assertSame(4, $updated->entries()[0]->request()->quantity());
        $this->assertNotSame($added->revision(), $updated->revision());
    }

    public function testShippingCountryChangesPreserveEntriesAndAreRevisionSafe(): void
    {
        $added = $this->cartMutator->add(new ProductRequest('simple'), $this->productRequestNormalizer);
        $portugal = $this->cartMutator->updateShippingCountry('PT', $added->revision());

        $this->assertSame('PT', $portugal->shippingCountry());
        $this->assertSame($added->entries(), $portugal->entries());
        $this->assertNotSame($added->revision(), $portugal->revision());
        $this->assertSame($portugal, $this->cartMutator->updateShippingCountry('PT', $portugal->revision()));

        foreach (['pt', 'PT ', '', 'XX'] as $country) {
            try {
                $this->cartMutator->updateShippingCountry($country, $portugal->revision());
                $this->fail('Expected an invalid shipping-country rejection.');
            } catch (CheckoutInputException $error) {
                $this->assertSame(ShippingErrorCode::COUNTRY_INVALID, $error->errorCode());
            }

            $this->assertSame($portugal, $this->cartStore->read());
        }

        $cleared = $this->cartMutator->updateShippingCountry(null, $portugal->revision());
        $this->assertNull($cleared->shippingCountry());
        $this->assertSame($portugal->entries(), $cleared->entries());
        $this->assertNotSame($portugal->revision(), $cleared->revision());
        $this->assertSame($cleared, $this->cartMutator->updateShippingCountry(null, $cleared->revision()));
    }

    #[DataProvider('revisionOperations')]
    public function testStaleAndMissingRevisionsCannotMutateOrResolve(string $operation): void
    {
        $added = $this->cartMutator->add(new ProductRequest('simple'), $this->productRequestNormalizer);
        $itemId = $added->entries()[0]->id();
        $calls = $this->resolutions;

        foreach (['revision-0', ''] as $revision) {
            try {
                match ($operation) {
                    'update' => $this->cartMutator->update($itemId, 2, $revision, $this->productRequestNormalizer),
                    'remove' => $this->cartMutator->remove($itemId, $revision),
                    'shippingCountry' => $this->cartMutator->updateShippingCountry('PT', $revision),
                    default => $this->cartMutator->clear($revision),
                };
                $this->fail('Expected a revision rejection.');
            } catch (CartMutationException $error) {
                $this->assertSame('cart.revision_conflict', $error->errorCode());
                $this->assertSame($added, $error->current());
            } catch (CheckoutInputException $error) {
                $this->assertSame('selection.invalid', $error->errorCode());
            }

            $this->assertSame($added, $this->cartStore->read());
            $this->assertSame($calls, $this->resolutions);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function revisionOperations(): iterable
    {
        foreach (['update', 'remove', 'shippingCountry', 'clear'] as $operation) {
            yield $operation => [$operation];
        }
    }

    public function testAnOlderMutatorAddsAgainstTheLatestStoreState(): void
    {
        $other = $this->cartMutator();
        $first = $this->cartMutator->add(new ProductRequest('simple', 2), $this->productRequestNormalizer);
        $added = $other->add(new ProductRequest('simple', 3), $this->productRequestNormalizer);

        $this->assertCount(1, $added->entries());
        $this->assertSame(5, $added->entries()[0]->request()->quantity());
        $this->assertNotSame($first->revision(), $added->revision());
    }

    public function testMergedQuantityIsValidatedByTheResolverBeforeCommit(): void
    {
        $this->maximum = 5;
        $added = $this->cartMutator->add(new ProductRequest('simple', 3), $this->productRequestNormalizer);
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->add(new ProductRequest('simple', 3), $this->productRequestNormalizer),
            ProductUnavailableException::class,
        );
        $this->assertSame($added, $this->cartStore->read());
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->update($added->entries()[0]->id(), 6, $added->revision(), $this->productRequestNormalizer),
            ProductUnavailableException::class,
        );
    }

    public function testRemovalAndClearRecoverDuringAResolverOutage(): void
    {
        $this->cartMutator->add(new ProductRequest('simple'), $this->productRequestNormalizer);
        $added = $this->cartMutator->add(new ProductRequest('other'), $this->productRequestNormalizer);
        $calls = $this->resolutions;
        $this->available = false;
        $removed = $this->cartMutator->remove($added->entries()[0]->id(), $added->revision());
        $cleared = $this->cartMutator->clear($removed->revision());

        $this->assertSame([], $cleared->entries());
        $this->assertSame($added->id(), $cleared->id());
        $this->assertSame($calls, $this->resolutions);
    }

    public function testFailedAddsUpdatesAndUnknownItemsLeaveStateUnchanged(): void
    {
        $added = $this->cartMutator->add(new ProductRequest('simple'), $this->productRequestNormalizer);
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->update($added->entries()[0]->id(), 0, $added->revision(), $this->productRequestNormalizer),
            CheckoutInputException::class,
        );

        foreach (['remove', 'update'] as $operation) {
            try {
                $operation === 'remove'
                    ? $this->cartMutator->remove('unknown', $added->revision())
                    : $this->cartMutator->update('unknown', 1, $added->revision(), $this->productRequestNormalizer);
                $this->fail('Expected a missing item.');
            } catch (CartMutationException $error) {
                $this->assertSame('cart.item_not_found', $error->errorCode());
                $this->assertNull($error->current());
            }
        }

        $this->available = false;
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->add(new ProductRequest('other'), $this->productRequestNormalizer),
            ProductUnavailableException::class,
        );
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->update($added->entries()[0]->id(), 2, $added->revision(), $this->productRequestNormalizer),
            ProductUnavailableException::class,
        );
    }

    public function testHundredEntryLimitStillAllowsMergingAnExistingEntry(): void
    {
        for ($index = 0; $index < 100; $index++) {
            $this->cartMutator->add(new ProductRequest('product-' . $index), $this->productRequestNormalizer);
        }

        $merged = $this->cartMutator->add(new ProductRequest('product-0'), $this->productRequestNormalizer);
        $this->assertCount(100, $merged->entries());
        $this->assertSame(2, $merged->entries()[0]->request()->quantity());
        $this->assertRejectedWithoutWrite(
            fn() => $this->cartMutator->add(new ProductRequest('product-101'), $this->productRequestNormalizer),
            CheckoutInputException::class,
        );
    }

    public function testQuantitiesHaveNoBusinessCapButMergesAndTotalsCannotOverflow(): void
    {
        $added = $this->cartMutator->add(new ProductRequest('simple', PHP_INT_MAX), $this->productRequestNormalizer);
        $this->assertSame(PHP_INT_MAX, $added->entries()[0]->request()->quantity());

        foreach (['simple', 'other'] as $reference) {
            $this->assertRejectedWithoutWrite(
                fn() => $this->cartMutator->add(new ProductRequest($reference), $this->productRequestNormalizer),
                CheckoutInputException::class,
            );
        }
    }

    public function testCartAndDirectSelectionsProduceTheSameCanonicalCollection(): void
    {
        $productRequests = [
            new ProductRequest('page://shirt', 2, ['size' => 'large', 'colour' => 'blue']),
            new ProductRequest('other'),
            new ProductRequest('page://shirt', 3, ['colour' => 'blue', 'size' => 'large']),
        ];

        foreach ($productRequests as $productRequest) {
            $this->cartMutator->add($productRequest, $this->productRequestNormalizer);
        }

        $directSelection = new DirectSelection($productRequests);

        $this->assertEquals(
            $directSelection->items,
            array_map(static fn(CartEntry $cartEntry): ProductRequest => $cartEntry->request(), $this->cartStore->read()->entries()),
        );
    }

    /**
     * @param Closure(): mixed $operation
     * @param class-string<\Throwable> $exception
     */
    private function assertRejectedWithoutWrite(Closure $operation, string $exception): void
    {
        $before = $this->cartStore->read();

        try {
            $operation();
            $this->fail('Expected mutation rejection.');
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
        }

        $this->assertSame($before, $this->cartStore->read());
    }
}
