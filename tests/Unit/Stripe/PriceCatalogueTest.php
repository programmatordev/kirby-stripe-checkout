<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Test\Unit\Stripe;

use Kirby\Cache\MemoryCache;
use PHPUnit\Framework\TestCase;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceCatalogue;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceListResult;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceRecord;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceResolver;
use ProgrammatorDev\StripeCheckout\Test\Support\Stripe\FakePriceProvider;

final class PriceCatalogueTest extends TestCase
{
    public function testEmptyCatalogueLoadsEveryProviderPageAndCachesEligiblePrices(): void
    {
        $first = self::record('price_first', 'First');
        $second = self::record('price_second', 'Second');
        $ineligible = self::record('price_recurring', 'Recurring', type: 'recurring');
        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([$first], true),
            'price_first' => new PriceListResult([$ineligible, $second], false),
        ]);
        $cache = new MemoryCache();
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $result = $priceCatalogue->search('EUR');

        $this->assertSame([null, 'price_first'], $priceProvider->listCursors);
        $this->assertSame(['EUR', 'EUR'], $priceProvider->listCurrencies);
        $this->assertSame(['price_first', 'price_second'], array_map(
            static fn($price): string => $price->priceId(),
            $result->items(),
        ));
        $this->assertSame(2, $result->total());
        $this->assertNotNull($result->state()->refreshedAt());

        $priceCatalogue->search('EUR');
        $this->assertSame([null, 'price_first'], $priceProvider->listCursors);
    }

    public function testEmptyPriceListIsCachedAsACompletedRefresh(): void
    {
        $priceProvider = new FakePriceProvider();
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $priceCatalogue->load('EUR');
        $state = $priceCatalogue->load('EUR');

        $this->assertSame('ready', $state->status());
        $this->assertSame([], $state->items());
        $this->assertSame([null], $priceProvider->listCursors);
    }

    public function testSearchFiltersTheLocalCacheAndPaginatesWithoutStripe(): void
    {
        $records = [];

        for ($index = 1; $index <= 25; $index++) {
            $records[] = self::record(
                sprintf('price_%02d', $index),
                sprintf('Product %02d', $index),
            );
        }

        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult($records, false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $secondPage = $priceCatalogue->search('EUR', page: 2);
        $match = $priceCatalogue->search('EUR', 'Product 25');

        $this->assertCount(10, $secondPage->items());
        $this->assertSame(2, $secondPage->pages());
        $this->assertSame('price_25', $match->items()[0]->priceId());
        $this->assertSame([null], $priceProvider->listCursors);
    }

    public function testFindReturnsOneCachedPriceByItsExactId(): void
    {
        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([
                self::record('price_first', 'First'),
                self::record('price_second', 'Second'),
            ], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $this->assertSame(
            'price_second',
            $priceCatalogue->find('price_second', 'EUR')?->priceId(),
        );
        $this->assertNull($priceCatalogue->find('price_missing', 'EUR'));
        $this->assertSame([null], $priceProvider->listCursors);
    }

    public function testInvalidCachedDomainDataIsDiscarded(): void
    {
        $cache = new MemoryCache();
        $cache->set('catalogue-eur', [
            'items' => [[
                'priceId' => 'price_cached',
                'productId' => '',
                'name' => 'Cached product',
                'currency' => 'EUR',
                'minorAmount' => 1600,
                'taxBehavior' => 'exclusive',
            ]],
            'refreshedAt' => time(),
            'failedAt' => null,
            'error' => null,
        ]);
        $priceProvider = new FakePriceProvider();
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $state = $priceCatalogue->cached('EUR');

        $this->assertSame([], $state->items());
        $this->assertNull($state->refreshedAt());
    }

    public function testLoadingAnExpiredCatalogueRefreshesItOnDemand(): void
    {
        $cache = new MemoryCache();
        $cachedProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Current')], false),
        ]);
        (new PriceCatalogue(
            cache: $cache,
            priceProvider: $cachedProvider,
            priceResolver: new PriceResolver($cachedProvider),
            cacheKey: 'catalogue',
        ))->refresh('EUR');
        /** @var array<string, mixed> $cached */
        $cached = $cache->get('catalogue-eur');
        $cached['refreshedAt'] = time() - 86_401;
        $cache->set('catalogue-eur', $cached);

        $freshProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Current', amount: 2400)], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $freshProvider,
            priceResolver: new PriceResolver($freshProvider),
            cacheKey: 'catalogue',
        );
        $result = $priceCatalogue->load('EUR');

        $this->assertSame([null], $freshProvider->listCursors);
        $this->assertSame('24.00', $result->items()[0]->price()->getAmount()->toString());
    }

    public function testLoadingAnExpiredCatalogueRespectsTheFailureCooldown(): void
    {
        $cache = new MemoryCache();
        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_cached', 'Cached')], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );
        $priceCatalogue->refresh('EUR');
        /** @var array<string, mixed> $cached */
        $cached = $cache->get('catalogue-eur');
        $cached['refreshedAt'] = time() - 86_401;
        $cached['failedAt'] = time();
        $cached['error'] = 'prices.refresh_failed';
        $cache->set('catalogue-eur', $cached);

        $priceProvider->listCursors = [];
        $result = $priceCatalogue->load('EUR');

        $this->assertSame([], $priceProvider->listCursors);
        $this->assertSame('price_cached', $result->items()[0]->priceId());
        $this->assertSame('prices.refresh_failed', $result->error());
    }

    public function testLoadingAnEmptyFailedCatalogueRespectsTheFailureCooldown(): void
    {
        $priceProvider = new FakePriceProvider();
        $priceProvider->failLists = true;
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );

        $first = $priceCatalogue->load('EUR');
        $second = $priceCatalogue->load('EUR');

        $this->assertSame([null], $priceProvider->listCursors);
        $this->assertSame('prices.refresh_failed', $first->error());
        $this->assertEquals($first, $second);
    }

    public function testFailedRefreshPreservesAndMarksTheLastGoodCatalogue(): void
    {
        $record = self::record('price_cached', 'Cached');
        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([$record], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );
        $priceCatalogue->refresh('EUR');
        $priceProvider->failLists = true;

        $failed = $priceCatalogue->refresh('EUR');
        $cached = $priceCatalogue->cached('EUR');

        $this->assertSame('prices.refresh_failed', $failed->error());
        $this->assertNotNull($failed->failedAt());
        $this->assertSame('price_cached', $failed->items()[0]->priceId());
        $this->assertSame('price_cached', $cached->items()[0]->priceId());
    }

    public function testFreshResolutionDoesNotTrustTheCachedAmount(): void
    {
        $cached = self::record('price_current', 'Current');
        $fresh = self::record('price_current', 'Current', amount: 2400);
        $priceProvider = new FakePriceProvider(
            pages: ['first' => new PriceListResult([$cached], false)],
            prices: ['price_current' => $fresh],
        );
        $priceResolver = new PriceResolver($priceProvider);
        $priceCatalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            priceProvider: $priceProvider,
            priceResolver: $priceResolver,
            cacheKey: 'catalogue',
        );

        $listed = $priceCatalogue->search('EUR')->items()[0];
        $stripePrice = $priceResolver->resolve('price_current', 'EUR');

        $this->assertSame('16.00', $listed->price()->getAmount()->toString());
        $this->assertSame('24.00', $stripePrice->price()->getAmount()->toString());
        $this->assertSame(['price_current'], $priceProvider->retrievedIds);
    }

    public function testManualRefreshBypassesAgeAndFailureCooldown(): void
    {
        $cache = new MemoryCache();
        $priceProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Current')], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $priceProvider,
            priceResolver: new PriceResolver($priceProvider),
            cacheKey: 'catalogue',
        );
        $priceCatalogue->load('EUR');
        $priceProvider->failLists = true;
        $priceCatalogue->refresh('EUR');
        $freshProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Updated', amount: 2400)], false),
        ]);
        $priceCatalogue = new PriceCatalogue(
            cache: $cache,
            priceProvider: $freshProvider,
            priceResolver: new PriceResolver($freshProvider),
            cacheKey: 'catalogue',
        );
        $result = $priceCatalogue->search('EUR', refresh: true);

        $this->assertSame([null, null], $priceProvider->listCursors);
        $this->assertSame([null], $freshProvider->listCursors);
        $this->assertSame('Updated', $result->items()[0]->name());
        $this->assertSame('24.00', $result->items()[0]->price()->getAmount()->toString());
        $this->assertNull($result->state()->failedAt());
        $this->assertNull($result->state()->error());
    }

    public function testCredentialPartitionsKeepCataloguesAndRefreshFailuresSeparate(): void
    {
        $cache = new MemoryCache();
        $firstProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_first', 'First account')], false),
        ]);
        $secondProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_second', 'Second account')], false),
        ]);
        $first = new PriceCatalogue(
            cache: $cache,
            priceProvider: $firstProvider,
            priceResolver: new PriceResolver($firstProvider),
            cacheKey: 'first-credential',
        );
        $second = new PriceCatalogue(
            cache: $cache,
            priceProvider: $secondProvider,
            priceResolver: new PriceResolver($secondProvider),
            cacheKey: 'second-credential',
        );
        $first->refresh('EUR');

        $this->assertSame([], $second->cached('EUR')->items());
        $secondProvider->failLists = true;
        $failed = $second->refresh('EUR');

        $this->assertSame([], $failed->items());
        $this->assertSame('prices.refresh_failed', $failed->error());
        $this->assertNull($first->cached('EUR')->failedAt());
        $secondProvider->failLists = false;
        $refreshed = $second->refresh('EUR');

        $this->assertSame('price_first', $first->cached('EUR')->items()[0]->priceId());
        $this->assertSame('price_second', $refreshed->items()[0]->priceId());
        $this->assertSame([], $first->cached('USD')->items());
        $this->assertSame('price_first', $first->cached('eur')->items()[0]->priceId());
    }

    private static function record(
        string $priceId,
        string $name,
        string $type = 'one_time',
        int $amount = 1600,
    ): PriceRecord {
        return new PriceRecord(
            priceId: $priceId,
            active: true,
            billingScheme: 'per_unit',
            currency: 'eur',
            hasCustomUnitAmount: false,
            nickname: null,
            hasRecurring: $type === 'recurring',
            taxBehavior: 'unspecified',
            hasTiers: false,
            tiersMode: null,
            hasQuantityTransform: false,
            type: $type,
            unitAmount: $amount,
            unitAmountDecimal: (string) $amount,
            productId: 'prod_' . substr($priceId, 6),
            productActive: true,
            productName: $name,
            productDescription: null,
            productImages: [],
            productTaxCode: null,
        );
    }
}
