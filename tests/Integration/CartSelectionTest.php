<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Integration;

use Kirby\Uuid\Uuid;
use PHPUnit\Framework\Attributes\DataProvider;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartMutator;
use ProgrammatorDev\StripeCheckout\Cart\Internal\CartSnapshot;
use ProgrammatorDev\StripeCheckout\Checkout\Exception\CheckoutInputException;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\DirectSelection;
use ProgrammatorDev\StripeCheckout\Checkout\Internal\ProductRequestNormalizer;
use ProgrammatorDev\StripeCheckout\Checkout\SelectionErrorCode;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\ProductRequest;
use ProgrammatorDev\StripeCheckout\StripeCheckout;
use ProgrammatorDev\StripeCheckout\Test\Support\Cart\InMemoryCartStore;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestCase;
use ProgrammatorDev\StripeCheckout\Test\Support\KirbyTestEnvironment;

final class CartSelectionTest extends KirbyTestCase
{
    #[DataProvider('uuidFormats')]
    public function testUsesExistingProductResolutionAndConfiguredKirbyIds(string|bool $format, string $pattern): void
    {
        $this->environment->close();
        $this->environment = KirbyTestEnvironment::start(options: [
            'content.uuid' => $format,
            'programmatordev.stripe-checkout' => [
                'settings' => ['currency' => 'EUR', 'defaultRequiresShipping' => false],
            ],
        ]);
        $this->kirby = $this->environment->app();
        $page = $this->kirby->site()->createChild([
            'slug' => 'shirt',
            'template' => 'default',
            'content' => ['title' => 'Shirt', 'price' => '16.00'],
        ])->changeStatus('unlisted');
        $pageUuid = self::uuidString($page);
        $plugin = new StripeCheckout($this->kirby);
        $productRequestNormalizer = new ProductRequestNormalizer($plugin->product(...));
        $cartStore = new InMemoryCartStore(new CartSnapshot(Uuid::generate(), 'initial-revision', [], 100, 100));
        $cartMutator = new CartMutator($cartStore, Uuid::generate(...));
        $first = $cartMutator->add(new ProductRequest($page->id(), 2), $productRequestNormalizer);
        $merged = $cartMutator->add(new ProductRequest($pageUuid, 3), $productRequestNormalizer);
        $checkoutResolver = (new RuntimeFactory($this->kirby))->checkoutResolver();
        $checkoutContext = $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([
            new ProductRequest($pageUuid, 2),
            new ProductRequest($pageUuid, 3),
        ]));

        $this->assertCount(1, $merged->entries());
        $this->assertSame($first->entries()[0]->id(), $merged->entries()[0]->id());
        $this->assertSame($pageUuid, $merged->entries()[0]->request()->reference());
        $this->assertSame(5, $merged->entries()[0]->request()->quantity());
        $this->assertMatchesRegularExpression($pattern, $merged->id());
        $this->assertMatchesRegularExpression($pattern, $merged->entries()[0]->id());
        $this->assertNotSame($first->revision(), $merged->revision());
        $this->assertCount(1, $checkoutContext->items());
        $this->assertEquals($merged->entries()[0]->request(), $checkoutContext->items()[0]->productRequest());

        $this->expectException(CheckoutInputException::class);
        $this->expectExceptionMessage(SelectionErrorCode::INVALID);
        $checkoutResolver->resolveDirectCheckoutContext(new DirectSelection([new ProductRequest($page->id())]));
    }

    /** @return iterable<string, array{string|bool, string}> */
    public static function uuidFormats(): iterable
    {
        yield 'Kirby default' => [true, '/^[a-z0-9]{16}$/'];
        yield 'configured v4' => ['uuid-v4', '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/'];
    }
}
