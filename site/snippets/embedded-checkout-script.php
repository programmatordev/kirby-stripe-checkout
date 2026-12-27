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

        const fetchClientSecret = async () => {
            let responsePayload;

            try {
                responsePayload = await submitCheckoutForm(checkoutForm);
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

            checkoutMount.setAttribute('aria-busy', 'true');

            try {
                // Resolve plugin validation before Stripe creates any embedded visual state.
                const clientSecret = await fetchClientSecret();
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
