<script>
    (() => {
        const product = document.currentScript.closest('[data-product-detail]');
        const selects = [...product.querySelectorAll('[data-option-id]')];

        if (!selects.length) {
            return;
        }

        const variants = JSON.parse(product.dataset.variants);
        const options = Object.fromEntries(selects.map(select => [select.dataset.optionId, select.value]));
        const updateVariantPresentation = () => {
            // Both forms share the price and shipping summary. Saved retries have no editable options.
            for (const select of selects) {
                select.value = options[select.dataset.optionId];
            }

            const variant = variants.find(candidate =>
                Object.entries(options).every(([id, value]) => candidate.options[id] === value));
            const unavailable = !variant?.canSubmit;

            // Display-only matching. Prices and availability are resolved again on Cart addition or Checkout submission.
            product.querySelectorAll('[data-product-selection] [data-product-submit]').forEach(button => {
                button.disabled = unavailable;
            });
            product.querySelectorAll('[data-variant-status]').forEach(status => {
                status.dataset.unavailable = String(unavailable);
                if (!variant) {
                    status.textContent = 'This combination is unavailable. Try another option.';
                } else if (unavailable) {
                    status.textContent = 'Price unavailable.';
                } else {
                    status.textContent = variant.price === null
                        ? 'Price will be checked when you continue.'
                        : 'This combination is available.';
                }
            });
            product.querySelector('[data-product-price]').textContent = variant?.price ?? 'Price unavailable';
            product.querySelector('[data-product-shipping]').textContent = variant
                ? (variant.requiresShipping ? 'Shipping required' : 'No shipping required')
                : 'Choose an available combination';
            product.querySelector('[data-product-sku]').textContent = variant?.sku ?? 'Not set';

            const shippingField = product.querySelector('[data-direct-shipping]');

            if (shippingField) {
                const shippingSelect = shippingField.querySelector('select');
                const requiresShipping = variant?.requiresShipping === true;

                shippingField.hidden = !requiresShipping;
                shippingSelect.disabled = !requiresShipping;
                shippingSelect.required = requiresShipping;
            }
        };

        selects.forEach(select => {
            select.addEventListener('change', () => {
                options[select.dataset.optionId] = select.value;
                updateVariantPresentation();
            });
        });
        updateVariantPresentation();
    })();
</script>
