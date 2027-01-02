<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\Find;
use Kirby\Cms\Page;
use Kirby\Exception\Exception as KirbyException;
use Kirby\Exception\NotFoundException;
use Kirby\Form\Field\ValueField;
use Kirby\Http\Uri;
use Kirby\Panel\Controller\View\PageViewController;
use Kirby\Panel\Ui\Button\ViewButtons;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPagePanel;
use ProgrammatorDev\StripeCheckout\Order\Exception\OrderStorageException;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @internal Keep Kirby's Page editor and API while presenting the Order in Stripe Checkout. */
final class OrderViewController extends PageViewController
{
    public const PATH = 'stripe-checkout/orders/';

    public static function factory(string $id): static
    {
        $pageId = OrderSchema::ORDERS_PAGE_ID . '/' . $id;
        $orderPage = Find::page($pageId);

        // Find::page() decodes nested paths, but this route accepts only a single Order slug.
        if (!$orderPage instanceof OrderPage || $orderPage->id() !== $pageId) {
            throw new NotFoundException(key: 'page.notFound');
        }

        return new static($orderPage);
    }

    /** @return list<array{label: string, link: string}> */
    public function breadcrumb(): array
    {
        return [[
            'label' => self::i18n(Catalogue::PREFIX . 'tabs.orders'),
            'link' => StripeCheckoutViewController::url('orders'),
        ], [
            'label' => $this->title(),
            'link' => self::url($this->model),
        ]];
    }

    public function buttons(): ViewButtons
    {
        /** @var OrderPagePanel $orderPagePanel */
        $orderPagePanel = $this->panel;

        return parent::buttons()->bind($orderPagePanel->buttonData());
    }

    /** @return array<string, mixed> */
    public function props(): array
    {
        try {
            /** @var array{tabs: list<array{name: string}>, tab?: array{name: string}, ...} $props */
            $props = parent::props();
        } catch (OrderStorageException) {
            throw new KirbyException(message: Catalogue::translatePanel('orders.errors.unavailable'));
        }

        // Kirby derives both links and the field API path from the Page URL. Only navigation moves to the Order route.
        $props['link'] = self::url($this->model);

        foreach ($props['tabs'] as $index => $tab) {
            $props['tabs'][$index]['link'] = self::url($this->model, $tab['name']);
        }

        if (isset($props['tab'])) {
            $props['tab']['link'] = self::url($this->model, $props['tab']['name']);
        }

        return $props;
    }

    public static function url(Page $orderPage, ?string $tab = null): string
    {
        return (new Uri(self::PATH . $orderPage->slug(), [
            'query' => $tab === null ? [] : ['tab' => $tab],
        ]))->toString();
    }

    /** @return array{latest: array<string, mixed>, changes: array<string, mixed>} */
    public function versions(): array
    {
        /** @var OrderPagePanel $orderPagePanel */
        $orderPagePanel = $this->panel;
        // Check the full Order before Kirby fills Structure fields from potentially unreadable snapshots.
        $projectedValues = $orderPagePanel->projectedValues();
        /** @var array{latest: array<string, mixed>, changes: array<string, mixed>} $versions */
        $versions = parent::versions();

        // Project the same saved Order facts into both versions, preserving any pending project fields.
        foreach ($projectedValues as $name => $value) {
            $field = $this->fields()->get($name);

            if (!$field instanceof ValueField) {
                continue;
            }

            $panelValue = $field->fill($value)->toFormValue();
            $versions['latest'][$name] = $panelValue;
            $versions['changes'][$name] = $panelValue;
        }

        return $versions;
    }
}
