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
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestData;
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
    private InMemoryCartStore $store;
    private CartMutator $cart;
    private ProductRequestNormalizer $requestNormalizer;
    private bool $available = true;
    private ?int $maximum = null;
    private int $resolutions = 0;
    private int $nextId = 0;
    private int $nextRevision = 0;

    protected function setUp(): void
    {
        $this->store = new InMemoryCartStore(new CartSnapshot('cart-id', 'revision-0', [], 100, 100));
        $this->requestNormalizer = new ProductRequestNormalizer(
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
            acceptCartPurchase: function (PurchaseItem $purchaseItem): void {
                if ($this->maximum !== null && $purchaseItem->request->quantity() > $this->maximum) {
                    throw new ProductUnavailableException();
                }
            },
        );
        $this->cart = $this->mutator();
    }

    private function mutator(): CartMutator
    {
        return new CartMutator(
            $this->store,
            fn(): string => 'item-' . ++$this->nextId,
            fn(): string => 'revision-' . ++$this->nextRevision,
            static fn(): int => 200,
        );
    }

    public function testEquivalentLocatorsAndOptionOrderMergeWithoutChangingIdentityOrPosition(): void
    {
        $empty = $this->store->read();
        $first = $this->cart->add(new ProductRequest('shirt', 2, ['size' => 'large', 'colour' => 'blue']), $this->requestNormalizer);
        $this->cart->add(new ProductRequest('other'), $this->requestNormalizer);
        $merged = $this->cart->add(new ProductRequest('page://shirt', 3, ['colour' => 'blue', 'size' => 'large']), $this->requestNormalizer);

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
        $first = $this->cart->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'small']), $this->requestNormalizer);
        $second = $this->cart->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'large']), $this->requestNormalizer);
        $removed = $this->cart->remove($first->entries()[0]->id(), $second->revision());
        $readded = $this->cart->add(new ProductRequest('sized-shirt', selectedOptions: ['size' => 'small']), $this->requestNormalizer);

        $this->assertCount(1, $removed->entries());
        $this->assertSame(['size' => 'large'], $readded->entries()[0]->request()->selectedOptions());
        $this->assertNotSame($first->entries()[0]->id(), $readded->entries()[1]->id());
    }

    public function testSemanticNoOpsPreserveTheEntireSnapshot(): void
    {
        $empty = $this->store->read();
        $this->assertSame($empty, $this->cart->clear($empty->revision()));
        $added = $this->cart->add(new ProductRequest('simple', 2), $this->requestNormalizer);
        $this->assertSame($added, $this->cart->update($added->entries()[0]->id(), 2, $added->revision(), $this->requestNormalizer));
        $updated = $this->cart->update($added->entries()[0]->id(), 4, $added->revision(), $this->requestNormalizer);
        $this->assertSame(4, $updated->entries()[0]->request()->quantity());
        $this->assertNotSame($added->revision(), $updated->revision());
    }

    public function testShippingCountryChangesPreserveEntriesAndAreRevisionSafe(): void
    {
        $added = $this->cart->add(new ProductRequest('simple'), $this->requestNormalizer);
        $portugal = $this->cart->updateShippingCountry('PT', $added->revision());

        $this->assertSame('PT', $portugal->shippingCountry());
        $this->assertSame($added->entries(), $portugal->entries());
        $this->assertNotSame($added->revision(), $portugal->revision());
        $this->assertSame($portugal, $this->cart->updateShippingCountry('PT', $portugal->revision()));

        foreach (['pt', 'PT ', '', 'XX'] as $country) {
            try {
                $this->cart->updateShippingCountry($country, $portugal->revision());
                $this->fail('Expected an invalid shipping-country rejection.');
            } catch (CheckoutInputException $error) {
                $this->assertSame(ShippingErrorCode::COUNTRY_INVALID, $error->errorCode());
            }

            $this->assertSame($portugal, $this->store->read());
        }

        $cleared = $this->cart->updateShippingCountry(null, $portugal->revision());
        $this->assertNull($cleared->shippingCountry());
        $this->assertSame($portugal->entries(), $cleared->entries());
        $this->assertNotSame($portugal->revision(), $cleared->revision());
        $this->assertSame($cleared, $this->cart->updateShippingCountry(null, $cleared->revision()));
    }

    #[DataProvider('revisionOperations')]
    public function testStaleAndMissingRevisionsCannotMutateOrResolve(string $operation): void
    {
        $added = $this->cart->add(new ProductRequest('simple'), $this->requestNormalizer);
        $id = $added->entries()[0]->id();
        $calls = $this->resolutions;

        foreach (['revision-0', ''] as $revision) {
            try {
                match ($operation) {
                    'update' => $this->cart->update($id, 2, $revision, $this->requestNormalizer),
                    'remove' => $this->cart->remove($id, $revision),
                    'shippingCountry' => $this->cart->updateShippingCountry('PT', $revision),
                    default => $this->cart->clear($revision),
                };
                $this->fail('Expected a revision rejection.');
            } catch (CartMutationException $error) {
                $this->assertSame('cart.revision_conflict', $error->errorCode());
                $this->assertSame($added, $error->current());
            } catch (CheckoutInputException $error) {
                $this->assertSame('selection.invalid', $error->errorCode());
            }

            $this->assertSame($added, $this->store->read());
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
        $other = $this->mutator();
        $first = $this->cart->add(new ProductRequest('simple', 2), $this->requestNormalizer);
        $added = $other->add(new ProductRequest('simple', 3), $this->requestNormalizer);

        $this->assertCount(1, $added->entries());
        $this->assertSame(5, $added->entries()[0]->request()->quantity());
        $this->assertNotSame($first->revision(), $added->revision());
    }

    public function testMergedQuantityIsValidatedByTheResolverBeforeCommit(): void
    {
        $this->maximum = 5;
        $added = $this->cart->add(new ProductRequest('simple', 3), $this->requestNormalizer);
        $this->assertRejectedWithoutWrite(fn() => $this->cart->add(new ProductRequest('simple', 3), $this->requestNormalizer), ProductUnavailableException::class);
        $this->assertSame($added, $this->store->read());
        $this->assertRejectedWithoutWrite(fn() => $this->cart->update($added->entries()[0]->id(), 6, $added->revision(), $this->requestNormalizer), ProductUnavailableException::class);
    }

    public function testRemovalAndClearRecoverDuringAResolverOutage(): void
    {
        $this->cart->add(new ProductRequest('simple'), $this->requestNormalizer);
        $added = $this->cart->add(new ProductRequest('other'), $this->requestNormalizer);
        $calls = $this->resolutions;
        $this->available = false;
        $removed = $this->cart->remove($added->entries()[0]->id(), $added->revision());
        $cleared = $this->cart->clear($removed->revision());

        $this->assertSame([], $cleared->entries());
        $this->assertSame($added->id(), $cleared->id());
        $this->assertSame($calls, $this->resolutions);
    }

    public function testFailedAddsUpdatesAndUnknownItemsLeaveStateUnchanged(): void
    {
        $added = $this->cart->add(new ProductRequest('simple'), $this->requestNormalizer);
        $this->assertRejectedWithoutWrite(fn() => $this->cart->update($added->entries()[0]->id(), 0, $added->revision(), $this->requestNormalizer), CheckoutInputException::class);

        foreach (['remove', 'update'] as $operation) {
            try {
                $operation === 'remove'
                    ? $this->cart->remove('unknown', $added->revision())
                    : $this->cart->update('unknown', 1, $added->revision(), $this->requestNormalizer);
                $this->fail('Expected a missing item.');
            } catch (CartMutationException $error) {
                $this->assertSame('cart.item_not_found', $error->errorCode());
                $this->assertNull($error->current());
            }
        }

        $this->available = false;
        $this->assertRejectedWithoutWrite(fn() => $this->cart->add(new ProductRequest('other'), $this->requestNormalizer), ProductUnavailableException::class);
        $this->assertRejectedWithoutWrite(fn() => $this->cart->update($added->entries()[0]->id(), 2, $added->revision(), $this->requestNormalizer), ProductUnavailableException::class);
    }

    public function testHundredEntryLimitStillAllowsMergingAnExistingEntry(): void
    {
        for ($index = 0; $index < 100; $index++) {
            $this->cart->add(new ProductRequest('product-' . $index), $this->requestNormalizer);
        }

        $merged = $this->cart->add(new ProductRequest('product-0'), $this->requestNormalizer);
        $this->assertCount(100, $merged->entries());
        $this->assertSame(2, $merged->entries()[0]->request()->quantity());
        $this->assertRejectedWithoutWrite(fn() => $this->cart->add(new ProductRequest('product-101'), $this->requestNormalizer), CheckoutInputException::class);
    }

    public function testQuantitiesHaveNoBusinessCapButMergesAndTotalsCannotOverflow(): void
    {
        $added = $this->cart->add(new ProductRequest('simple', PHP_INT_MAX), $this->requestNormalizer);
        $this->assertSame(PHP_INT_MAX, $added->entries()[0]->request()->quantity());

        foreach (['simple', 'other'] as $reference) {
            $this->assertRejectedWithoutWrite(fn() => $this->cart->add(new ProductRequest($reference), $this->requestNormalizer), CheckoutInputException::class);
        }
    }

    public function testCartAndDirectSelectionsProduceTheSameCanonicalCollection(): void
    {
        $inputs = [
            ['reference' => 'shirt', 'quantity' => 2, 'selectedOptions' => ['size' => 'large', 'colour' => 'blue']],
            ['reference' => 'other'],
            ['reference' => 'page://shirt', 'quantity' => 3, 'selectedOptions' => ['colour' => 'blue', 'size' => 'large']],
        ];

        foreach ($inputs as $input) {
            $this->cart->add(ProductRequestData::parse($input), $this->requestNormalizer);
        }

        $before = $this->store->read();
        $direct = $this->requestNormalizer->normalizeDirectInput($inputs);

        $this->assertEquals(
            array_map(static fn(PurchaseItem $purchaseItem): ProductRequest => $purchaseItem->request, $direct),
            array_map(static fn(CartEntry $entry): ProductRequest => $entry->request(), $before->entries()),
        );
        $this->assertSame($before, $this->store->read());
    }

    /**
     * @param Closure(): mixed $operation
     * @param class-string<\Throwable> $exception
     */
    private function assertRejectedWithoutWrite(Closure $operation, string $exception): void
    {
        $before = $this->store->read();

        try {
            $operation();
            $this->fail('Expected mutation rejection.');
        } catch (\Throwable $error) {
            $this->assertInstanceOf($exception, $error);
        }

        $this->assertSame($before, $this->store->read());
    }
}
