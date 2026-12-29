<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use Kirby\Cms\App;
use LogicException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestContext;
use ProgrammatorDev\StripeCheckout\Checkout\UiMode;
use ProgrammatorDev\StripeCheckout\Collection\CustomField;
use ProgrammatorDev\StripeCheckout\Collection\CustomFieldOption;
use ProgrammatorDev\StripeCheckout\Collection\CustomFieldType;
use ProgrammatorDev\StripeCheckout\Collection\NameCollectionMode;
use ProgrammatorDev\StripeCheckout\Collection\TaxIdCollection;
use ProgrammatorDev\StripeCheckout\Configuration\ConfigurationErrorCode;
use ProgrammatorDev\StripeCheckout\Configuration\PriceSource;
use ProgrammatorDev\StripeCheckout\Configuration\Settings;
use ProgrammatorDev\StripeCheckout\Exception\ConfigurationException;
use ProgrammatorDev\StripeCheckout\Kirby\StripeCheckoutPageStore;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Order\Internal\InitiatingLineItemSnapshot;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use ProgrammatorDev\StripeCheckout\Product\SelectedOption;
use ProgrammatorDev\StripeCheckout\Shipping\DeliveryEstimate;
use ProgrammatorDev\StripeCheckout\Shipping\ShippingOption;
use ProgrammatorDev\StripeCheckout\Tax\TaxBehavior;
use Stripe\Checkout\Session;
use Stripe\ShippingRate;

/** Builds the protected standard Stripe Checkout Session request. */
final class SessionRequestBuilder
{
    private const SHIPPING_QUOTE_MISMATCH_MESSAGE = 'The initiating shipping quote does not match the order.';

    private const INTEGRATION_IDENTIFIER_PREFIX = 'kirby_stripe_checkout_';

    public function __construct(
        private readonly App $kirby,
        private readonly Settings $settings,
        private readonly CheckoutUrlBuilder $checkoutUrlBuilder,
    ) {}

    public function build(
        SessionRequestContext $sessionRequestContext,
        ?InitiatingShippingSnapshot $initiatingShippingSnapshot,
    ): SessionRequest {
        $orderCreationContext = $sessionRequestContext->order();
        $hasShipping = $initiatingShippingSnapshot !== null;

        // Certify the transient quote against the frozen purchase before its mapped request becomes the attempt's permanent initiating evidence.
        if ($orderCreationContext->requiresShipping() !== $hasShipping) {
            throw new LogicException(self::SHIPPING_QUOTE_MISMATCH_MESSAGE);
        }

        if ($initiatingShippingSnapshot !== null && (
            $initiatingShippingSnapshot->currency() !== $orderCreationContext->currency()
            || $initiatingShippingSnapshot->matches($orderCreationContext) === false
        )) {
            throw new LogicException(self::SHIPPING_QUOTE_MISMATCH_MESSAGE);
        }

        // Keep the same order correlation on both Stripe resources because later lifecycle events may expose either the Session or PaymentIntent.
        $correlation = [
            PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
            PluginMetadata::ORDER_KEY => $orderCreationContext->pageUuid(),
        ];
        $parameters = [
            ...$this->settingsParameters(),
            'client_reference_id' => $orderCreationContext->pageUuid(),
            'currency' => strtolower($orderCreationContext->currency()),
            'expires_at' => $sessionRequestContext->expiresAt()->getTimestamp(),
            'integration_identifier' => $this->integrationIdentifier(),
            'line_items' => $this->lineItems($sessionRequestContext),
            'locale' => $sessionRequestContext->locale(),
            'metadata' => $correlation,
            'mode' => Session::MODE_PAYMENT,
            'payment_intent_data' => [
                'metadata' => $correlation,
            ],
            'ui_mode' => match ($sessionRequestContext->uiMode()) {
                UiMode::Hosted => Session::UI_MODE_HOSTED_PAGE,
                UiMode::Embedded => Session::UI_MODE_EMBEDDED_PAGE,
            },
        ];

        if ($initiatingShippingSnapshot !== null) {
            $parameters = [
                ...$parameters,
                ...$this->shippingParameters($sessionRequestContext, $initiatingShippingSnapshot),
            ];
        }

        if ($sessionRequestContext->uiMode() === UiMode::Hosted) {
            $parameters['cancel_url'] = $this->checkoutUrlBuilder->cancelUrl($sessionRequestContext);
            $parameters['success_url'] = $this->checkoutUrlBuilder->successUrl($sessionRequestContext);
        } else {
            $parameters['redirect_on_completion'] = Session::REDIRECT_ON_COMPLETION_ALWAYS;
            $parameters['return_url'] = $this->checkoutUrlBuilder->returnUrl($sessionRequestContext);
        }

        return new SessionRequest($parameters);
    }

    /** @return array<string, mixed> */
    private function settingsParameters(): array
    {
        $parameters = [
            'billing_address_collection' => $this->settings->billingAddressCollection()->value,
        ];

        // Without Automatic Tax these fields are dormant local configuration;
        // omission leaves Stripe's non-tax Session behavior authoritative.
        if ($this->settings->automaticTax()) {
            $parameters['automatic_tax'] = ['enabled' => true];
        }

        $nameCollection = [];
        $individualName = $this->nameCollection($this->settings->individualNameCollection());
        $businessName = $this->nameCollection($this->settings->businessNameCollection());

        if ($individualName !== null) {
            $nameCollection['individual'] = $individualName;
        }

        if ($businessName !== null) {
            $nameCollection['business'] = $businessName;
        }

        if ($nameCollection !== []) {
            $parameters['name_collection'] = $nameCollection;
        }

        if ($this->settings->phoneNumberCollection()) {
            $parameters['phone_number_collection'] = ['enabled' => true];
        }

        $taxIdCollection = $this->taxIdCollection();

        if ($taxIdCollection !== null) {
            $parameters['tax_id_collection'] = $taxIdCollection;
        }

        $consentCollection = $this->consentCollection();

        if ($consentCollection !== []) {
            $parameters['consent_collection'] = $consentCollection;
        }

        $customFields = $this->customFields();

        if ($customFields !== []) {
            $parameters['custom_fields'] = $customFields;
        }

        if ($this->settings->allowPromotionCodes()) {
            $parameters['allow_promotion_codes'] = true;
        }

        return $parameters;
    }

    /** @return array{enabled: true, optional: bool}|null */
    private function nameCollection(NameCollectionMode $mode): ?array
    {
        if ($mode === NameCollectionMode::Off) {
            return null;
        }

        return [
            'enabled' => true,
            'optional' => $mode === NameCollectionMode::Optional,
        ];
    }

    /** @return array{enabled: true, required: string}|null */
    private function taxIdCollection(): ?array
    {
        // Stripe owns location-aware tax-ID support; its required mode only applies where Checkout supports a relevant tax-ID type.
        // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-tax_id_collection-required
        return match ($this->settings->taxIdCollection()) {
            TaxIdCollection::Off => null,
            TaxIdCollection::Optional => [
                'enabled' => true,
                'required' => 'never',
            ],
            TaxIdCollection::RequiredIfSupported => [
                'enabled' => true,
                'required' => 'if_supported',
            ],
        };
    }

    /** @return array<string, string> */
    private function consentCollection(): array
    {
        $collection = [];

        if ($this->settings->termsOfServiceConsent()) {
            $collection['terms_of_service'] = 'required';
        }

        if ($this->settings->promotionsConsent()) {
            // Stripe exposes promotional-email consent as an automatic mode whose availability it decides from the merchant and customer.
            // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-consent_collection-promotions
            $collection['promotions'] = 'auto';
        }

        return $collection;
    }

    /** @return list<array<string, mixed>> */
    private function customFields(): array
    {
        return array_map(
            fn(CustomField $field): array => $this->customField($field),
            $this->settings->customFields(),
        );
    }

    /** @return array<string, mixed> */
    private function customField(CustomField $field): array
    {
        $parameters = [
            'key' => $field->key(),
            'label' => [
                'custom' => $field->label(),
                'type' => 'custom',
            ],
            'optional' => $field->isRequired() === false,
            'type' => $field->type()->value,
        ];
        $typeParameters = match ($field->type()) {
            CustomFieldType::Dropdown => [
                'options' => array_map(
                    static fn(CustomFieldOption $option): array => $option->toArray(),
                    $field->options(),
                ),
            ],
            CustomFieldType::Numeric,
            CustomFieldType::Text => [],
        };

        if ($field->defaultValue() !== null) {
            $typeParameters['default_value'] = $field->defaultValue();
        }

        if ($field->minimumLength() !== null) {
            $typeParameters['minimum_length'] = $field->minimumLength();
        }

        if ($field->maximumLength() !== null) {
            $typeParameters['maximum_length'] = $field->maximumLength();
        }

        if ($typeParameters !== []) {
            $parameters[$field->type()->value] = $typeParameters;
        }

        return $parameters;
    }

    /** @return list<array<string, mixed>> */
    private function lineItems(SessionRequestContext $sessionRequestContext): array
    {
        $orderCreationContext = $sessionRequestContext->order();
        $lineItems = [];

        foreach ($orderCreationContext->lineItems() as $index => $initiatingLineItemSnapshot) {
            // The immutable order UUID and snapshot position identify the line without depending on product content that can change later.
            $metadata = [
                PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
                PluginMetadata::ORDER_KEY => $orderCreationContext->pageUuid(),
                PluginMetadata::LINE_KEY => hash('sha256', $orderCreationContext->pageUuid() . "\0" . $index),
            ];
            $requestLine = [
                'metadata' => $metadata,
                'quantity' => $initiatingLineItemSnapshot->quantity(),
            ];

            if ($initiatingLineItemSnapshot->priceSource() === PriceSource::Stripe) {
                $requestLine['price'] = $initiatingLineItemSnapshot->stripePriceId();
            } else {
                $requestLine['price_data'] = $this->inlinePrice($initiatingLineItemSnapshot);
            }

            $lineItems[] = $requestLine;
        }

        return $lineItems;
    }

    /** @return array<string, mixed> */
    private function inlinePrice(InitiatingLineItemSnapshot $initiatingLineItemSnapshot): array
    {
        $productData = [
            'name' => $this->lineItemName($initiatingLineItemSnapshot),
        ];

        if ($initiatingLineItemSnapshot->description() !== null) {
            $productData['description'] = $initiatingLineItemSnapshot->description();
        }

        if ($initiatingLineItemSnapshot->imageUrls() !== []) {
            $productData['images'] = $initiatingLineItemSnapshot->imageUrls();
        }

        $priceData = [
            'currency' => strtolower($initiatingLineItemSnapshot->currency()),
            'product_data' => $productData,
            'unit_amount' => $initiatingLineItemSnapshot->providerPriceAmount(),
        ];

        if ($this->settings->usesLocalTaxCodes()) {
            // Omission delegates to Stripe's presets; local policy applies only to inline prices, never to an existing Stripe Price or Product.
            // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-tax_behavior
            if ($this->settings->taxBehavior() !== TaxBehavior::StripeDefault) {
                $priceData['tax_behavior'] = $this->settings->taxBehavior()->value;
            }

            if ($initiatingLineItemSnapshot->taxCode() !== null) {
                // Categories needing an event location use product tax_details through the complete-request filter; Stripe enforces that need.
                // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-tax_details
                $priceData['product_data']['tax_code'] = $initiatingLineItemSnapshot->taxCode()->id();
            }
        }

        return $priceData;
    }

    private function lineItemName(InitiatingLineItemSnapshot $initiatingLineItemSnapshot): string
    {
        if ($initiatingLineItemSnapshot->options() === []) {
            return $initiatingLineItemSnapshot->name();
        }

        // Checkout has no customer-visible variant field, so inline Product names carry the selected values.
        // https://docs.stripe.com/api/checkout/sessions/create#create_checkout_session-line_items-price_data-product_data-name
        $values = array_map(
            static fn(SelectedOption $option): string => $option->valueName(),
            $initiatingLineItemSnapshot->options(),
        );

        return $initiatingLineItemSnapshot->name() . ' (' . implode(' / ', $values) . ')';
    }

    /** @return array<string, mixed> */
    private function shippingParameters(
        SessionRequestContext $sessionRequestContext,
        InitiatingShippingSnapshot $initiatingShippingSnapshot,
    ): array {
        return [
            'shipping_address_collection' => [
                'allowed_countries' => $initiatingShippingSnapshot->allowedCountries(),
            ],
            // Checkout accepts no more than five options and preselects the first.
            // ShippingQuote preserves the validated merchant order.
            // https://docs.stripe.com/api/checkout/sessions/create#checkout_session_create-shipping_options
            'shipping_options' => array_map(
                fn(ShippingOption $option): array => [
                    'shipping_rate_data' => $this->shippingRateData(
                        sessionRequestContext: $sessionRequestContext,
                        initiatingShippingSnapshot: $initiatingShippingSnapshot,
                        option: $option,
                    ),
                ],
                $initiatingShippingSnapshot->options(),
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function shippingRateData(
        SessionRequestContext $sessionRequestContext,
        InitiatingShippingSnapshot $initiatingShippingSnapshot,
        ShippingOption $option,
    ): array {
        $orderCreationContext = $sessionRequestContext->order();
        $registry = new StripeCurrencyRegistry();
        $data = [
            'display_name' => $option->label(),
            'fixed_amount' => [
                'amount' => $registry->fromMoney($option->amount())->minorAmount(),
                'currency' => strtolower($initiatingShippingSnapshot->currency()),
            ],
            'metadata' => [
                PluginMetadata::OWNER_KEY => PluginMetadata::NAME,
                PluginMetadata::ORDER_KEY => $orderCreationContext->pageUuid(),
                PluginMetadata::SHIPPING_OPTION_KEY => $option->key(),
                PluginMetadata::SHIPPING_QUOTE_KEY => $initiatingShippingSnapshot->quoteFingerprint(),
            ],
            'type' => ShippingRate::TYPE_FIXED_AMOUNT,
        ];

        if ($option->deliveryEstimate() !== null) {
            $data['delivery_estimate'] = $this->deliveryEstimate($option->deliveryEstimate());
        }

        if ($this->settings->automaticTax()) {
            if ($option->taxBehavior() !== TaxBehavior::StripeDefault) {
                $data['tax_behavior'] = $option->taxBehavior()->value;
            }

            if ($option->taxCode() !== null) {
                $data['tax_code'] = $option->taxCode();
            }
        }

        return $data;
    }

    /** @return array<string, array{unit: string, value: int}> */
    private function deliveryEstimate(DeliveryEstimate $estimate): array
    {
        $data = [];

        if ($estimate->minimum() !== null) {
            $data['minimum'] = [
                'unit' => $estimate->unit()->value,
                'value' => $estimate->minimum(),
            ];
        }

        if ($estimate->maximum() !== null) {
            $data['maximum'] = [
                'unit' => $estimate->unit()->value,
                'value' => $estimate->maximum(),
            ];
        }

        return $data;
    }

    private function integrationIdentifier(): string
    {
        $page = (new StripeCheckoutPageStore($this->kirby))->initialize();
        $pageUuid = $page->uuid()?->toString()
            ?? throw new ConfigurationException(ConfigurationErrorCode::VALUE_INVALID, 'content.uuid');
        $hash = hash('sha256', $pageUuid, true);
        $suffix = '';

        for ($index = 0; $index < 8; $index++) {
            $suffix .= chr(97 + ord($hash[$index]) % 26);
        }

        // The settings Page UUID is randomly generated once per installation;
        // deriving the suffix from it keeps Stripe's identifier stable.
        return self::INTEGRATION_IDENTIFIER_PREFIX . $suffix;
    }
}
