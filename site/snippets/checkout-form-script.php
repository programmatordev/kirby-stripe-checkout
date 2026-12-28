<script>
    async function submitCheckoutForm(checkoutForm) {
        const checkoutFieldset = checkoutForm.querySelector('fieldset');

        if (checkoutFieldset.disabled) {
            return null;
        }

        // FormData excludes controls inside a disabled fieldset.
        const body = new URLSearchParams(new FormData(checkoutForm));
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');

        checkoutError.hidden = true;
        checkoutError.textContent = '';
        checkoutFieldset.disabled = true;
        checkoutForm.setAttribute('aria-busy', 'true');

        let responsePayload;

        try {
            const response = await fetch(checkoutForm.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                body,
            });
            responsePayload = await response.json();
        } catch {
            showCheckoutError(checkoutForm);
            return null;
        }

        // Even a successful submission can replace the token before a redirect or mount fails.
        for (const [name, value] of Object.entries(responsePayload?.submissionData ?? {})) {
            checkoutForm.elements.namedItem(name).value = value;
        }

        if (responsePayload?.ok !== true || !responsePayload.data) {
            showCheckoutError(checkoutForm, responsePayload?.error?.message, responsePayload?.canSubmit);
            return null;
        }

        return responsePayload.data;
    }

    function showCheckoutError(checkoutForm, message, canSubmit) {
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');
        const checkoutFieldset = checkoutForm.querySelector('fieldset');

        checkoutForm.removeAttribute('aria-busy');
        // A non-retryable error can still allow the shopper to correct the form.
        checkoutFieldset.disabled = canSubmit === false;

        // Automatic Embedded Checkout hides the retry button until a submission fails.
        if (!checkoutFieldset.disabled) {
            checkoutFieldset.hidden = false;
        }

        // The server may have accepted a changed selection even if its new token never arrived.
        checkoutError.textContent = message ?? 'Could not confirm whether Checkout started. Review your order before continuing.';
        checkoutError.hidden = false;
        checkoutError.focus();
    }
</script>
