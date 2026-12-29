<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Stripe\Price;

use Kirby\Cache\Cache;
use Kirby\Toolkit\A;
use ProgrammatorDev\StripeCheckout\Money\MoneySnapshot;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Stripe\CataloguePage;
use ProgrammatorDev\StripeCheckout\Stripe\CataloguePagination;
use ProgrammatorDev\StripeCheckout\Stripe\CatalogueRefreshPolicy;
use ProgrammatorDev\StripeCheckout\Stripe\CatalogueState;
use Throwable;

/**
 * Maintains the last-good searchable Price index in Kirby's native cache.
 *
 * @internal
 */
final class PriceCatalogue
{
    private const FAILED_REFRESH_COOLDOWN_SECONDS = 15 * 60;
    private const REFRESH_AFTER_SECONDS = 24 * 60 * 60;

    public function __construct(
        private readonly Cache $cache,
        private readonly ?PriceProviderInterface $priceProvider,
        private readonly ?PriceResolver $priceResolver,
        private readonly string $cacheKey,
    ) {}

    /** @return CatalogueState<StripePrice> */
    public function cached(string $currency): CatalogueState
    {
        return $this->decode($this->cache->get($this->key($currency)));
    }

    /** @return CatalogueState<StripePrice> */
    public function load(string $currency): CatalogueState
    {
        $state = $this->cached($currency);
        $shouldRefresh = CatalogueRefreshPolicy::shouldRefresh(
            refreshedAt: $state->refreshedAt(),
            failedAt: $state->failedAt(),
            refreshAfterSeconds: self::REFRESH_AFTER_SECONDS,
            failureCooldownSeconds: self::FAILED_REFRESH_COOLDOWN_SECONDS,
        );

        return $shouldRefresh ? $this->refresh($currency) : $state;
    }

    public function find(string $priceId, string $currency): ?StripePrice
    {
        foreach ($this->load($currency)->items() as $stripePrice) {
            if ($stripePrice->priceId() === $priceId) {
                return $stripePrice;
            }
        }

        return null;
    }

    /** @return CatalogueState<StripePrice> */
    public function refresh(string $currency): CatalogueState
    {
        $previous = $this->cached($currency);

        try {
            if ($this->priceProvider === null || $this->priceResolver === null) {
                throw new \RuntimeException('Stripe Price reads are not configured.');
            }

            $items = [];
            $cursor = null;
            $seenCursors = [];

            do {
                $page = $this->priceProvider->list($currency, $cursor);
                $priceRecords = $page->prices();

                foreach ($priceRecords as $priceRecord) {
                    try {
                        $stripePrice = $this->priceResolver->resolveRecord($priceRecord, $currency);
                        $items[$stripePrice->priceId()] = $stripePrice;
                    } catch (InvalidProductException) {
                        // Ineligible Stripe resources are omitted from the selector.
                    }
                }

                // Advance past the full page even when the selector omits its last price.
                $last = A::last($priceRecords);

                if ($page->hasMore() && $last === null) {
                    throw new \RuntimeException('Stripe returned an empty page with more data.');
                }

                $cursor = $last?->priceId;

                if ($cursor !== null && isset($seenCursors[$cursor])) {
                    throw new \RuntimeException('Stripe repeated a Price page cursor.');
                }

                if ($cursor !== null) {
                    $seenCursors[$cursor] = true;
                }
            } while ($page->hasMore());

            uasort($items, static function (StripePrice $left, StripePrice $right): int {
                return [$left->name(), $left->nickname() ?? '', $left->priceId()]
                    <=> [$right->name(), $right->nickname() ?? '', $right->priceId()];
            });

            $state = new CatalogueState(
                items: array_values($items),
                refreshedAt: time(),
                failedAt: null,
                error: null,
            );
            $this->cache->set($this->key($currency), $this->encode($state));

            return $state;
        } catch (Throwable) {
            $state = $previous->withFailure(time(), PriceCatalogueErrorCode::REFRESH_FAILED);
            $this->cache->set($this->key($currency), $this->encode($state));

            return $state;
        }
    }

    /** @return CataloguePage<StripePrice, StripePrice> */
    public function search(
        string $currency,
        ?string $query = null,
        int $page = 1,
        bool $refresh = false,
    ): CataloguePage {
        $state = $refresh ? $this->refresh($currency) : $this->load($currency);
        $query = mb_strtolower(trim($query ?? ''));
        $items = $query === '' ? $state->items() : array_values(array_filter(
            $state->items(),
            static function (StripePrice $stripePrice) use ($query): bool {
                $haystack = mb_strtolower(implode(' ', [
                    $stripePrice->priceId(),
                    $stripePrice->productId(),
                    $stripePrice->name(),
                    $stripePrice->nickname() ?? '',
                ]));

                return str_contains($haystack, $query);
            },
        ));

        return CataloguePagination::paginate($items, $page, $state);
    }

    private function key(string $currency): string
    {
        return $this->cacheKey . '-' . strtolower($currency);
    }

    /**
     * @param CatalogueState<StripePrice> $state
     * @return array<string, mixed>
     */
    private function encode(CatalogueState $state): array
    {
        return [
            'refreshedAt' => $state->refreshedAt(),
            'failedAt' => $state->failedAt(),
            'error' => $state->error(),
            'items' => array_map(
                static fn(StripePrice $stripePrice): array => $stripePrice->toArray(),
                $state->items(),
            ),
        ];
    }

    /** @return CatalogueState<StripePrice> */
    private function decode(mixed $cached): CatalogueState
    {
        $empty = $this->emptyState();

        if (is_array($cached) === false || is_array($cached['items'] ?? null) === false) {
            return $empty;
        }

        try {
            $items = [];

            foreach ($cached['items'] as $item) {
                if (is_array($item) === false) {
                    return $empty;
                }

                $stripePrice = $this->fromArray($item);
                $items[$stripePrice->priceId()] = $stripePrice;
            }

            return new CatalogueState(
                items: array_values($items),
                refreshedAt: is_int($cached['refreshedAt'] ?? null) ? $cached['refreshedAt'] : null,
                failedAt: is_int($cached['failedAt'] ?? null) ? $cached['failedAt'] : null,
                error: is_string($cached['error'] ?? null) ? $cached['error'] : null,
            );
        } catch (Throwable) {
            return $empty;
        }
    }

    /** @return CatalogueState<StripePrice> */
    private function emptyState(): CatalogueState
    {
        return new CatalogueState(
            items: [],
            refreshedAt: null,
            failedAt: null,
            error: null,
        );
    }

    /** @param array<mixed, mixed> $item */
    private function fromArray(array $item): StripePrice
    {
        foreach (['priceId', 'productId', 'name', 'currency', 'minorAmount', 'taxBehavior'] as $key) {
            if (array_key_exists($key, $item) === false) {
                throw new \UnexpectedValueException('Incomplete cached Price.');
            }
        }

        $images = $item['images'] ?? [];

        if (is_array($images) === false || array_is_list($images) === false) {
            throw new \UnexpectedValueException('Invalid cached Price images.');
        }

        return new StripePrice(
            priceId: $this->string($item['priceId']),
            productId: $this->string($item['productId']),
            name: $this->string($item['name']),
            unitPrice: new MoneySnapshot(
                $this->string($item['currency']),
                $this->integer($item['minorAmount']),
            ),
            taxBehavior: $this->string($item['taxBehavior']),
            description: $this->nullableString($item['description'] ?? null),
            images: array_map(fn(mixed $image): string => $this->string($image), $images),
            nickname: $this->nullableString($item['nickname'] ?? null),
            taxCode: $this->nullableString($item['taxCode'] ?? null),
        );
    }

    private function string(mixed $value): string
    {
        return is_string($value) ? $value : throw new \UnexpectedValueException('Invalid cached string.');
    }

    private function nullableString(mixed $value): ?string
    {
        return $value === null ? null : $this->string($value);
    }

    private function integer(mixed $value): int
    {
        return is_int($value) ? $value : throw new \UnexpectedValueException('Invalid cached integer.');
    }
}
