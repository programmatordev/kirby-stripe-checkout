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
        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');

        if (checkoutFieldset.disabled) {
            return;
        }

        const formData = new FormData(checkoutForm);

        checkoutError.hidden = true;
        checkoutError.textContent = '';
        checkoutFieldset.disabled = true;
        checkoutForm.setAttribute('aria-busy', 'true');

        try {
            const response = await fetch(checkoutForm.action, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                },
                body: new URLSearchParams(formData),
            });
            const responsePayload = await response.json();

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
            // A network failure may follow an accepted mutation, so never repeat the submission automatically.
            await showCheckoutError(checkoutForm, {
                message: 'Could not confirm whether Checkout started. Refresh this page before trying again.',
            });
        }

        checkoutFieldset.disabled = false;
        checkoutForm.removeAttribute('aria-busy');
    });
</script>
