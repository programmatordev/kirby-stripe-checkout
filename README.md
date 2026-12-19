# Kirby Stripe Checkout

[![Latest Version](https://img.shields.io/github/release/programmatordev/kirby-stripe-checkout.svg?style=flat-square)](https://github.com/programmatordev/kirby-stripe-checkout/releases)
[![Software License](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE)
[![Tests](https://github.com/programmatordev/kirby-stripe-checkout/actions/workflows/ci.yml/badge.svg?branch=main)](https://github.com/programmatordev/kirby-stripe-checkout/actions/workflows/ci.yml?query=branch%3Amain)

Stripe Checkout integration for [Kirby CMS](https://getkirby.com).

> [!CAUTION]
> The Kirby 6 migration is in progress. This development version is not ready for production use. Use a disposable site while compatibility with existing orders and the Panel is being verified.

## Requirements

- Kirby 6
- PHP 8.3 or later, within the range supported by your Kirby release
- PHP extension `intl` for currency formatting and `zip` for the Kirby CLI
- Composer

## Installation

Composer is the supported installation method:

```bash
composer require programmatordev/kirby-stripe-checkout
```

Kirby discovers the Composer-installed plugin automatically. No manual plugin registration is needed.

## Quick start

Add the server and webhook credentials to `site/config/config.php`:

```php
<?php

return [
    'programmatordev.stripe-checkout' => [
        'stripe' => [
            'secretKey' => getenv('KIRBY_STRIPE_CHECKOUT_SECRET_KEY') ?: null,
            'webhookSecret' => getenv('KIRBY_STRIPE_CHECKOUT_WEBHOOK_SECRET') ?: null,
        ],
    ],
];
```

Credentials are optional until an operation requires them. Keep secret values in environment or deployment configuration and never commit them.

See [Configuration](docs/configuration.md) for environment-specific credentials, store settings, PHP locks, and `$site->stripeCheckout()->settings()`.

## Documentation

- [Documentation overview](docs/index.md)
- [Configuration](docs/configuration.md)
- [Money and currency](docs/money.md)
- [Products and variants](docs/products.md)
- [Checkout bootstrap and submission](docs/checkout.md)
- [Stripe webhooks](docs/webhooks.md)
- [Panel and diagnostics](docs/panel.md)
- [Translations](docs/translations.md)

See the [Cart](docs/cart.md) and [Cart HTTP routes](docs/cart-http.md) guides for PHP and browser usage. Further extension-point guides will be added alongside their implementations.

## Development

The repository contains both the Composer plugin package and a small Kirby development site. Development uses DDEV:

```bash
ddev start
ddev composer install
ddev composer check
```

See [CONTRIBUTING.md](CONTRIBUTING.md) for the complete development and testing workflow.

## License

[MIT](LICENSE)
