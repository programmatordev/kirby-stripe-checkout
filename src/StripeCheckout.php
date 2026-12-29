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
use ProgrammatorDev\StripeCheckout\Checkout\Internal\CheckoutResultResolver;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Kirby\OrderPageStore;
use ProgrammatorDev\StripeCheckout\Money\MoneyFormatter;
use ProgrammatorDev\StripeCheckout\Plugin\RuntimeFactory;
use ProgrammatorDev\StripeCheckout\Product\Product;
use Throwable;

/**
 * Shares the current Cart and browser return result across templates and snippets in one request.
 */
final class StripeCheckout
{
    private ?Cart $cart = null;

    private ?CheckoutResultResolver $checkoutResultResolver = null;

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
        return $this->cart ??= (new RuntimeFactory($this->kirby))->cart();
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

        // Loading the Cart can clear completed selections. Defer it until configuration passes and only for Cart forms.
        return (new RuntimeFactory($this->kirby))->checkoutBootstrapFactory($this->cart(...))->create(
            checkoutSource: $checkoutSource,
            formId: $formId,
            resumablePageUuid: $resumablePageUuid,
        );
    }

    public function checkoutResult(): ?CheckoutResult
    {
        try {
            $this->checkoutResultResolver ??= (new RuntimeFactory($this->kirby))->checkoutResultResolver();

            return $this->checkoutResultResolver->resolve();
        } catch (Throwable) {
            // Short-lived presentation state is optional and must not prevent the destination Page from rendering.
            return null;
        }
    }

    /** @return Pages<Page> */
    public function orders(): Pages
    {
        return (new OrderPageStore($this->kirby))->orders();
    }

    /** @param string $uuid Full Order Page reference, e.g. page://abc123 */
    public function order(string $uuid): ?Page
    {
        return (new OrderPageStore($this->kirby))->order($uuid);
    }

    /** @return Pages<Page> */
    public function ordersFor(User $user): Pages
    {
        return (new OrderPageStore($this->kirby))->ordersFor($user);
    }

    /** @param string $uuid Full Order Page reference, e.g. page://abc123 */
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
