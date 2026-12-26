<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Product\Internal;

use Closure;

/**
 * Reconciles generated product combinations without discarding merchant data.
 *
 * @internal
 */
final class VariantMatrix
{
    /** @var Closure(array<string, string>): string */
    private readonly Closure $idGenerator;

    /** @param (Closure(array<string, string>): string)|null $idGenerator */
    public function __construct(?Closure $idGenerator = null)
    {
        $this->idGenerator = $idGenerator ?? self::generatedId(...);
    }

    /**
     * @param list<OptionDefinition> $options
     * @param list<VariantDefinition> $variants
     * @return list<VariantDefinition>
     */
    public function reconcile(array $options, array $variants): array
    {
        if ($options === []) {
            return [];
        }

        $existing = [];

        foreach ($variants as $variant) {
            $existing[self::optionCombinationKey($variant->selectedOptions())] = $variant;
        }

        $reconciled = [];

        foreach ($this->combinations($options) as $selectedOptions) {
            $key = self::optionCombinationKey($selectedOptions);
            $variant = $existing[$key] ?? null;

            $reconciled[] = $variant ?? new VariantDefinition(
                id: ($this->idGenerator)($selectedOptions),
                selectedOptions: $selectedOptions,
                enabled: true,
                sku: null,
                price: null,
                stripePriceId: null,
                shippingOverride: null,
                taxCodeId: null,
            );
        }

        return $reconciled;
    }

    /** @param array<string, string> $selectedOptions */
    public static function optionCombinationKey(array $selectedOptions): string
    {
        ksort($selectedOptions, SORT_STRING);

        return implode('|', array_map(
            static fn(string $optionId, string $valueId): string => $optionId . ':' . $valueId,
            array_keys($selectedOptions),
            array_values($selectedOptions),
        ));
    }

    /** @param array<string, string> $selectedOptions */
    private static function generatedId(array $selectedOptions): string
    {
        // Keep server-projected variants stable until the Panel persists the random identifier created during an interactive edit.
        return substr(hash('sha256', self::optionCombinationKey($selectedOptions)), 0, 16);
    }

    /**
     * @param list<OptionDefinition> $options
     * @return list<array<string, string>>
     */
    private function combinations(array $options): array
    {
        $combinations = [[]];

        foreach ($options as $option) {
            $next = [];

            foreach ($combinations as $combination) {
                foreach ($option->values() as $value) {
                    $next[] = [...$combination, $option->id() => $value->id()];
                }
            }

            $combinations = $next;
        }

        return $combinations;
    }
}
