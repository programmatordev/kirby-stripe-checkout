<script>
    (() => {
        // Development storefront only: keep the plugin's HTML renderer authoritative.
        const sidebar = document.querySelector('[data-cart-sidebar]');
        const feedback = sidebar.querySelector('[data-cart-feedback]');
        const mobile = window.matchMedia('(max-width: 60rem)');
        const addToCartFieldsets = document.querySelectorAll('[data-cart-method="POST"] fieldset');
        const cartView = () => sidebar.querySelector('[data-cart-view]');

        const updateCartVisibility = () => {
            const cart = cartView();
            cart.open = !mobile.matches || Boolean(cart.querySelector('[role="alert"]:not([hidden])'));
        };

        updateCartVisibility();
        mobile.addEventListener('change', updateCartVisibility);

        document.querySelectorAll('[data-open-cart]').forEach(link => {
            link.addEventListener('click', () => {
                cartView().open = true;
                cartView().querySelector('summary').focus();
            });
        });

        const readCartFragment = async response => {
            if (!response.headers.get('Content-Type')?.includes('text/html')) {
                throw new Error('No cart fragment');
            }

            const template = document.createElement('template');
            template.innerHTML = await response.text();
            const cart = template.content.querySelector('[data-cart-view]');
            if (!cart) throw new Error('No cart fragment');

            return cart;
        };

        const request = async (form, submitter) => {
            const previous = cartView();
            if (previous.inert || previous.querySelector('[data-hosted-checkout][aria-busy="true"]')) return;

            const method = form.dataset.cartMethod;
            const successMessage = form.dataset.cartSuccess;
            // FormData excludes controls inside a disabled fieldset.
            const body = new URLSearchParams(new FormData(form));
            const active = document.activeElement;
            const restoreCartFocus = previous.contains(active);
            const action = form.action;

            // The Embedded Checkout link can start a purchase before a pending Cart change is saved.
            previous.inert = true;
            addToCartFieldsets.forEach(fieldset => { fieldset.disabled = true; });
            sidebar.setAttribute('aria-busy', 'true');
            feedback.textContent = 'Updating cart…';

            try {
                let response = await fetch(action, {
                    method,
                    headers: { Accept: 'text/html' },
                    body,
                });

                // A 204 means the write succeeded but rendering failed. Never repeat it.
                if (response.status === 204) {
                    response = await fetch(previous.dataset.cartUrl, { headers: { Accept: 'text/html' } });
                }

                const next = await readCartFragment(response);
                next.open = previous.open || method === 'POST' || !response.ok;
                // Replace error fragments too: a 409 carries the current cart and fresh revision inputs, but must never trigger a write retry.
                previous.replaceWith(next);
                feedback.textContent = response.ok
                    ? (successMessage ?? { POST: 'Added to cart.', PATCH: 'Quantity updated.', DELETE: 'Cart updated.' }[method])
                    : response.status === 409
                        ? 'The cart changed in another tab. Review it before trying again.'
                        : 'Could not update the cart. Review the message above.';

                if (restoreCartFocus) {
                    // Replacement removes the focused element.
                    // If its item was deleted, return focus to the cart summary instead.
                    const replacementForm = [...next.querySelectorAll('form')].find(candidate =>
                        candidate.action === action && candidate.dataset.cartMethod === method);
                    const target = active?.name
                        ? replacementForm?.elements.namedItem(active.name)
                        : replacementForm?.querySelector('button');
                    (target ?? next.querySelector('summary')).focus({ preventScroll: true });
                }
                if (method === 'POST' && mobile.matches) {
                    sidebar.scrollIntoView({ block: 'start' });
                }
            } catch {
                feedback.textContent = 'Could not confirm the result. Reload the page to check your cart before trying again.';
            } finally {
                previous.inert = false;
                addToCartFieldsets.forEach(fieldset => { fieldset.disabled = false; });
                sidebar.removeAttribute('aria-busy');
                if (submitter?.isConnected) {
                    submitter.focus({ preventScroll: true });
                }
            }
        };

        // Delegation also handles forms introduced by later cart fragments.
        document.addEventListener('submit', event => {
            const form = event.target.closest('form[data-cart-method]');
            if (!form) return;
            event.preventDefault();
            request(form, event.submitter);
        });

        // The product form can render while Stripe.js is still loading. Enable it once Cart submissions are handled here.
        addToCartFieldsets.forEach(fieldset => { fieldset.disabled = false; });
    })();
</script>
