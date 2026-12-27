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

        const checkout = await submitCheckoutForm(checkoutForm);

        if (!checkout) {
            return;
        }

        if (checkout.uiMode !== 'hosted' || typeof checkout.redirectUrl !== 'string') {
            showCheckoutError(checkoutForm);
            return;
        }

        try {
            window.location.assign(checkout.redirectUrl);
        } catch {
            showCheckoutError(checkoutForm, 'Could not open Checkout. Try again on this page.');
        }
    });
</script>
