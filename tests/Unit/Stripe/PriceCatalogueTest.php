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
        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([$first], true),
            'price_first' => new PriceListResult([$ineligible, $second], false),
        ]);
        $cache = new MemoryCache();
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $result = $catalogue->search('EUR');

        $this->assertSame([null, 'price_first'], $provider->listCursors);
        $this->assertSame(['EUR', 'EUR'], $provider->listCurrencies);
        $this->assertSame(['price_first', 'price_second'], array_map(
            static fn($price): string => $price->priceId(),
            $result->items(),
        ));
        $this->assertSame(2, $result->total());
        $this->assertNotNull($result->state()->refreshedAt());

        $catalogue->search('EUR');
        $this->assertSame([null, 'price_first'], $provider->listCursors);
    }

    public function testEmptyPriceListIsCachedAsACompletedRefresh(): void
    {
        $provider = new FakePriceProvider();
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $catalogue->load('EUR');
        $state = $catalogue->load('EUR');

        $this->assertSame('ready', $state->status());
        $this->assertSame([], $state->items());
        $this->assertSame([null], $provider->listCursors);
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

        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult($records, false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $secondPage = $catalogue->search('EUR', page: 2);
        $match = $catalogue->search('EUR', 'Product 25');

        $this->assertCount(5, $secondPage->items());
        $this->assertSame(2, $secondPage->pages());
        $this->assertSame('price_25', $match->items()[0]->priceId());
        $this->assertSame([null], $provider->listCursors);
    }

    public function testFindReturnsOneCachedPriceByItsExactId(): void
    {
        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([
                self::record('price_first', 'First'),
                self::record('price_second', 'Second'),
            ], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $this->assertSame(
            'price_second',
            $catalogue->find('price_second', 'EUR')?->priceId(),
        );
        $this->assertNull($catalogue->find('price_missing', 'EUR'));
        $this->assertSame([null], $provider->listCursors);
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
        $provider = new FakePriceProvider();
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $state = $catalogue->cached('EUR');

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
            provider: $cachedProvider,
            resolver: new PriceResolver($cachedProvider),
            cacheKey: 'catalogue',
        ))->refresh('EUR');
        /** @var array<string, mixed> $cached */
        $cached = $cache->get('catalogue-eur');
        $cached['refreshedAt'] = time() - 86_401;
        $cache->set('catalogue-eur', $cached);

        $freshProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Current', amount: 2400)], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $freshProvider,
            resolver: new PriceResolver($freshProvider),
            cacheKey: 'catalogue',
        );
        $result = $catalogue->load('EUR');

        $this->assertSame([null], $freshProvider->listCursors);
        $this->assertSame('24.00', $result->items()[0]->price()->getAmount()->toString());
    }

    public function testLoadingAnExpiredCatalogueRespectsTheFailureCooldown(): void
    {
        $cache = new MemoryCache();
        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_cached', 'Cached')], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );
        $catalogue->refresh('EUR');
        /** @var array<string, mixed> $cached */
        $cached = $cache->get('catalogue-eur');
        $cached['refreshedAt'] = time() - 86_401;
        $cached['failedAt'] = time();
        $cached['error'] = 'prices.refresh_failed';
        $cache->set('catalogue-eur', $cached);

        $provider->listCursors = [];
        $result = $catalogue->load('EUR');

        $this->assertSame([], $provider->listCursors);
        $this->assertSame('price_cached', $result->items()[0]->priceId());
        $this->assertSame('prices.refresh_failed', $result->error());
    }

    public function testLoadingAnEmptyFailedCatalogueRespectsTheFailureCooldown(): void
    {
        $provider = new FakePriceProvider();
        $provider->failLists = true;
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );

        $first = $catalogue->load('EUR');
        $second = $catalogue->load('EUR');

        $this->assertSame([null], $provider->listCursors);
        $this->assertSame('prices.refresh_failed', $first->error());
        $this->assertEquals($first, $second);
    }

    public function testFailedRefreshPreservesAndMarksTheLastGoodCatalogue(): void
    {
        $record = self::record('price_cached', 'Cached');
        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([$record], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );
        $catalogue->refresh('EUR');
        $provider->failLists = true;

        $failed = $catalogue->refresh('EUR');
        $cached = $catalogue->cached('EUR');

        $this->assertSame('prices.refresh_failed', $failed->error());
        $this->assertNotNull($failed->failedAt());
        $this->assertSame('price_cached', $failed->items()[0]->priceId());
        $this->assertSame('price_cached', $cached->items()[0]->priceId());
    }

    public function testFreshResolutionDoesNotTrustTheCachedAmount(): void
    {
        $cached = self::record('price_current', 'Current');
        $fresh = self::record('price_current', 'Current', amount: 2400);
        $provider = new FakePriceProvider(
            pages: ['first' => new PriceListResult([$cached], false)],
            prices: ['price_current' => $fresh],
        );
        $resolver = new PriceResolver($provider);
        $catalogue = new PriceCatalogue(
            cache: new MemoryCache(),
            provider: $provider,
            resolver: $resolver,
            cacheKey: 'catalogue',
        );

        $listed = $catalogue->search('EUR')->items()[0];
        $stripePrice = $resolver->resolve('price_current', 'EUR');

        $this->assertSame('16.00', $listed->price()->getAmount()->toString());
        $this->assertSame('24.00', $stripePrice->price()->getAmount()->toString());
        $this->assertSame(['price_current'], $provider->retrievedIds);
    }

    public function testManualRefreshBypassesAgeAndFailureCooldown(): void
    {
        $cache = new MemoryCache();
        $provider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Current')], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $provider,
            resolver: new PriceResolver($provider),
            cacheKey: 'catalogue',
        );
        $catalogue->load('EUR');
        $provider->failLists = true;
        $catalogue->refresh('EUR');
        $freshProvider = new FakePriceProvider(pages: [
            'first' => new PriceListResult([self::record('price_current', 'Updated', amount: 2400)], false),
        ]);
        $catalogue = new PriceCatalogue(
            cache: $cache,
            provider: $freshProvider,
            resolver: new PriceResolver($freshProvider),
            cacheKey: 'catalogue',
        );
        $result = $catalogue->search('EUR', refresh: true);

        $this->assertSame([null, null], $provider->listCursors);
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
            provider: $firstProvider,
            resolver: new PriceResolver($firstProvider),
            cacheKey: 'first-credential',
        );
        $second = new PriceCatalogue(
            cache: $cache,
            provider: $secondProvider,
            resolver: new PriceResolver($secondProvider),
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
