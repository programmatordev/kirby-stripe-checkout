# Translations

The plugin ships English and Portuguese translations for the Panel and storefront.

Override a known message or add a partial locale with suffix-only keys:

```php
'programmatordev.stripe-checkout' => [
    'translations' => [
        'pt_PT' => [
            'settings.phoneNumberCollection.label' => 'Pedir número de telefone',
        ],
    ],
],
```

Unknown suffixes and blank values are rejected so translation mistakes appear in diagnostics.

## Cart and Checkout messages

The current Kirby language code takes priority. For example, on a `pt` page with the `pt_PT` locale, a `pt` override takes precedence over the Portuguese catalogue. Missing messages fall back to the regional locale, its base language and finally English.

Single-language sites start with the configured locale. If you set locale categories separately, messages use `LC_MESSAGES` or the general `LC_ALL` setting. You can change `LC_MONETARY` to format prices without changing the language of Cart and Checkout messages.

## Rename the Panel area

Override `area.label` when the project needs a more familiar name such as **Shop**, **Store** or **Tickets**:

```php
'programmatordev.stripe-checkout' => [
    'translations' => [
        'en' => [
            'area.label' => 'Shop',
        ],
        'pt_PT' => [
            'area.label' => 'Loja',
        ],
    ],
],
```

The override follows the current Panel user's language and changes the area label, its page title and the link back from an Order.
It does not rename plugin routes or stored data.

These translations cover plugin-owned Kirby UI. Stripe Checkout localizes its hosted or embedded payment interface separately.

See [Configuration](configuration.md) for the complete plugin option structure.
