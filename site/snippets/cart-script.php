<script>
    (() => {
        // Development storefront only: keep the plugin's HTML renderer authoritative.
        const sidebar = document.querySelector('[data-cart-sidebar]');
        const feedback = sidebar.querySelector('[data-cart-feedback]');
        const refresh = sidebar.querySelector('[data-cart-refresh]');
        const mobile = window.matchMedia('(max-width: 60rem)');
        let busy = false;
        const cartView = () => sidebar.querySelector('[data-cart-view]');

        cartView().open = !mobile.matches || Boolean(cartView().querySelector('[role="alert"]'));
        mobile.addEventListener('change', () => { cartView().open = !mobile.matches; });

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
            if (!template.content.querySelector('[data-cart-view]')) throw new Error('No cart fragment');

            return template.content;
        };

        const readCheckoutPage = async () => {
            try {
                const response = await fetch(window.location.href, { cache: 'no-store' });
                return response.ok ? await readCartFragment(response) : null;
            } catch {
                return null;
            }
        };

        const syncCartCheckout = async (next, checkoutFieldset) => {
            const placeholder = next.querySelector('[data-cart-needs-checkout-page]');
            const revision = next.dataset.cartRevision;
            if (!revision) return next;

            // Keep the entire action, including its attempt token, when the Cart hasn't changed.
            if (checkoutFieldset?.form.elements.revision.value === revision) {
                placeholder?.replaceWith(checkoutFieldset.form);
                return next;
            }

            const embedded = checkoutFieldset?.form.hasAttribute('data-embedded-checkout');
            if (!placeholder && !embedded) return next;

            // Use the form and Cart from the same page GET so the action matches the displayed revision.
            const page = await readCheckoutPage();

            if (embedded) {
                const freshFields = page?.querySelector('[data-embedded-checkout="cart"] fieldset');
                if (freshFields) {
                    checkoutFieldset.replaceChildren(...freshFields.childNodes);
                    checkoutFieldset.hidden = false;
                    checkoutFieldset.disabled = false;
                    checkoutFieldset.form.querySelector('[data-checkout-error]').hidden = true;
                } else {
                    showCheckoutError(checkoutFieldset.form, 'Your cart changed. Review the cart to continue.', false);
                    checkoutFieldset.hidden = true;
                }
            }

            if (!page) return next;

            const pageCart = page.querySelector('[data-cart-view]');
            const operationError = next.querySelector('[data-cart-operation-error]');
            if (operationError) pageCart.querySelector('[data-cart-content]').prepend(operationError);

            // The page URL can still carry a result from a previous checkout submission.
            const checkoutError = pageCart.querySelector('[data-checkout-error]');
            if (checkoutError && !pageCart.querySelector('[data-hosted-checkout] fieldset:disabled')) {
                checkoutError.hidden = true;
            }

            return pageCart;
        };

        const request = async (form = null, submitter = null) => {
            // A blocked form can receive a new Cart revision. Leave a mounted Checkout alone.
            const checkoutForm = sidebar.querySelector('[data-hosted-checkout]')
                ?? document.querySelector('[data-embedded-checkout="cart"]:not([hidden])');
            if (busy || checkoutForm?.getAttribute('aria-busy') === 'true') return;

            const previous = cartView();
            const method = form?.dataset.cartMethod ?? 'GET';
            const successMessage = form?.dataset.cartSuccess;
            // Capture CSRF and the displayed revision before disabling fields;
            // FormData excludes controls inside a disabled fieldset.
            const body = form ? new URLSearchParams(new FormData(form)) : undefined;
            const active = document.activeElement;
            const restoreCartFocus = previous.contains(active);
            const action = form?.action;
            const checkoutFieldset = checkoutForm?.querySelector('fieldset');
            const enabledFieldsets = [...document.querySelectorAll('[data-cart-method] fieldset:enabled')];
            if (checkoutFieldset?.disabled === false) enabledFieldsets.push(checkoutFieldset);

            busy = true;
            enabledFieldsets.forEach(fieldset => { fieldset.disabled = true; });
            refresh.disabled = true;
            sidebar.setAttribute('aria-busy', 'true');
            feedback.textContent = method === 'GET' ? 'Refreshing cart…' : 'Updating cart…';

            try {
                let response = await fetch(action ?? previous.dataset.cartUrl, {
                    method,
                    headers: { Accept: 'text/html' },
                    body,
                });

                // A 204 means the write succeeded but rendering failed. Never repeat it.
                if (response.status === 204) {
                    response = await fetch(previous.dataset.cartUrl, { headers: { Accept: 'text/html' } });
                }

                const fragment = await readCartFragment(response);
                const next = await syncCartCheckout(fragment.querySelector('[data-cart-view]'), checkoutFieldset);

                next.open = previous.open || method === 'POST' || !response.ok;
                // Replace error fragments too: a 409 carries the current cart and fresh revision inputs, but must never trigger a write retry.
                previous.replaceWith(next);
                feedback.textContent = response.ok
                    ? (successMessage ?? { POST: 'Added to cart.', PATCH: 'Quantity updated.', DELETE: 'Cart updated.', GET: 'Cart refreshed.' }[method])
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
                // A network failure is ambiguous. Offer a read, not a mutation retry.
                feedback.textContent = 'Could not confirm the result. Refresh the cart before trying again.';
            } finally {
                // Keep stale Embedded fields disabled if the Cart is empty or the replacement form failed to load.
                for (const fieldset of enabledFieldsets) {
                    if (!fieldset.hidden) fieldset.disabled = false;
                }

                refresh.disabled = false;
                busy = false;
                sidebar.removeAttribute('aria-busy');
                if (!restoreCartFocus && submitter?.isConnected) {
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
        refresh.addEventListener('click', () => request());

        // The product form can render while Stripe.js is still loading. Enable it once Cart submissions are handled here.
        document.querySelectorAll('[data-cart-method="POST"] fieldset').forEach(fieldset => {
            fieldset.disabled = false;
        });
    })();
</script>
