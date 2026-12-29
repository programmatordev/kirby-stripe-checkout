<script>
    (() => {
        const checkoutForm = document.querySelector('[data-embedded-checkout]');
        const checkoutMount = document.querySelector('[data-embedded-checkout-mount]');

        if (!checkoutForm || !checkoutMount) {
            return;
        }

        const initialize = async event => {
            event.preventDefault();

            const checkoutData = await submitCheckoutForm(checkoutForm);

            if (!checkoutData) {
                return;
            }

            if (checkoutData.uiMode !== 'embedded' || typeof checkoutData.clientSecret !== 'string') {
                showCheckoutError(checkoutForm);
                return;
            }

            checkoutMount.setAttribute('aria-busy', 'true');

            try {
                const stripe = Stripe(checkoutForm.dataset.publishableKey);
                const embeddedCheckout = await stripe.createEmbeddedCheckoutPage({
                    fetchClientSecret: async () => checkoutData.clientSecret,
                });

                checkoutMount.hidden = false;
                embeddedCheckout.mount('#embedded-checkout');
                checkoutForm.hidden = true;
                checkoutForm.removeAttribute('aria-busy');
            } catch {
                checkoutMount.hidden = true;
                showCheckoutError(checkoutForm, 'Embedded Checkout is unavailable. Try again on this page.');
            } finally {
                checkoutMount.removeAttribute('aria-busy');
            }
        };

        // Keep the form disabled until the listener can request JSON. A native POST would receive HTTP 406.
        checkoutForm.addEventListener('submit', initialize);
        checkoutForm.querySelector('fieldset').disabled = false;

        // Opening the Cart checkout page starts a purchase. A verified return resumes one, even for Direct Checkout.
        if (checkoutForm.dataset.embeddedCheckout === 'auto') {
            checkoutForm.requestSubmit();
        }
    })();
</script>
