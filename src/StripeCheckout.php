<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout;

use Brick\Money\Currency;
use Brick\Money\Money;
use Kirby\Cms\App;
use Kirby\Cms\Page;
use Kirby\Cms\Pages;
use Kirby\Cms\User;
use ProgrammatorDev\StripeCheckout\Cart\Cart;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutBootstrap;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutResult;
use ProgrammatorDev\StripeCheckout\Checkout\CheckoutSource;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Money\MoneyFormatter;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Product;
use Throwable;

/**
 * Provides the immutable, Site-scoped entry point for plugin developers.
 */
final class StripeCheckout
{
    private bool $checkoutResultResolved = false;

    private ?CheckoutResult $checkoutResult = null;

    /**
     * Keeps every operation tied to the Site's active App instead of relying
     * on ambient global state.
     *
     * @internal Constructed by the registered Kirby Site method.
     */
    public function __construct(
        private readonly App $kirby,
    ) {}

    public function settings(): Settings
    {
        return (new RuntimeFactory($this->kirby))->settings();
    }

    public function cart(): ?Cart
    {
        return (new RuntimeFactory($this->kirby))->cart();
    }

    /** @return array<string, string> */
    public function shippingCountryOptions(): array
    {
        return (new RuntimeFactory($this->kirby))->shippingCountryOptions();
    }

    /** Give independent forms with the same source stable, distinct IDs across requests. */
    public function checkout(CheckoutSource $checkoutSource = CheckoutSource::Cart, ?string $formId = null): CheckoutBootstrap
    {
        $formId = $formId === '' ? null : $formId;
        $checkoutResult = $this->checkoutResult();
        $matchesReturningForm = $checkoutResult?->resumableCheckoutSource() === $checkoutSource
            && $checkoutResult->resumableFormId() === $formId;
        $resumablePageUuid = $matchesReturningForm
            ? $checkoutResult->order()?->uuid()?->toString()
            : null;

        return (new RuntimeFactory($this->kirby))->checkoutBootstrapFactory()->create(
            checkoutSource: $checkoutSource,
            formId: $formId,
            resumablePageUuid: $resumablePageUuid,
        );
    }

    public function checkoutResult(): ?CheckoutResult
    {
        if ($this->checkoutResultResolved === false) {
            try {
                $this->checkoutResult = (new RuntimeFactory($this->kirby))->checkoutResultResolver()->resolve();
            } catch (Throwable) {
                // Short-lived presentation state is optional and must not prevent the destination Page from rendering.
                $this->checkoutResult = null;
            }

            $this->checkoutResultResolved = true;
        }

        return $this->checkoutResult;
    }

    /** @return Pages<Page> */
    public function orders(): Pages
    {
        return (new OrderPageStore($this->kirby))->orders();
    }

    public function order(string $uuid): ?Page
    {
        return (new OrderPageStore($this->kirby))->order($uuid);
    }

    /** @return Pages<Page> */
    public function ordersFor(User $user): Pages
    {
        return (new OrderPageStore($this->kirby))->ordersFor($user);
    }

    public function orderFor(User $user, string $uuid): ?Page
    {
        return (new OrderPageStore($this->kirby))->orderFor($user, $uuid);
    }

    public function formatMoney(
        Money|string|int $amount,
        Currency|string|null $currency = null,
        ?string $locale = null,
    ): string {
        return (new MoneyFormatter($this->kirby))->format($amount, $currency, $locale);
    }

    public function currencySymbol(
        Currency|string $currency,
        ?string $locale = null,
    ): string {
        return (new MoneyFormatter($this->kirby))->symbol($currency, $locale);
    }

    public function product(string $reference): Product
    {
        return (new RuntimeFactory($this->kirby))->product($reference);
    }
}
