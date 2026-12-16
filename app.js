document.querySelectorAll('.es-form').forEach((form) => {
    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (form.dataset.confirm && !window.confirm(form.dataset.confirm)) return;
        const output = form.querySelector('output');
        const fields = new FormData(form, event.submitter);
        output.textContent = '';
        let payload = Object.fromEntries(fields);
        if (form.hasAttribute('data-es-transport') && payload.needs_carpool === 'vehicle') {
            payload.action = 'join_vehicle';
        }
        if (payload.action === 'expense_split') {
            payload.included = fields.getAll('included');
        }
        if (form.hasAttribute('data-refund-confirmations')) {
            const decisions = {};
            form.querySelectorAll('[data-transfer-id]').forEach((choice) => {
                if (choice.checked !== choice.defaultChecked) {
                    decisions[choice.dataset.transferId] = choice.checked ? '1' : '0';
                }
            });
            if (!Object.keys(decisions).length) {
                output.textContent = 'Aucun changement à enregistrer.';
                return;
            }
            payload.decisions = decisions;
        }
        if (form.hasAttribute('data-attendance')) {
            const decisions = {};
            form.querySelectorAll('input[type="radio"]:checked').forEach((choice) => {
                if (!choice.defaultChecked) decisions[choice.name.slice('attendance_'.length)] = choice.value;
            });
            if (!Object.keys(decisions).length) {
                output.textContent = 'Aucun changement à enregistrer.';
                return;
            }
            payload = { action: payload.action, decisions };
        }
        if (event.submitter) event.submitter.disabled = true;
        const hasFile = [...fields.values()].some((value) => value instanceof File && value.name !== '');
        const headers = { 'X-WP-Nonce': ES.nonce };
        if (!hasFile) headers['Content-Type'] = 'application/json';

        try {
            const response = await fetch(ES.url, {
                method: 'POST',
                headers,
                body: hasFile ? fields : JSON.stringify(payload),
            });
            const result = await response.json();
            if (!response.ok) {
                const messages = {
                    'Attendance incomplete': 'Confirme la présence de chaque inscrit avant de calculer les remboursements.',
                    'Pending expenses': 'Valide ou refuse les dépenses en attente avant de continuer.',
                    'Remove vehicle first': 'Fais retirer ton véhicule validé avant d’annuler ton inscription.',
                    'Not allowed': 'Cette action n’est pas disponible pour ton compte à cette étape.',
                    'Invalid amount': 'Saisis un montant en euros supérieur à zéro, avec deux décimales au maximum.',
                };
                throw new Error(messages[result.message] || result.message);
            }
            if (form.dataset.returnTo) {
                const url = new URL(location.href);
                url.hash = form.dataset.returnTo;
                if (form.dataset.clearQuery) url.searchParams.delete(form.dataset.clearQuery);
                history.replaceState(null, '', url);
            }
            location.reload();
        } catch (error) {
            output.textContent = error.message || 'Impossible d’enregistrer cette action.';
            if (event.submitter) event.submitter.disabled = false;
        }
    });
});

document.querySelectorAll('[data-es-transport]').forEach((form) => {
    const vehicleFields = form.querySelector('#es-rsvp-vehicle-fields');
    if (!vehicleFields) return;
    const updateVehicleFields = () => {
        const driving = form.elements.namedItem('needs_carpool').value === 'vehicle';
        vehicleFields.hidden = !driving;
        vehicleFields.disabled = !driving;
    };
    form.addEventListener('change', updateVehicleFields);
    updateVehicleFields();
});

document.querySelectorAll('[data-es-saved-vehicle]').forEach((picker) => {
    picker.addEventListener('change', () => {
        const { name = '', seats = '' } = picker.selectedOptions[0].dataset;
        picker.form.elements.namedItem('name').value = name;
        picker.form.elements.namedItem('seats').value = seats === '' ? '' : Math.min(Number(seats), Number(picker.form.elements.namedItem('seats').max));
    });
});

document.querySelectorAll('[data-expense-editor]').forEach((button) => {
    const editor = document.getElementById(button.getAttribute('aria-controls'));
    if (!editor) return;
    const show = (open) => {
        editor.hidden = !open;
        button.setAttribute('aria-expanded', String(open));
        if (open) editor.querySelector('[name="title"]').focus();
        else button.focus();
    };
    button.addEventListener('click', () => show(editor.hidden));
    editor.querySelector('[data-expense-cancel]').addEventListener('click', () => {
        editor.querySelector('form').reset();
        show(false);
    });
});
