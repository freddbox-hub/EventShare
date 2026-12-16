document.querySelectorAll('[data-fixed-fee]').forEach((option) => {
    const checkbox = option.querySelector('input[type="checkbox"]');
    const amount = option.querySelector('[data-fixed-fee-amount]');
    const input = amount.querySelector('input');
    const update = () => {
        input.disabled = !checkbox.checked;
        input.required = checkbox.checked && !input.readOnly;
    };
    checkbox.addEventListener('change', update);
    update();
});

document.querySelectorAll('.es-event-options').forEach((options) => {
    const checkbox = options.querySelector('input[type="checkbox"][name="es_mode"]');
    const limit = options.querySelector('[data-carpool-limit]');
    const capacity = limit.querySelector('input');
    const category = options.closest('form').querySelector('[name="es_category"]');
    const updateLimit = () => {
        limit.hidden = checkbox.checked;
        capacity.disabled = checkbox.checked;
    };
    checkbox.addEventListener('change', updateLimit);
    if (category && options.hasAttribute('data-category-default')) {
        category.addEventListener('change', () => {
            const defaults = category.selectedOptions[0].dataset;
            checkbox.checked = defaults.carpool === '1';
            capacity.value = defaults.capacity || '';
            options.querySelector('[name="es_guest_booking"]').checked = defaults.guests === '1';
            const expenses = options.querySelector('[name="es_share_expenses"]');
            if (expenses) {
                expenses.checked = defaults.expenses === '1';
            }
            const fixedFee = options.querySelector('[data-fixed-fee] input[type="checkbox"]');
            if (fixedFee) {
                fixedFee.checked = defaults.fixedFee === '1';
                fixedFee.dispatchEvent(new Event('change'));
            }
            updateLimit();
        });
    }
});
