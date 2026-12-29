<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Api\Api;
use Kirby\Cms\App;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Form\Field\StringField;
use Kirby\Reflection\Attributes\Prop;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Product\StripePriceReference;
use ProgrammatorDev\StripeCheckout\Stripe\CataloguePagination;
use ProgrammatorDev\StripeCheckout\Stripe\CatalogueState;
use ProgrammatorDev\StripeCheckout\Stripe\Price\PriceCatalogueErrorCode;
use ProgrammatorDev\StripeCheckout\Stripe\Price\StripePrice;

/**
 * Exposes one scalar Stripe Price reference through Kirby's field API.
 *
 * @internal
 */
final class StripePriceField extends StringField
{
    private const MISSING_CURRENCY_MESSAGE = 'Store currency is missing.';

    #[Prop]
    protected bool $sourceInactive = false;

    public function isDisabled(): bool
    {
        return parent::isDisabled() || PluginPermissions::allows($this->kirby(), 'prices.read') === false;
    }

    /** @return array<string, mixed> */
    public function props(): array
    {
        /** @var array<string, mixed> $props */
        $props = parent::props();
        $props['catalogueReadable'] = PluginPermissions::allows($this->kirby(), 'prices.read');
        $value = $this->toFormValue();

        if ($props['catalogueReadable'] === false) {
            return [
                ...$props,
                'catalogue' => [
                    'error' => null,
                    'failedAt' => null,
                    'refreshedAt' => null,
                    'status' => 'empty',
                ],
                'currency' => null,
                'selected' => self::fallbackSelected($value),
            ];
        }

        try {
            $runtimeFactory = new RuntimeFactory($this->kirby());
            $currency = self::currency($runtimeFactory);
            $catalogueState = $runtimeFactory->stripePriceCatalogue()->cached($currency);
            $selected = $this->selected(
                $catalogueState->items(),
                $value,
                $this->sourceInactive === false,
            );

            return [
                ...$props,
                'catalogue' => self::catalogueStatus($catalogueState),
                'currency' => $currency,
                'selected' => $selected,
            ];
        } catch (\Throwable) {
            return [
                ...$props,
                'catalogue' => [
                    'error' => PriceCatalogueErrorCode::CONFIGURATION_INVALID,
                    'failedAt' => null,
                    'refreshedAt' => null,
                    'status' => 'error',
                ],
                'currency' => null,
                'selected' => self::fallbackSelected($value, $this->sourceInactive === false),
            ];
        }
    }

    /** @return list<array<string, mixed>> */
    public function api(): array
    {
        return self::catalogueRoutes();
    }

    /** @return list<array<string, mixed>> */
    public static function catalogueRoutes(string $prefix = ''): array
    {
        $pattern = $prefix === '' ? '/' : $prefix;

        return [
            [
                'pattern' => $pattern,
                'method' => 'GET',
                'action' => function (): array {
                    // Kirby binds field-route actions to its API instance.
                    // @phpstan-ignore-next-line variable.undefined
                    $api = $this;
                    /** @var Api $api */
                    $view = $api->requestQuery('view');

                    if (in_array($view, ['products', 'prices'], true)) {
                        return StripePriceField::pickerResponse(
                            $api->kirby(),
                            $view,
                            $api->requestQuery('product'),
                            $api->requestQuery('search'),
                            $api->requestQuery('page'),
                        );
                    }

                    if ($view === 'selected') {
                        return StripePriceField::selectedResponse(
                            $api->kirby(),
                            $api->requestQuery('prices') ?? $api->requestQuery('price'),
                        );
                    }

                    return StripePriceField::apiResponse(
                        $api->kirby(),
                        $api->requestQuery('search'),
                        $api->requestQuery('page'),
                        false,
                    );
                },
            ],
            [
                'pattern' => $pattern,
                'method' => 'POST',
                'action' => function (): array {
                    // Kirby binds field-route actions to its API instance.
                    // @phpstan-ignore-next-line variable.undefined
                    $api = $this;
                    /** @var Api $api */
                    return StripePriceField::apiResponse(
                        $api->kirby(),
                        $api->requestQuery('search'),
                        $api->requestQuery('page'),
                        true,
                    );
                },
            ],
        ];
    }

    public function toFormValue(): string
    {
        return trim($this->value);
    }

    public function toStoredValue(): string
    {
        $value = $this->toFormValue();

        if ($value === '') {
            return '';
        }

        try {
            return (new StripePriceReference($value))->priceId();
        } catch (InvalidProductException $error) {
            throw new InvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return array<mixed> */
    protected function validations(): array
    {
        return [
            ...parent::validations(),
            'stripePrice' => fn() => $this->toStoredValue(),
        ];
    }

    /**
     * @return array{catalogue: array{error: ?string, failedAt: ?int, refreshedAt: ?int, status: string}, data: list<array<string, mixed>>, pagination: array{limit: int, page: int, pages: int, total: int}}
     */
    public static function apiResponse(
        App $kirby,
        mixed $query,
        mixed $page,
        bool $refresh,
    ): array {
        $runtimeFactory = self::runtime($kirby);
        $priceCatalogue = $runtimeFactory->stripePriceCatalogue();
        $currency = self::currency($runtimeFactory);
        $cataloguePage = $priceCatalogue->search(
            $currency,
            is_string($query) ? $query : null,
            is_numeric($page) ? (int) $page : 1,
            $refresh,
        );

        return [
            'catalogue' => self::catalogueStatus($cataloguePage->state()),
            'data' => array_map(
                static fn(StripePrice $stripePrice): array => self::item($stripePrice),
                $cataloguePage->items(),
            ),
            'pagination' => [
                'limit' => CataloguePagination::LIMIT,
                'page' => $cataloguePage->page(),
                'pages' => $cataloguePage->pages(),
                'total' => $cataloguePage->total(),
            ],
        ];
    }

    /**
     * Presents the cached flat catalogue as a Product-first picker.
     *
     * @return array{catalogue: array{error: ?string, failedAt: ?int, refreshedAt: ?int, status: string}, data: list<array<string, mixed>>, pagination: array{limit: int, page: int, pages: int, total: int}}
     */
    public static function pickerResponse(
        App $kirby,
        string $view,
        mixed $productId,
        mixed $query,
        mixed $page,
    ): array {
        $runtimeFactory = self::runtime($kirby);
        $priceCatalogue = $runtimeFactory->stripePriceCatalogue();
        $currency = self::currency($runtimeFactory);
        $catalogueState = $priceCatalogue->load($currency);
        $query = is_string($query) ? mb_strtolower(trim($query)) : '';
        $page = is_numeric($page) ? (int) $page : 1;

        if ($view === 'prices') {
            $productId = is_string($productId) ? $productId : '';
            $prices = array_values(array_filter(
                $catalogueState->items(),
                static fn(StripePrice $stripePrice): bool => $stripePrice->productId() === $productId
                    && self::priceMatches($stripePrice, $query),
            ));
            $data = array_map(
                static fn(StripePrice $stripePrice): array => self::pickerPriceItem($stripePrice),
                $prices,
            );
        } else {
            $groups = [];

            foreach ($catalogueState->items() as $stripePrice) {
                $groups[$stripePrice->productId()] ??= [
                    'id' => $stripePrice->productId(),
                    'name' => $stripePrice->name(),
                    'images' => $stripePrice->images(),
                    'prices' => [],
                ];
                $groups[$stripePrice->productId()]['prices'][] = $stripePrice;
            }

            $groups = array_values(array_filter(
                $groups,
                static fn(array $group): bool => self::productMatches($group, $query),
            ));
            $data = array_map(
                static fn(array $group): array => self::pickerProductItem($group),
                $groups,
            );
        }

        return [
            'catalogue' => self::catalogueStatus($catalogueState),
            ...self::paginate($data, $page, $catalogueState),
        ];
    }

    /**
     * Resolves one or more saved IDs from the cache without contacting Stripe.
     *
     * @return array{catalogue: array{error: ?string, failedAt: ?int, refreshedAt: ?int, status: string}, data: list<array<string, mixed>>, pagination: array{limit: int, page: int, pages: int, total: int}}
     */
    public static function selectedResponse(App $kirby, mixed $priceIds): array
    {
        $runtimeFactory = self::runtime($kirby);
        $priceCatalogue = $runtimeFactory->stripePriceCatalogue();
        $currency = self::currency($runtimeFactory);
        $catalogueState = $priceCatalogue->cached($currency);
        $priceIds = is_array($priceIds)
            ? $priceIds
            : (is_string($priceIds) ? explode(',', $priceIds) : []);
        $priceIds = array_fill_keys(array_values(array_filter(
            $priceIds,
            static fn(mixed $value): bool => is_string($value) && $value !== '',
        )), true);
        $data = [];

        foreach ($catalogueState->items() as $stripePrice) {
            if (isset($priceIds[$stripePrice->priceId()])) {
                $data[] = self::item($stripePrice);
            }
        }

        return [
            'catalogue' => self::catalogueStatus($catalogueState),
            ...self::paginate($data, 1, $catalogueState),
        ];
    }

    /**
     * @param list<StripePrice> $items
     * @return array<string, mixed>|null
     */
    private function selected(array $items, string $value, bool $unavailable = true): ?array
    {
        if ($value === '') {
            return null;
        }

        foreach ($items as $item) {
            if ($item->priceId() === $value) {
                return self::item($item);
            }
        }

        return self::fallbackSelected($value, $unavailable);
    }

    /** @return array<string, mixed>|null */
    private static function fallbackSelected(string $value, bool $unavailable = true): ?array
    {
        if ($value === '') {
            return null;
        }

        return [
            'id' => $value,
            'icon' => $unavailable ? 'alert' : 'money',
            'info' => $value,
            'text' => self::translated('programmatordev.stripe-checkout.prices.savedReference'),
            ...($unavailable ? ['theme' => 'warning'] : []),
            'unavailable' => $unavailable,
        ];
    }

    /** @return array<string, mixed> */
    private static function item(StripePrice $stripePrice): array
    {
        $name = $stripePrice->name();
        $nickname = $stripePrice->nickname();

        return [
            'id' => $stripePrice->priceId(),
            'icon' => 'money',
            'image' => self::itemImage($stripePrice->images()[0] ?? null, 'money'),
            'info' => self::formattedAmount($stripePrice),
            'text' => $nickname === null ? $name : sprintf('%s (%s)', $name, $nickname),
        ];
    }

    private static function runtime(App $kirby): RuntimeFactory
    {
        PluginPermissions::require($kirby, 'prices.read');

        return new RuntimeFactory($kirby);
    }

    private static function currency(RuntimeFactory $runtimeFactory): string
    {
        $currency = $runtimeFactory->settings()->currency();

        if ($currency === null) {
            throw new InvalidArgumentException(self::MISSING_CURRENCY_MESSAGE);
        }

        return $currency;
    }

    /**
     * @param array{id: string, name: string, images: list<string>, prices: list<StripePrice>} $group
     * @return array<string, mixed>
     */
    private static function pickerProductItem(array $group): array
    {
        $count = count($group['prices']);
        return [
            'id' => $group['id'],
            'image' => self::itemImage($group['images'][0] ?? null, 'box'),
            'info' => I18n::template(
                'programmatordev.stripe-checkout.prices.productCount.' . ($count === 1 ? 'one' : 'many'),
                ['count' => $count],
            ),
            'text' => $group['name'],
        ];
    }

    /** @return array<string, mixed> */
    private static function pickerPriceItem(StripePrice $stripePrice): array
    {
        $amount = self::formattedAmount($stripePrice);
        $nickname = $stripePrice->nickname();

        return [
            'id' => $stripePrice->priceId(),
            'image' => self::itemImage($stripePrice->images()[0] ?? null, 'money'),
            'info' => $amount,
            'selected' => self::item($stripePrice),
            'text' => $nickname ?? $stripePrice->name(),
        ];
    }

    private static function formattedAmount(StripePrice $stripePrice): string
    {
        $money = $stripePrice->price();

        return $money->getAmount()->toString() . ' ' . $money->getCurrency()->getCurrencyCode();
    }

    /** @return array<string, string> */
    private static function itemImage(?string $src, string $icon): array
    {
        return $src === null
            ? ['back' => 'pattern', 'color' => 'gray-500', 'icon' => $icon]
            : ['src' => $src];
    }

    /**
     * @param array{id: string, name: string, images: list<string>, prices: list<StripePrice>} $group
     */
    private static function productMatches(array $group, string $query): bool
    {
        if ($query === '') {
            return true;
        }

        $values = [$group['id'], $group['name']];

        foreach ($group['prices'] as $stripePrice) {
            $values[] = $stripePrice->priceId();
            $values[] = $stripePrice->nickname() ?? '';
        }

        return str_contains(mb_strtolower(implode(' ', $values)), $query);
    }

    private static function priceMatches(StripePrice $stripePrice, string $query): bool
    {
        if ($query === '') {
            return true;
        }

        return str_contains(mb_strtolower(implode(' ', [
            $stripePrice->priceId(),
            $stripePrice->nickname() ?? '',
        ])), $query);
    }

    /**
     * @param list<array<string, mixed>> $data
     * @param CatalogueState<StripePrice> $catalogueState
     * @return array{data: list<array<string, mixed>>, pagination: array{limit: int, page: int, pages: int, total: int}}
     */
    private static function paginate(array $data, int $page, CatalogueState $catalogueState): array
    {
        $cataloguePage = CataloguePagination::paginate($data, $page, $catalogueState);

        return [
            'data' => $cataloguePage->items(),
            'pagination' => [
                'limit' => CataloguePagination::LIMIT,
                'page' => $cataloguePage->page(),
                'pages' => $cataloguePage->pages(),
                'total' => $cataloguePage->total(),
            ],
        ];
    }

    private static function translated(string $key): string
    {
        $translation = I18n::translate($key);

        return is_string($translation) ? $translation : $key;
    }

    /**
     * @template T
     * @param CatalogueState<T> $catalogueState
     * @return array{error: ?string, failedAt: ?int, refreshedAt: ?int, status: string}
     */
    private static function catalogueStatus(CatalogueState $catalogueState): array
    {
        return [
            'error' => $catalogueState->error(),
            'failedAt' => $catalogueState->failedAt(),
            'refreshedAt' => $catalogueState->refreshedAt(),
            'status' => $catalogueState->status(),
        ];
    }
}
