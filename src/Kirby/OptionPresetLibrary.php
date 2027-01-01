<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Kirby;

use Kirby\Cms\App;
use Kirby\Exception\InvalidArgumentException;
use ProgrammatorDev\StripeCheckout\Support\TextValidator;

/**
 * Reads reusable Product option presets from the default-language Settings.
 *
 * @internal
 */
final class OptionPresetLibrary
{
    public function __construct(private readonly App $kirby) {}

    /** @return list<array{label: string, values: list<string>}> */
    public function all(): array
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->page();

        if ($page === null) {
            return [];
        }

        try {
            $rows = $page->content('default')->get('productOptionPresets')->toStructure();
        } catch (InvalidArgumentException) {
            // Unreadable presets must not prevent editing a Product's own options.
            return [];
        }

        $presets = [];

        foreach ($rows as $row) {
            $content = $row->content();
            $label = $this->label($content->get('label')->value());
            $values = $this->values($content->get('values')->value());

            if ($label !== null && $values !== []) {
                $presets[] = [
                    'label' => $label,
                    'values' => $values,
                ];
            }
        }

        return $presets;
    }

    /** @return list<string> */
    private function values(mixed $entries): array
    {
        if (!is_array($entries)) {
            return [];
        }

        $values = [];

        foreach ($entries as $entry) {
            $value = $this->label($entry);

            if ($value === null) {
                return [];
            }

            $values[] = $value;
        }

        // Using labels as array keys would turn numeric sizes like "38" into integers.
        return array_values(array_unique($values));
    }

    private function label(mixed $value): ?string
    {
        if (!is_string($value) || !TextValidator::isSingleLine($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' || strlen($value) > 500 ? null : $value;
    }
}
