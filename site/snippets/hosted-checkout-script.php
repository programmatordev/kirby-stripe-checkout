<script>
    document.addEventListener('submit', async event => {
        const checkoutForm = event.target.closest('[data-hosted-checkout]');

        if (!checkoutForm) {
            return;
        }

        // Development controls keep JSON and native form paths testable without disabling JavaScript.
        if (event.submitter?.dataset.checkoutTransport !== 'json') {
            return;
        }

        event.preventDefault();

        const checkoutFieldset = checkoutForm.querySelector('fieldset');

        if (checkoutFieldset.disabled) {
            return;
        }

        try {
            const responsePayload = await submitCheckoutForm(checkoutForm);

            if (
                responsePayload.ok === true
                && responsePayload.data?.uiMode === 'hosted'
                && typeof responsePayload.data.redirectUrl === 'string'
            ) {
                window.location.assign(responsePayload.data.redirectUrl);

                return;
            }

            await showCheckoutError(checkoutForm, responsePayload.error);
        } catch {
            await showCheckoutError(checkoutForm);
        }

        checkoutFieldset.disabled = false;
        checkoutForm.removeAttribute('aria-busy');
    });
</script>
