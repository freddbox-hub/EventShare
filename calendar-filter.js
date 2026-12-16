document.querySelectorAll('.es-cal-filter').forEach((form) => {
    const filters = form.querySelectorAll('select, input[type="checkbox"]');
    const submit = form.querySelector('button[type="submit"]');
    if (!filters.length || !submit) return;
    filters.forEach((filter) => filter.addEventListener('change', () => form.requestSubmit()));
    submit.hidden = true;
});
