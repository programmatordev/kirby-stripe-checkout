<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Panel;

use Kirby\Cms\Find;
use Kirby\Cms\Page;
use Kirby\Exception\NotFoundException;
use Kirby\Form\Field\ValueField;
use Kirby\Panel\Controller\View\PageViewController;
use Kirby\Panel\Ui\Button\ViewButtons;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPage;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPagePanel;
use ProgrammatorDev\StripeCheckout\Order\Internal\OrderSchema;
use ProgrammatorDev\StripeCheckout\Translation\Catalogue;

/** @internal Keep Kirby's Page editor and API while presenting the Order in Stripe Checkout. */
final class OrderViewController extends PageViewController
{
    public const PATH = 'stripe-checkout/orders/';

    /** @return array<mixed> */
    public static function view(string $orderId): array
    {
        $id = OrderSchema::ORDERS_PAGE_ID . '/' . $orderId;
        $orderPage = Find::page($id);

        // Find::page() decodes nested paths, but this route accepts only a single Order slug.
        if (!$orderPage instanceof OrderPage || $orderPage->id() !== $id) {
            throw new NotFoundException(key: 'page.notFound');
        }

        $view = (new self($orderPage))->load();
        $panel = $orderPage->kirby()->panel();

        // A Site reader can have access to the Order without access to the plugin's index.
        $area = $panel->areas()->get('stripe-checkout');

        if ($area === null || !$panel->access()->area('stripe-checkout')) {
            return $view->render();
        }

        array_unshift($view->breadcrumb, [
            'label' => self::i18n(Catalogue::PREFIX . 'tabs.orders'),
            'link' => $panel->url('stripe-checkout', ['query' => ['tab' => 'orders']]),
        ]);

        return [
            ...$area->view(),
            ...$view->render(),
        ];
    }

    /** @return list<array{label: string, link: string}> */
    public function breadcrumb(): array
    {
        return [[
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
        /** @var array{tabs: list<array{name: string}>, tab?: array{name: string}, ...} $props */
        $props = parent::props();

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
        return $orderPage->kirby()->panel()->url(self::PATH . $orderPage->slug(), [
            'query' => $tab === null ? [] : ['tab' => $tab],
        ]);
    }

    /** @return array{latest: array<string, mixed>, changes: array<string, mixed>} */
    public function versions(): array
    {
        /** @var array{latest: array<string, mixed>, changes: array<string, mixed>} $versions */
        $versions = parent::versions();
        /** @var OrderPagePanel $orderPagePanel */
        $orderPagePanel = $this->panel;

        // Project the same saved Order facts into both versions, preserving any pending project fields.
        foreach ($orderPagePanel->projectedValues() as $name => $value) {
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
