<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Exception\InvalidArgumentException;
use Kirby\Form\Field\ValueField;
use Kirby\Http\Uri;
use Kirby\Panel\Controller\View\PageViewController;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\SynchronizedStructureField;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @internal Keep the native Page editor and its API while navigating within the plugin Area. */
final class StripeCheckoutViewController extends PageViewController
{
    private const TAB_OVERVIEW = 'overview';

    public function title(): string
    {
        return self::i18n(Catalogue::PREFIX . 'area.label');
    }

    /** @return array{} */
    public function breadcrumb(): array
    {
        return [];
    }

    public function prev(): null
    {
        return null;
    }

    public function next(): null
    {
        return null;
    }

    /** @return array<string, mixed> */
    public function props(): array
    {
        /** @var array{tabs: list<array{name: string}>, tab?: array{name: string}, ...} $props */
        $props = parent::props();
        $props['link'] = self::url();

        foreach ($props['tabs'] as $index => $tab) {
            $props['tabs'][$index]['link'] = self::url($tab['name']);
        }

        if (isset($props['tab'])) {
            $props['tab']['link'] = self::url($props['tab']['name']);
        }

        return $props;
    }

    /**
     * Kirby routes Panel-relative links in place. Absolute URLs reload the document.
     *
     * @param array<string, string> $filters
     */
    public static function url(string $tab = self::TAB_OVERVIEW, array $filters = []): string
    {
        return (new Uri('stripe-checkout', [
            'query' => $tab === self::TAB_OVERVIEW ? [] : ['tab' => $tab] + $filters,
        ]))->toString();
    }

    /** @return array{latest: array<string, mixed>, changes: array<string, mixed>} */
    public function versions(): array
    {
        // Kirby passes stored keys through even when their fields are absent from the visible tabs.
        if ($this->model->isAccessible() === false) {
            return [
                'latest' => [],
                'changes' => [],
            ];
        }

        /** @var array{latest: array<string, mixed>, changes: array<string, mixed>} $versions */
        $versions = parent::versions();

        try {
            $settings = (new RuntimeFactory($this->kirby))->settings();
        } catch (ConfigurationException) {
            return $versions;
        }

        $latestContent = $this->model->version('latest')->content('current')->toArray();
        $changesContent = $this->model->version('changes')->read('current') ?? [];

        // Project effective values only into the view.
        // Opening Settings must neither backfill content nor erase an intentionally blank pending edit.
        // Keep both versions aligned where no edit exists, otherwise defaults alone would make Kirby show an unsaved-change state on opening.
        foreach ($settings->all() as $name => $setting) {
            $key = strtolower($name);
            $field = $this->fields()->get($key);

            if (!$field instanceof ValueField || $setting->value() === null) {
                continue;
            }

            // These fields already project PHP definitions or merge Page translations by row ID.
            if ($field instanceof SynchronizedStructureField) {
                continue;
            }

            $storedValue = $latestContent[$key] ?? null;

            if (!$setting->isLocked() && $storedValue !== null && $storedValue !== '') {
                continue;
            }

            $value = $setting->value();

            // This select uses yes/no option IDs; native toggles use booleans.
            if ($name === 'defaultRequiresShipping' && is_bool($value)) {
                $value = $value ? 'yes' : 'no';
            }

            try {
                $panelValue = $field->fill($value)->toFormValue();
            } catch (InvalidArgumentException) {
                // Effective-value projection is only a Panel convenience.
                // A projection mismatch must not hide the native recovery view.
                continue;
            }

            $versions['latest'][$key] = $panelValue;

            if ($setting->isLocked() || array_key_exists($key, $changesContent) === false) {
                $versions['changes'][$key] = $panelValue;
            }
        }

        return $versions;
    }
}
