<script>
    async function submitCheckoutForm(checkoutForm) {
        // FormData excludes controls inside a disabled fieldset.
        const body = new URLSearchParams(new FormData(checkoutForm));
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');

        checkoutError.hidden = true;
        checkoutError.textContent = '';
        checkoutForm.querySelector('fieldset').disabled = true;
        checkoutForm.setAttribute('aria-busy', 'true');

        const response = await fetch(checkoutForm.action, {
            method: 'POST',
            headers: { Accept: 'application/json' },
            body,
        });
        const responsePayload = await response.json();

        // Even a successful submission can replace the token before a redirect or mount fails.
        for (const [name, value] of Object.entries(responsePayload.submissionData ?? {})) {
            checkoutForm.elements.namedItem(name).value = value;
        }

        return responsePayload;
    }

    function showCheckoutError(checkoutForm, error) {
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');

        // A lost response may follow a successful submission. Keep the same form available for a deliberate retry.
        checkoutError.textContent = typeof error?.message === 'string'
            ? error.message
            : 'Could not confirm whether Checkout started. Try again on this page with the same details.';
        checkoutError.hidden = false;
        checkoutError.focus();
    }
</script>
