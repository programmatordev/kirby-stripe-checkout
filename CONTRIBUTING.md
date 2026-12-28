# Contributing

This repository contains the Composer plugin package and a small Kirby 6 development site. The loader under `site/plugins/kirby-stripe-checkout/` uses the canonical plugin bootstrap in the root `index.php`.

The committed site content is deterministic development data. It provides neutral product and navigation fixtures for features as they are implemented; it does not imply that the corresponding plugin behavior already exists.

## Requirements

- Git
- DDEV and its Docker provider
- Stripe CLI on the operating system only for explicit Stripe-assisted checks

Stripe CLI is not a project dependency and is not needed for the default test suite.

## DDEV setup

From a fresh clone:

```bash
ddev start
ddev composer install
ddev npm ci
```

Run `ddev describe` to see the local URL. Open that URL for the fixture storefront and append `/panel` for the Kirby Panel. A clean clone has no Panel account; Kirby will guide you through creating the first local account. Account files are ignored.

Never commit Stripe credentials, customer information, local accounts, sessions, caches, or generated store data.

## Changing the Stripe integration

Read [Stripe integration decisions](contributing/stripe-integration.md) before changing Checkout, payment handling or reconciliation. Check the linked Stripe guidance against the API version the plugin uses. When a decision changes, update the guide with the official reference, the reason for the change and any tradeoffs. Keep store setup and usage examples in the [user documentation](docs/index.md).

## Stripe-assisted checks

The bundled development site maps Stripe credentials from DDEV environment variables. Copy `.ddev/.env.web.example` to `.ddev/.env.web.local`, add test-mode values, and restart DDEV:

```bash
ddev restart
```

The local file is ignored by Git and the complete `.ddev` and `site` directories are excluded from the Composer package. Use `KIRBY_STRIPE_CHECKOUT_SECRET_KEY` for Stripe Price and API-level Session checks. The [browser Checkout fixtures](#browser-checkout) also require `KIRBY_STRIPE_CHECKOUT_WEBHOOK_SECRET`. Set it to the signing secret for the endpoint or Stripe CLI listener used for [signed webhook checks](docs/webhooks.md). Embedded Checkout also needs `KIRBY_STRIPE_CHECKOUT_PUBLISHABLE_KEY` from the same test environment.

Authenticate the operating-system Stripe CLI separately with `stripe login` when a check needs test resources or webhook forwarding. Never run repository checks against live-mode credentials or make Stripe-assisted checks part of the default offline suite.

For an API-level Session check, verify the account and test-mode credentials first, tag the created Sessions, and expire any that remain open afterward. Include physical, mixed, digital-only, free-shipping, and inclusive/exclusive-tax cases when checking shipping. Retrieve the expanded selected Shipping Rate and tax allocations after changing options in Checkout; successful Session creation alone does not verify the final shipping amounts. Do not change account registrations or catalogue resources unless that check specifically requires and authorizes it.

## Checks

Run the standard checks through DDEV:

```bash
ddev composer validate --strict
ddev composer audit --locked
ddev composer analyse
ddev composer format:check
ddev php vendor/bin/phpunit
ddev npm test
ddev npm run build
```

Run every code-quality check with `ddev composer check`. Use `ddev composer format` to apply the configured PHP style before rerunning the checks.

Control blocks use blank lines before and after, except at enclosing block boundaries and between continuations such as `else` or `catch`. The built-in before-statement rule and a small custom fixer under `tools/PhpCsFixer` enforce this for braced PHP control structures. The custom fixer is tested, development-only, and excluded from the Composer package; closures and `match` expressions are not control statements for this rule.

Generate a local coverage report only when reviewing test completeness:

```bash
ddev xdebug on
ddev composer coverage
ddev xdebug off
```

The command prints a summary and writes the ignored `coverage.xml` Clover report. Coverage is intentionally separate from `composer check` so normal development remains fast. Turn Xdebug off afterwards even if the coverage command fails.

The default PHPUnit command runs both test suites. Run one layer while developing with:

```bash
ddev php vendor/bin/phpunit --testsuite "Plugin Unit"
ddev php vendor/bin/phpunit --testsuite "Plugin Integration"
```

Tests cover plugin behavior and public contracts. Keep scenarios readable and focused on meaningful outcomes, with explicit expected values for the behavior being tested. `tests/Support` contains only the minimum infrastructure needed to exercise those contracts; its small safety checks protect disposable storage and prevent unintended Stripe requests, rather than testing every support utility independently. Unit tests do not boot Kirby. Plugin integration tests construct a fresh application with unique disposable content, site, account, cache, media, and session roots for every test. Test support must not be added to runtime code or the Composer package artifact.

The default suite is deterministic and offline. Its Stripe HTTP client rejects unexpected requests instead of contacting Stripe. Use explicit fakes and sanitized fixtures for Stripe behavior; Stripe CLI checks remain separate and opt-in.

Keep exhaustive input-validation cases in the unit tests responsible for those rules. Route tests should cover transport differences, error translation, and persistence effects rather than repeat the same validation matrix. Build checkout inputs directly; do not reconstruct them from stored order output. Shared fixtures should provide simple, explicit facts, not a second implementation of the workflow.

The JavaScript tests exercise plain component methods and computed properties without mounting Vue. Their shared component loader only makes those options importable in Node; these tests do not verify rendering or watcher scheduling. Use a real Panel browser check for those behaviors.

CI tests the committed lockfile on PHP 8.3 through 8.6. It also resolves the lowest allowed dependencies on PHP 8.3 and the latest allowed dependencies on PHP 8.6. Composer's security-advisory blocking remains enabled.

The package job installs the built artifact as a mirrored Composer package in a disposable Kirby project and verifies that Kirby discovers it from `site/plugins`. The files under `tests/Package` exist only for that check and are excluded from the plugin. The registration integration test checks the plugin version declared in `index.php`. Release validation compares it with the release tag.

PHPStan analyzes at its maximum rule level. Do not add baselines for new production or test code. PHP-CS-Fixer checks the canonical bootstrap, runtime configuration and source, and tests.

Panel source lives under `panel-src/` and is built with the locked local kirbyup dependency. Commit `index.js` and `index.css` whenever Panel source changes. CI reruns the JavaScript tests and build, then fails if those compiled assets are stale; source, Node dependencies, and package-manager metadata are excluded from the Composer artifact.

Coverage measures the production PHP that currently exists. The project does not target 100% coverage; correctness-critical payment scenarios remain mandatory regardless of the percentage.

To expose order dependencies while changing shared test infrastructure, run:

```bash
ddev php vendor/bin/phpunit --order-by=random
```

## Development data

### Order Panel fixtures

Seed the local development site with deterministic Orders for Panel review:

```bash
ddev kirby stripe-checkout:seed-orders
```

The command covers incomplete Checkout states, payment outcomes, shipping and customer detail, refunds, and disputes. It makes no Stripe requests, preserves unrelated Orders and safely reuses its own deterministic fixtures on later runs. Generated Order content remains ignored; the command and its fixture catalogue are development-only and excluded from the Composer package.

Use 5 December 2026 as the reference date for the seeded Overview comparison. On that date, the order count rises, paid order value falls, and refunds stay flat when using the seed data alone. The fixture dates are fixed, so the comparisons change as the 30-day windows move forward.

The DDEV `kirby` command boots `index.site.php` before handing control to Kirby CLI. This repository keeps the distributable plugin bootstrap in the root `index.php`, while ordinary consumer installations already have the site entry point Kirby CLI expects.

### Cart checks

The home page and Products page show the catalogue. Product pages have option selectors, a live selected price and add-to-cart forms. Shopping pages show the cart in a sticky sidebar on desktop and a collapsible panel above the content on smaller screens. The dedicated Embedded Checkout page and resumable returns use the full width. Choose **Edit cart** in the navigation to change the cart on its own page. Its update/remove/clear controls use the real plugin routes and the project-owned HTML renderer in `site/config/config.php`. These templates, snippets and their small JavaScript examples are excluded from the Composer package.

Use the EN/PT links to switch the current product's language. Product content, options, amounts and plugin errors follow the active language; the development storefront's own interface copy is intentionally English. Product details and a Panel edit link are tucked into a disclosure on each product. Missing product images have an explicit placeholder; configured Kirby images are displayed on cards, the product page and cart items.

For offline manual checks, use Kirby as the price source with EUR configured and the committed physical/digital/option fixtures. Test adding twice, changing quantity, selecting another variant, removing and clearing. The option product includes an unavailable Digital/English combination; it must disable Add to cart. Different option combinations must appear as separate cart lines. Open two tabs and confirm that a stale update reports a conflict with the current cart rather than overwriting it. If a request loses its response, reload the page to check the cart before trying again. Controls are temporarily locked while a request is pending. Check both desktop and phone widths, including a long cart's scroll area. Switch to `/pt/cart` to verify the same selections and translated errors. An incognito browser should have an independent cart.

`tests/Integration/CartRoutesTest.php` covers route/PHP parity, native CSRF, strict bodies, language routing, session isolation/login/logout, protected fields, revision conflicts, Stripe failures through offline fakes, JSON/HTML negotiation and rendering failures after writes. Stripe-source manual checks use fresh Stripe Price lookups and therefore require explicit test-account access; they are not part of offline curl verification.

### Browser Checkout

These fixtures create Stripe test Sessions and local Orders. Set the test credentials above, then open the plugin's **Settings** tab. For the bundled Kirby-priced products, choose **Managed in Kirby**, set **Store currency** to EUR, and select **No** for **Products require shipping by default**. Use the digital product for a basic purchase. For physical products, configure a shipping zone and select a country it covers.

- **Hosted.** Set **Checkout location** to **Stripe-hosted page**. Use **Checkout with JavaScript** and **Checkout without JavaScript** from the cart or the **Direct Checkout** form on a product page. The JavaScript form receives the redirect URL in JSON, and the native form follows the server redirect. Each cart fragment replaces the Hosted form with a new JavaScript-only Checkout attempt, even if the cart contents are unchanged. Reload the page to try the native cart form with JavaScript still enabled.
- **Embedded.** Set **Checkout location** to **Embedded on this site**. With items in the cart, choose **Open Embedded Checkout** in the cart or open **Embedded Checkout** from **Test pages**. The page submits the cart automatically. Refreshing it can create another Order and Stripe Session. For a direct purchase, choose **Open Embedded Checkout** in the product form. Stripe mounts on the Kirby page after the checkout request succeeds.

To see return details, set **After completed Checkout** to **Checkout success** and **After leaving hosted Checkout** to **Checkout cancelled** while in hosted mode. Completed embedded Sessions also use the saved success page. In embedded mode, set **After an incomplete embedded Checkout** to **Embedded Checkout return** to test an open or expired Session returning to the site.

Follow the return in the same browser and on the same host to see the one-time result. Opening the result pages directly from **Test pages** shows their empty state. A completed cart checkout clears the cart if it stayed unchanged, while direct checkout leaves the cart intact. For payment verification, check the reconciled Order and use signed webhooks to test later payment updates. See the [Checkout guide](docs/checkout.md#browser-returns) for return behavior and embedded resume.

### Fixture content

Commit only deterministic fixture content. The development site is multilingual, so default-language fixtures use Kirby's `.en.txt` naming and translated overlays use their language code. Local runtime data belongs in the ignored paths defined by `.gitignore`.

Templates and snippets must add PHPDoc types for Kirby-provided or passed variables they actually use. Do not declare unused scope variables.

## Composer package artifact

Composer is the only supported installation method for plugin consumers. The archive below is an internal QA representation of the Composer package artifact; it is not a supported manual ZIP installation method.

To inspect it from a committed revision:

```bash
git archive --worktree-attributes --format=tar.gz --output=/tmp/kirby-stripe-checkout.tar.gz HEAD
tar -tzf /tmp/kirby-stripe-checkout.tar.gz
```

The package artifact must contain the canonical plugin bootstrap, runtime configuration and source, implemented blueprints and translations, Composer manifest, root README, task-oriented consumer guides under `docs/`, and license. The compiled root `index.js` and `index.css` belong in the artifact because the variant matrix needs behavior that Kirby's native fields do not provide. Its Panel source and Node build dependencies remain development-only. The artifact must not contain DDEV configuration, development guidance, fixture content/site files, tests, plans, local environment files, or either dependency lockfile.
