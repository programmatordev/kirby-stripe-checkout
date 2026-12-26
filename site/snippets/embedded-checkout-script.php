<script>
    (() => {
        const checkoutForm = document.querySelector('[data-embedded-checkout]');
        const checkoutMount = document.querySelector('[data-embedded-checkout-mount]');

        if (!checkoutForm || !checkoutMount) {
            return;
        }

        const checkoutError = checkoutForm.querySelector('[data-checkout-error]');
        const checkoutFieldset = checkoutForm.querySelector('fieldset');

        const showError = async error => {
            await showCheckoutError(checkoutForm, error);
            checkoutMount.hidden = true;
            checkoutMount.removeAttribute('aria-busy');
            // A failed automatic resume must reveal the form because reloading loses the one-time result.
            checkoutFieldset.disabled = false;
            checkoutFieldset.hidden = false;
            checkoutForm.removeAttribute('aria-busy');
        };

        const fetchClientSecret = async formData => {
            let responsePayload;

            try {
                const response = await fetch(checkoutForm.action, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                    },
                    body: new URLSearchParams(formData),
                });
                responsePayload = await response.json();
            } catch (error) {
                await showError();

                throw error;
            }

            if (
                responsePayload.ok === true
                && responsePayload.data?.uiMode === 'embedded'
                && typeof responsePayload.data.clientSecret === 'string'
            ) {
                return responsePayload.data.clientSecret;
            }

            await showError(responsePayload.error);
            throw new Error('Embedded Checkout could not be initialized.');
        };

        const initialize = async event => {
            event.preventDefault();

            if (checkoutFieldset.disabled) {
                return;
            }

            // FormData excludes the fields once the fieldset is disabled.
            const formData = new FormData(checkoutForm);
            checkoutError.hidden = true;
            checkoutError.textContent = '';
            checkoutFieldset.disabled = true;
            checkoutForm.setAttribute('aria-busy', 'true');
            checkoutMount.setAttribute('aria-busy', 'true');

            try {
                // Resolve plugin validation before Stripe creates any embedded visual state.
                const clientSecret = await fetchClientSecret(formData);
                const stripe = Stripe(checkoutForm.dataset.publishableKey);
                const checkout = await stripe.createEmbeddedCheckoutPage({
                    fetchClientSecret: async () => clientSecret,
                });

                checkoutMount.hidden = false;
                checkout.mount('#embedded-checkout');
                checkoutFieldset.hidden = true;
                checkoutMount.removeAttribute('aria-busy');
                checkoutForm.removeAttribute('aria-busy');
            } catch {
                if (checkoutError.hidden) {
                    await showError({ message: 'Embedded Checkout is unavailable. Try again on this page.' });
                }
            }
        };

        // Keep the form disabled until the listener can request JSON. A native POST would receive HTTP 406.
        checkoutForm.addEventListener('submit', initialize);
        checkoutFieldset.disabled = false;

        if (checkoutForm.hasAttribute('data-embedded-checkout-resume')) {
            checkoutForm.requestSubmit();
        }
    })();
</script>
