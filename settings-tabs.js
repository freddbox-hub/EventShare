(() => {
    const form = document.getElementById('es-settings');
    if (!form) return;
    const panels = form.querySelectorAll('[data-es-panel]');
    const show = index => panels.forEach(panel => panel.hidden = panel.dataset.esPanel !== index);
    show(form.dataset.tab);
    form.addEventListener('invalid', event => {
        const panel = event.target.closest('[data-es-panel]');
        if (panel) show(panel.dataset.esPanel);
    }, true);
    let dirty = false;
    form.addEventListener('input', () => dirty = true);
    form.addEventListener('submit', () => dirty = false);
    window.addEventListener('beforeunload', event => {
        if (dirty) {
            event.preventDefault();
            event.returnValue = '';
        }
    });
})();
