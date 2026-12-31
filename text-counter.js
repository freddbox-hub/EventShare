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

document.querySelectorAll('textarea[name="es_description"]').forEach(field => {
    const bar = document.createElement('div');
    bar.className = 'es-format';
    bar.setAttribute('role','group');
    bar.setAttribute('aria-label','Mise en forme de la description');
    const help = document.createElement('small');
    help.textContent = 'Sélectionne le texte puis choisis un style. Les marques seront remplacées à l’affichage. Tu peux ajouter plusieurs boutons.';
    field.closest('label').before(help,bar);
    function tool(label, prefix, suffix = prefix, link = false) {
        const button = document.createElement('button');
        button.type = 'button';
        button.textContent = label;
        button.addEventListener('click', () => {
            const start = field.selectionStart, end = field.selectionEnd;
            const selected = field.value.slice(start, end);
            let text = selected || 'texte', after = suffix;
            if (link) {
                text = selected || window.prompt('Libellé du ' + label.toLowerCase());
                if (!text) return;
                const url = window.prompt('Adresse complète du lien', 'https://');
                if (!url) return;
                if (!/^https?:\/\/[^\s]+$/i.test(url) || /[\]\n]/.test(text)) {
                    window.alert('Indique un libellé sur une ligne et une adresse HTTP ou HTTPS.');
                    return;
                }
                after = '](' + url.replaceAll(')', '%29') + ')';
            }
            if (!suffix && !link) text = '';
            field.focus();
            field.setRangeText(prefix + text + after, start, end, 'end');
            if (!selected && !link && text) field.setSelectionRange(start + prefix.length, start + prefix.length + text.length);
            field.dispatchEvent(new Event('input',{bubbles:true}));
        });
        bar.append(button);
        return button;
    }
    tool('Gras','**').style.fontWeight = 'bold';
    tool('Italique','~~').style.fontStyle = 'italic';
    tool('Souligné','__').style.textDecoration = 'underline';
    tool('Lien','[','',true);
    tool('Bouton','![','',true);
    for (const icon of ['📅','🕤','📍','💶','⚠️','👉','🎵','🥁']) tool(icon,icon,'');
});
