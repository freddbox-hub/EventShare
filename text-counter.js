document.querySelectorAll('textarea[data-es-text-limit]').forEach((field) => {
    const counter = document.getElementById(field.getAttribute('aria-describedby'));
    const limit = Number(field.dataset.esTextLimit);
    const update = () => {
        const length = Array.from(field.value).length;
        const overLimit = length > limit;
        const unchanged = field.hasAttribute('data-es-allow-unchanged') && field.value === field.defaultValue;
        counter.textContent = `${length} / ${limit} caractères`;
        if (overLimit) {
            counter.textContent += unchanged ? ' · Raccourcis le texte si tu le modifies.' : ' · Limite dépassée.';
        }
        field.setCustomValidity(overLimit && !unchanged ? `Limite de ${limit} caractères dépassée.` : '');
    };
    field.addEventListener('input', update);
    update();
});
