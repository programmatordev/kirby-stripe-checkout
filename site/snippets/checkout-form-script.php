<script>
    function updateDirectShippingField(shippingField, requiresShipping) {
        const shippingSelect = shippingField.querySelector('select');
        const showShippingCountry = requiresShipping && shippingSelect.options.length > 1;

        shippingField.dataset.directShipping = String(requiresShipping);
        shippingField.hidden = !showShippingCountry;
        shippingSelect.disabled = !showShippingCountry;
        shippingSelect.required = showShippingCountry;
    }

    async function refreshDirectCheckoutForm(checkoutForm, submissionFields) {
        const response = await fetch(window.location.href, { cache: 'no-store' });

        if (!response.ok) {
            return false;
        }

        const formSelector = checkoutForm.hasAttribute('data-embedded-checkout')
            ? '[data-embedded-checkout]'
            : '[data-hosted-checkout]';
        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
        const freshSubmissionFields = page.querySelector(`${formSelector} [data-direct-checkout-submission-fields]`);

        if (!freshSubmissionFields) {
            return false;
        }

        // Both forms keep the picker even with no destinations, so a refresh can restore it when a zone is added.
        const shippingField = checkoutForm.querySelector('[data-direct-shipping]');
        const shippingSelect = shippingField.querySelector('select');
        const freshShippingSelect = freshSubmissionFields.closest('form').querySelector('[data-direct-shipping] select');
        const selectedCountry = shippingSelect.value;
        const shippingCountryOptions = [...freshShippingSelect.options];

        shippingSelect.replaceChildren(...shippingCountryOptions);
        shippingSelect.value = shippingCountryOptions.some(option => option.value === selectedCountry) ? selectedCountry : '';
        // The freshly rendered form may have a different default variant from the shopper's current selection.
        updateDirectShippingField(shippingField, shippingField.dataset.directShipping === 'true');
        submissionFields.replaceWith(freshSubmissionFields);

        return true;
    }

    async function showCheckoutError(checkoutForm, error) {
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');
        const submissionFields = checkoutForm.querySelector('[data-direct-checkout-submission-fields]');
        const shippingErrorCodes = ['shipping.country_required', 'shipping.unavailable'];
        // A lost response may follow a successful submission. Keep the same form available for a deliberate retry.
        let message = typeof error?.message === 'string'
            ? error.message
            : 'Could not confirm whether Checkout started. Try again on this page with the same details.';

        if (submissionFields && shippingErrorCodes.includes(error?.code)) {
            // These quote rejections occur before Order or Stripe Session creation.
            const refreshed = await refreshDirectCheckoutForm(checkoutForm, submissionFields).catch(() => false);

            if (!refreshed) {
                message += ' Refresh this page before trying again.';
            }
        }

        checkoutError.textContent = message;
        checkoutError.hidden = false;
        checkoutError.focus();
    }
</script>
