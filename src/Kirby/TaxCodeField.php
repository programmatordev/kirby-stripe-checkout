<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Api\Api;
use Kirby\Cms\App;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Form\Field\StringField;
use Kirby\Toolkit\I18n;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Exception\InvalidProductException;
use ProgrammatorDev\StripeCheckout\Stripe\CataloguePagination;
use ProgrammatorDev\StripeCheckout\Stripe\CatalogueState;
use ProgrammatorDev\StripeCheckout\Stripe\Tax\TaxCodeCatalogueErrorCode;
use ProgrammatorDev\StripeCheckout\Tax\TaxCode;

/** Adapts optional scalar classification to Kirby's picker API. @internal */
final class TaxCodeField extends StringField
{
    public function isDisabled(): bool
    {
        return parent::isDisabled()
            || PluginPermissions::allows($this->kirby(), 'taxCodes.read') === false
            || $this->localTaxCodesInactive();
    }

    public function toFormValue(): string
    {
        return trim($this->value);
    }

    public function toStoredValue(): string
    {
        $value = $this->toFormValue();

        // Kirby still converts disabled fields when saving the form.
        // Dormant classification must survive unrelated edits without active validation.
        if ($value === '' || $this->localTaxCodesInactive()) {
            return $value;
        }

        try {
            return (new TaxCode($value))->id();
        } catch (InvalidProductException $error) {
            throw new InvalidArgumentException(message: $error->getMessage());
        }
    }

    /** @return array<mixed> */
    protected function validations(): array
    {
        return [
            ...parent::validations(),
            'taxCode' => fn() => $this->toStoredValue(),
        ];
    }

    /** @return array<string, mixed> */
    public function props(): array
    {
        /** @var array<string, mixed> $props */
        $props = parent::props();
        $value = $this->toFormValue();
        $localTaxCodesInactive = $this->localTaxCodesInactive();
        $catalogueReadable = PluginPermissions::allows($this->kirby(), 'taxCodes.read');
        $catalogueState = self::emptyState();

        try {
            $runtimeFactory = new RuntimeFactory($this->kirby());

            if ($catalogueReadable) {
                // Only relevant, authorized Panel loads own automatic refresh.
                $catalogueState = $localTaxCodesInactive ? $runtimeFactory->taxCodeCatalogue()->cached() : $runtimeFactory->taxCodeCatalogue()->load();
            }
        } catch (\Throwable) {
            $catalogueState = new CatalogueState(
                items: [],
                refreshedAt: null,
                failedAt: null,
                error: TaxCodeCatalogueErrorCode::REFRESH_FAILED,
            );
        }

        $selected = $value === '' ? null : [
            'id' => $value,
            'icon' => $localTaxCodesInactive ? 'tag' : 'alert',
            'info' => $value,
            'text' => I18n::translate('programmatordev.stripe-checkout.taxCodes.savedReference'),
            'unavailable' => $localTaxCodesInactive === false,
            ...($localTaxCodesInactive ? [] : ['theme' => 'warning']),
        ];

        foreach ($catalogueState->items() as $taxCode) {
            if ($taxCode->id() === $value) {
                $selected = self::item($taxCode);
                break;
            }
        }

        return [
            ...$props,
            'catalogue' => self::catalogueStatus($catalogueState),
            'catalogueReadable' => $catalogueReadable,
            'sourceInactive' => $localTaxCodesInactive,
            'selected' => $selected,
        ];
    }

    /** @return list<array<string, mixed>> */
    public function api(): array
    {
        return self::catalogueRoutes();
    }

    private function localTaxCodesInactive(): bool
    {
        try {
            $settings = (new RuntimeFactory($this->kirby()))->settings();

            return $settings->usesLocalTaxCodes() === false;
        } catch (ConfigurationException) {
            return true;
        }
    }

    /** @return list<array<string, mixed>> */
    public static function catalogueRoutes(string $prefix = ''): array
    {
        $methods = ['GET', 'POST'];
        $routes = [];

        foreach ($methods as $method) {
            $routes[] = [
                'pattern' => $prefix === '' ? '/' : $prefix,
                'method' => $method,
                'action' => function () use ($method): array {
                    // Kirby binds field-route actions to the API, not this field.
                    // @phpstan-ignore-next-line variable.undefined
                    $api = $this;
                    /** @var Api $api */
                    return TaxCodeField::apiResponse(
                        kirby: $api->kirby(),
                        query: $api->requestQuery('search'),
                        page: $api->requestQuery('page'),
                        refresh: $method === 'POST',
                        selected: $api->requestQuery('view') === 'selected'
                            ? $api->requestQuery('taxCodes') ?? $api->requestQuery('taxCode') ?? []
                            : null,
                    );
                },
            ];
        }

        return $routes;
    }

    /** @return array{catalogue: array{error: ?string, failedAt: ?int, refreshedAt: ?int, status: string}, data: list<array<string, mixed>>, pagination: array{limit: int, page: int, pages: int, total: int}} */
    public static function apiResponse(App $kirby, mixed $query, mixed $page, bool $refresh, mixed $selected = null): array
    {
        PluginPermissions::require($kirby, 'taxCodes.read');
        $taxCodeCatalogue = (new RuntimeFactory($kirby))->taxCodeCatalogue();

        if ($selected !== null && $refresh === false) {
            // Saved-reference hydration never contacts Stripe.
            $catalogueState = $taxCodeCatalogue->cached();
            $ids = is_array($selected) ? $selected : (is_string($selected) ? explode(',', $selected) : []);
            $items = array_values(array_filter($catalogueState->items(), static fn(TaxCode $taxCode): bool => in_array($taxCode->id(), $ids, true)));
            $cataloguePage = CataloguePagination::paginate($items, 1, $catalogueState);
        } else {
            $cataloguePage = $taxCodeCatalogue->search(is_string($query) ? $query : null, is_numeric($page) ? (int) $page : 1, $refresh);
            $catalogueState = $cataloguePage->state();
        }

        return [
            'catalogue' => self::catalogueStatus($catalogueState),
            'data' => array_map(static fn(TaxCode $taxCode): array => self::item($taxCode), $cataloguePage->items()),
            'pagination' => [
                'limit' => CataloguePagination::LIMIT,
                'page' => $cataloguePage->page(),
                'pages' => $cataloguePage->pages(),
                'total' => $cataloguePage->total(),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private static function item(TaxCode $taxCode): array
    {
        // Warn without making the code invalid: a trusted Session request filter may supply the location even though the Panel cannot configure it.
        $warning = $taxCode->requiresPerformanceLocation() === true
            ? I18n::translate('programmatordev.stripe-checkout.taxCodes.performanceLocationUnsupported')
            : null;

        return [
            'id' => $taxCode->id(),
            'icon' => $warning === null ? 'tag' : 'alert',
            'text' => $taxCode->providerName(),
            'info' => $taxCode->providerDescription(),
            ...($warning === null ? [] : [
                'theme' => 'warning',
                'warning' => $warning,
            ]),
        ];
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

    /** @return CatalogueState<TaxCode> */
    private static function emptyState(): CatalogueState
    {
        return new CatalogueState(
            items: [],
            refreshedAt: null,
            failedAt: null,
            error: null,
        );
    }
}
