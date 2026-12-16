const meetingClockTriggers = document.querySelectorAll('[data-clock-input]');
if (meetingClockTriggers.length && typeof HTMLDialogElement !== 'undefined') {
    const clock = document.createElement('dialog');
    clock.className = 'es-meeting-clock';
    clock.setAttribute('aria-labelledby', 'es-meeting-clock-title');
    clock.innerHTML = '<header><h2 id="es-meeting-clock-title" tabindex="-1"></h2><output aria-live="polite"></output></header>' +
        '<div class="es-clock-face"></div><footer><button type="button" data-clock-back>Retour aux heures</button>' +
        '<button type="button" data-clock-cancel>Annuler</button></footer>';
    document.body.append(clock);

    const title = clock.querySelector('h2');
    const display = clock.querySelector('output');
    const face = clock.querySelector('.es-clock-face');
    const back = clock.querySelector('[data-clock-back]');
    let input;
    let trigger;
    let selectedHour;
    const pad = (value) => String(value).padStart(2, '0');

    function draw(isMinutes) {
        title.textContent = isMinutes ? 'Choisir les minutes' : 'Choisir l’heure';
        display.textContent = isMinutes ? pad(selectedHour) + ' h —' : (input.value ? input.value.replace(':', ' h ') : '— h —');
        back.hidden = !isMinutes;
        face.replaceChildren();
        face.classList.toggle('es-clock-hours', !isMinutes);
        const ticks = isMinutes ? [0, 15, 30, 45] : Array.from({ length: 24 }, (_, i) => (i + 1) % 24);
        for (const tick of ticks) {
            const button = document.createElement('button');
            button.type = 'button';
            button.textContent = pad(tick);
            button.setAttribute('aria-label', pad(tick) + (isMinutes ? ' minutes' : ' heures'));
            const angle = (isMinutes ? tick / 60 : tick / 12) * Math.PI * 2;
            const inner = !isMinutes && (tick === 0 || tick > 12);
            const radius = isMinutes ? 33 : (inner ? 26 : 42);
            button.style.left = (50 + Math.sin(angle) * radius) + '%';
            button.style.top = (50 - Math.cos(angle) * radius) + '%';
            if (inner) button.classList.add('es-clock-inner');
            if (!isMinutes && tick === selectedHour) button.classList.add('es-clock-selected');
            button.addEventListener('click', () => {
                if (!isMinutes) {
                    selectedHour = tick;
                    draw(true);
                    title.focus();
                    return;
                }
                input.value = pad(selectedHour) + ':' + pad(tick);
                input.dispatchEvent(new Event('change', { bubbles: true }));
                clock.close();
            });
            face.append(button);
        }
    }

    back.addEventListener('click', () => { draw(false); title.focus(); });
    clock.querySelector('[data-clock-cancel]').addEventListener('click', () => clock.close());
    clock.addEventListener('close', () => trigger?.focus());
    meetingClockTriggers.forEach((button) => {
        button.hidden = false;
        button.addEventListener('click', () => {
            trigger = button;
            input = document.getElementById(button.dataset.clockInput);
            selectedHour = input.value ? Number(input.value.slice(0, 2)) : null;
            (button.closest('.es-trip, .es-calendar') || document.body).append(clock);
            draw(false);
            clock.showModal();
            title.focus();
        });
    });
}
