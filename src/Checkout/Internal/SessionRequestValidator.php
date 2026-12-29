<?php

declare(strict_types=1);

namespace ProgrammatorDev\StripeCheckout\Checkout\Internal;

use ProgrammatorDev\StripeCheckout\Checkout\Exception\InvalidSessionRequestException;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequest;
use ProgrammatorDev\StripeCheckout\Checkout\SessionRequestErrorCode;
use ProgrammatorDev\StripeCheckout\Collection\CustomFieldType;
use ProgrammatorDev\StripeCheckout\Money\StripeCurrencyRegistry;
use ProgrammatorDev\StripeCheckout\Plugin\PluginMetadata;
use Throwable;

/** Protects the final request invariants required by the Checkout lifecycle. */
final class SessionRequestValidator
{
    private const PROTECTED_TOP_LEVEL_FIELDS = [
        'client_reference_id',
        'currency',
        'expires_at',
        'integration_identifier',
        'locale',
        'mode',
        'ui_mode',
    ];

    /**
     * Provider-managed state that the current Order model cannot reconcile yet.
     *
     * Adaptive Pricing needs presentment amounts and currencies. Stripe's abandoned cart recovery can create another Session.
     * Optional items can change saved lines. Server-only shipping needs a Session update flow.
     * Saved methods need an explicit customer/consent contract.
     * Managed Payments changes the merchant-of-record model entirely.
     * The removed static payment-method parameter is rejected; compatible payment-method filters remain Stripe-owned.
     *
     * @see https://docs.stripe.com/payments/currencies/localize-prices/adaptive-pricing
     * @see https://docs.stripe.com/payments/checkout/abandoned-carts
     * @see https://docs.stripe.com/payments/checkout/optional-items
     * @see https://docs.stripe.com/payments/checkout/custom-shipping-options
     * @see https://docs.stripe.com/payments/checkout/save-during-payment
     * @see https://docs.stripe.com/payments/managed-payments
     * @see https://docs.stripe.com/payments/payment-methods/dynamic-payment-methods
     * @see https://docs.stripe.com/changelog/endive/2026-09-30/remove-payment-method-types-checkout-sessions
     */
    private const PROHIBITED_TOP_LEVEL_FIELDS = [
        'adaptive_pricing',
        'after_expiration',
        'managed_payments',
        'optional_items',
        'payment_method_types',
        'permissions',
        'saved_payment_method_options',
    ];

    /** Settlement, capture and future-use paths outside the current payment lifecycle. */
    private const PROHIBITED_PAYMENT_INTENT_FIELDS = [
        'application_fee_amount',
        'application_fee_percent',
        'capture_method',
        'on_behalf_of',
        'setup_future_usage',
        'transfer_data',
        'transfer_group',
    ];

    /** Payment-method-specific forms of unsupported capture and future-use behavior. */
    private const PROHIBITED_PAYMENT_METHOD_OPTION_FIELDS = [
        'capture_method',
        'setup_future_usage',
    ];

    public function validate(SessionRequest $sessionRequest, SessionRequest $customizedRequest): SessionRequest
    {
        $expected = $sessionRequest->parameters();
        $parameters = $customizedRequest->parameters();

        foreach (self::PROTECTED_TOP_LEVEL_FIELDS as $field) {
            $this->assertSame($expected, $parameters, $field);
        }

        $this->validateNavigation($expected, $parameters);
        $this->validateProhibitedParameters($parameters);
        $this->validateMetadata($expected, $parameters);
        $this->validateLineItems($expected, $parameters);
        $this->validateShipping($expected, $parameters);
        $this->validateCustomFieldTypes($parameters);
        $this->validatePrivateMetadataLocations($parameters);

        return $customizedRequest;
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $parameters
     */
    private function validateNavigation(array $expected, array $parameters): void
    {
        $navigationFields = [
            'cancel_url',
            'redirect_on_completion',
            'return_url',
            'success_url',
        ];

        foreach ($navigationFields as $field) {
            if (array_key_exists($field, $expected)) {
                $this->assertSame($expected, $parameters, $field);

                continue;
            }

            if (array_key_exists($field, $parameters)) {
                throw new InvalidSessionRequestException(SessionRequestErrorCode::PARAMETER_PROTECTED, $field);
            }
        }
    }

    /** @param array<string, mixed> $parameters */
    private function validateProhibitedParameters(array $parameters): void
    {
        foreach (self::PROHIBITED_TOP_LEVEL_FIELDS as $field) {
            $this->assertAbsent($parameters, $field, $field);
        }

        $paymentIntentData = $parameters['payment_intent_data'] ?? null;

        if (is_array($paymentIntentData) && array_is_list($paymentIntentData) === false) {
            foreach (self::PROHIBITED_PAYMENT_INTENT_FIELDS as $field) {
                $this->assertAbsent(
                    $paymentIntentData,
                    $field,
                    'payment_intent_data.' . $field,
                );
            }
        }

        $automaticTax = $parameters['automatic_tax'] ?? null;

        if (is_array($automaticTax) && array_is_list($automaticTax) === false) {
            $this->assertAbsent($automaticTax, 'liability', 'automatic_tax.liability');
        }

        $invoiceCreation = $parameters['invoice_creation'] ?? null;

        if (is_array($invoiceCreation) && array_is_list($invoiceCreation) === false) {
            $invoiceData = $invoiceCreation['invoice_data'] ?? null;

            if (is_array($invoiceData) && array_is_list($invoiceData) === false) {
                // Stripe can assign invoice branding and support details to a connected account, which is outside the one-merchant model.
                // https://docs.stripe.com/api/checkout/sessions/create?query=invoice_creation.invoice_data.issuer
                $this->assertAbsent(
                    $invoiceData,
                    'issuer',
                    'invoice_creation.invoice_data.issuer',
                );
            }
        }

        $paymentMethodOptions = $parameters['payment_method_options'] ?? null;

        if (is_array($paymentMethodOptions) && array_is_list($paymentMethodOptions) === false) {
            foreach ($paymentMethodOptions as $paymentMethod => $options) {
                if (is_array($options) && array_is_list($options) === false) {
                    foreach (self::PROHIBITED_PAYMENT_METHOD_OPTION_FIELDS as $field) {
                        $this->assertAbsent(
                            $options,
                            $field,
                            'payment_method_options.' . (string) $paymentMethod . '.' . $field,
                        );
                    }
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $parameters
     */
    private function validateMetadata(array $expected, array $parameters): void
    {
        $this->assertProtectedMetadata(
            $expected['metadata'] ?? null,
            $parameters['metadata'] ?? null,
            'metadata',
        );

        $expectedPaymentIntent = $expected['payment_intent_data'] ?? null;
        $paymentIntent = $parameters['payment_intent_data'] ?? null;

        if (
            is_array($expectedPaymentIntent) === false
            || array_is_list($expectedPaymentIntent)
            || is_array($paymentIntent) === false
            || array_is_list($paymentIntent)
        ) {
            throw new InvalidSessionRequestException(
                SessionRequestErrorCode::INVARIANT_VIOLATION,
                'payment_intent_data',
            );
        }

        $this->assertProtectedMetadata(
            $expectedPaymentIntent['metadata'] ?? null,
            $paymentIntent['metadata'] ?? null,
            'payment_intent_data.metadata',
        );
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $parameters
     */
    private function validateLineItems(array $expected, array $parameters): void
    {
        $expectedLines = $expected['line_items'] ?? null;
        $lines = $parameters['line_items'] ?? null;

        if (
            is_array($expectedLines) === false
            || array_is_list($expectedLines) === false
            || is_array($lines) === false
            || array_is_list($lines) === false
            || count($lines) !== count($expectedLines)
        ) {
            throw new InvalidSessionRequestException(SessionRequestErrorCode::INVARIANT_VIOLATION, 'line_items');
        }

        foreach ($expectedLines as $index => $expectedLine) {
            $line = $lines[$index] ?? null;
            $path = 'line_items.' . $index;

            if (is_array($expectedLine) === false || is_array($line) === false) {
                throw new InvalidSessionRequestException(SessionRequestErrorCode::INVARIANT_VIOLATION, $path);
            }

            /** @var array<string, mixed> $expectedLine */
            /** @var array<string, mixed> $line */
            $this->assertSame($expectedLine, $line, 'quantity', $path . '.quantity');
            $this->assertAbsent($line, 'adjustable_quantity', $path . '.adjustable_quantity');
            $this->assertProtectedMetadata(
                $expectedLine['metadata'] ?? null,
                $line['metadata'] ?? null,
                $path . '.metadata',
            );

            if (array_key_exists('price', $expectedLine)) {
                $this->assertSame($expectedLine, $line, 'price', $path . '.price');

                if (array_key_exists('price_data', $line)) {
                    throw new InvalidSessionRequestException(
                        SessionRequestErrorCode::INVARIANT_VIOLATION,
                        $path . '.price_data',
                    );
                }

                continue;
            }

            $expectedPrice = $expectedLine['price_data'] ?? null;
            $price = $line['price_data'] ?? null;

            if (is_array($expectedPrice) === false || is_array($price) === false) {
                throw new InvalidSessionRequestException(
                    SessionRequestErrorCode::INVARIANT_VIOLATION,
                    $path . '.price_data',
                );
            }

            /** @var array<string, mixed> $expectedPrice */
            /** @var array<string, mixed> $price */
            $this->assertSame($expectedPrice, $price, 'currency', $path . '.price_data.currency');
            $this->assertSame($expectedPrice, $price, 'unit_amount', $path . '.price_data.unit_amount');
            $this->assertAbsent($price, 'currency_options', $path . '.price_data.currency_options');
            $this->assertAbsent($price, 'recurring', $path . '.price_data.recurring');

            if (array_key_exists('price', $line)) {
                throw new InvalidSessionRequestException(SessionRequestErrorCode::INVARIANT_VIOLATION, $path . '.price');
            }
        }
    }

    /**
     * Keeps the quoted destination scope and option identities stable
     * while allowing trusted filters to customize supported customer-facing fields.
     *
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $parameters
     */
    private function validateShipping(array $expected, array $parameters): void
    {
        $expectedCollection = $expected['shipping_address_collection'] ?? null;
        $expectedOptions = $expected['shipping_options'] ?? null;

        if ($expectedCollection === null && $expectedOptions === null) {
            $this->assertAbsent(
                $parameters,
                'shipping_address_collection',
                'shipping_address_collection',
            );
            $this->assertAbsent($parameters, 'shipping_options', 'shipping_options');

            return;
        }

        $this->assertSame(
            $expected,
            $parameters,
            'shipping_address_collection',
        );
        $options = $parameters['shipping_options'] ?? null;

        if (
            is_array($expectedOptions) === false
            || array_is_list($expectedOptions) === false
            || is_array($options) === false
            || array_is_list($options) === false
            || count($options) !== count($expectedOptions)
        ) {
            throw new InvalidSessionRequestException(
                SessionRequestErrorCode::INVARIANT_VIOLATION,
                'shipping_options',
            );
        }

        foreach ($expectedOptions as $index => $expectedOption) {
            $option = $options[$index] ?? null;
            $path = 'shipping_options.' . $index;

            if (is_array($expectedOption) === false || is_array($option) === false) {
                throw new InvalidSessionRequestException(
                    SessionRequestErrorCode::INVARIANT_VIOLATION,
                    $path,
                );
            }

            $this->assertAbsent($option, 'shipping_rate', $path . '.shipping_rate');
            $expectedData = $expectedOption['shipping_rate_data'] ?? null;
            $data = $option['shipping_rate_data'] ?? null;

            if (is_array($expectedData) === false || is_array($data) === false) {
                throw new InvalidSessionRequestException(
                    SessionRequestErrorCode::INVARIANT_VIOLATION,
                    $path . '.shipping_rate_data',
                );
            }

            /** @var array<string, mixed> $expectedData */
            /** @var array<string, mixed> $data */
            // The later Session association expects one inline fixed-amount Rate per protected option identity; other Rate leaves stay Stripe-owned.
            $this->assertSame(
                $expectedData,
                $data,
                'type',
                $path . '.shipping_rate_data.type',
            );
            $this->validateShippingAmount(
                data: $data,
                expectedCurrency: $parameters['currency'] ?? null,
                path: $path . '.shipping_rate_data.fixed_amount',
            );
            $this->assertProtectedMetadata(
                $expectedData['metadata'] ?? null,
                $data['metadata'] ?? null,
                $path . '.shipping_rate_data.metadata',
            );
        }
    }

    /**
     * Protects the single-currency Order boundary, not Stripe's complete amount schema.
     *
     * Trusted filters can replace the quoted amount, so validation belongs to the final request.
     *
     * @param array<string, mixed> $data
     */
    private function validateShippingAmount(
        array $data,
        mixed $expectedCurrency,
        string $path,
    ): void {
        $amount = $data['fixed_amount'] ?? null;

        if (is_array($amount) === false || array_is_list($amount)) {
            $this->invalid($path);
        }

        $providerAmount = $amount['amount'] ?? null;
        $currency = $amount['currency'] ?? null;

        if (is_int($providerAmount) === false || $providerAmount < 0) {
            $this->invalid($path);
        }

        if (is_string($currency) === false || strtolower($currency) !== $currency) {
            $this->invalid($path);
        }

        if ($currency !== $expectedCurrency) {
            $this->invalid($path);
        }

        // The Order snapshot has one currency, so alternate amounts would escape its reconciliation contract.
        if (array_key_exists('currency_options', $amount)) {
            $this->invalid($path);
        }

        try {
            (new StripeCurrencyRegistry())->fromProviderAmount(
                $providerAmount,
                strtoupper($currency),
            );
        } catch (Throwable $error) {
            $this->invalid($path, $error);
        }
    }

    /**
     * Keep the request inside the types the canonical result snapshot can store.
     * Stripe remains responsible for every other custom-field constraint.
     *
     * @param array<string, mixed> $parameters
     */
    private function validateCustomFieldTypes(array $parameters): void
    {
        $customFields = $parameters['custom_fields'] ?? null;

        if (is_array($customFields) === false || array_is_list($customFields) === false) {
            return;
        }

        foreach ($customFields as $index => $customField) {
            if (is_array($customField) === false || array_is_list($customField)) {
                continue;
            }

            $type = $customField['type'] ?? null;

            if (is_string($type) && CustomFieldType::tryFrom($type) === null) {
                $this->invalid('custom_fields.' . $index . '.type');
            }
        }
    }

    private function assertProtectedMetadata(mixed $expected, mixed $actual, string $path): void
    {
        if (
            is_array($expected) === false
            || array_is_list($expected)
            || is_array($actual) === false
            || array_is_list($actual)
        ) {
            throw new InvalidSessionRequestException(SessionRequestErrorCode::INVARIANT_VIOLATION, $path);
        }

        foreach ($expected as $key => $value) {
            if (
                is_string($key)
                && str_starts_with($key, PluginMetadata::KEY_PREFIX)
                && ($actual[$key] ?? null) !== $value
            ) {
                throw new InvalidSessionRequestException(
                    SessionRequestErrorCode::INVARIANT_VIOLATION,
                    $path . '.' . $key,
                );
            }
        }

        foreach ($actual as $key => $value) {
            if (
                is_string($key)
                && str_starts_with($key, PluginMetadata::KEY_PREFIX)
                && array_key_exists($key, $expected) === false
            ) {
                throw new InvalidSessionRequestException(
                    SessionRequestErrorCode::PARAMETER_PROTECTED,
                    $path . '.' . $key,
                );
            }
        }
    }

    /** @param array<mixed, mixed> $values */
    private function validatePrivateMetadataLocations(array $values, string $path = ''): void
    {
        foreach ($values as $key => $value) {
            $key = (string) $key;
            $fieldPath = $path === '' ? $key : $path . '.' . $key;

            if (str_starts_with($key, PluginMetadata::KEY_PREFIX)) {
                $allowed = $path === 'metadata'
                    || $path === 'payment_intent_data.metadata'
                    || preg_match('/\Aline_items\.\d+\.metadata\z/D', $path) === 1
                    || preg_match('/\Ashipping_options\.\d+\.shipping_rate_data\.metadata\z/D', $path) === 1;

                if ($allowed === false) {
                    throw new InvalidSessionRequestException(
                        SessionRequestErrorCode::PARAMETER_PROTECTED,
                        $fieldPath,
                    );
                }
            }

            if (is_array($value)) {
                $this->validatePrivateMetadataLocations($value, $fieldPath);
            }
        }
    }

    /** @param array<mixed, mixed> $values */
    private function assertAbsent(array $values, string $field, string $path): void
    {
        if (array_key_exists($field, $values)) {
            throw new InvalidSessionRequestException(SessionRequestErrorCode::PARAMETER_PROTECTED, $path);
        }
    }

    private function invalid(string $path, ?Throwable $previous = null): never
    {
        throw new InvalidSessionRequestException(
            SessionRequestErrorCode::PARAMETER_INVALID,
            $path,
            $previous,
        );
    }

    /**
     * @param array<string, mixed> $expected
     * @param array<string, mixed> $actual
     */
    private function assertSame(
        array $expected,
        array $actual,
        string $field,
        ?string $path = null,
    ): void {
        if (
            array_key_exists($field, $expected) === false
            || array_key_exists($field, $actual) === false
            || $actual[$field] !== $expected[$field]
        ) {
            throw new InvalidSessionRequestException(
                SessionRequestErrorCode::INVARIANT_VIOLATION,
                $path ?? $field,
            );
        }
    }
}
