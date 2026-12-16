document.querySelectorAll('[data-es-maps-search]').forEach((link) => {
    const form = link.closest('form');
    const place = form.elements.namedItem('es_place');
    const details = form.elements.namedItem('es_details');
    const updateLink = () => {
        const query = [details.value.trim(), place.value.trim()].filter(Boolean).join(', ');
        link.href = query
            ? 'https://www.google.com/maps/search/?api=1&query=' + encodeURIComponent(query)
            : 'https://www.google.com/maps';
    };
    form.addEventListener('input', updateLink);
    link.addEventListener('focus', updateLink);
    updateLink();
});
