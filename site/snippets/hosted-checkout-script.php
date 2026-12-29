<script>
    document.addEventListener('submit', async event => {
        const checkoutForm = event.target.closest('[data-hosted-checkout]');

        if (!checkoutForm) {
            return;
        }

        // Development controls keep JSON and native form paths testable without disabling JavaScript.
        if (event.submitter?.dataset.checkoutTransport === 'html') {
            return;
        }

        event.preventDefault();

        const checkoutData = await submitCheckoutForm(checkoutForm);

        if (!checkoutData) {
            return;
        }

        if (checkoutData.uiMode !== 'hosted' || typeof checkoutData.redirectUrl !== 'string') {
            showCheckoutError(checkoutForm);
            return;
        }

        try {
            window.location.assign(checkoutData.redirectUrl);
        } catch {
            showCheckoutError(checkoutForm, 'Could not open Checkout. Try again on this page.');
        }
    });
</script>
