(() => {
    const menu = document.querySelector('.menu');
    menu?.addEventListener('click', () => {
        const open = document.querySelector('.header nav').classList.toggle('open');
        menu.setAttribute('aria-expanded', String(open));
    });

    const clock = new Intl.DateTimeFormat(undefined, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZoneName: 'short' });
    document.querySelectorAll('[data-local-time]').forEach((time) => {
        time.title = `Event time: ${time.textContent}`;
        time.textContent = clock.format(new Date(time.dateTime));
    });

    const slots = document.querySelector('[data-slots]');
    if (slots) {
        const add = document.querySelector('[data-add-slot]');
        const refresh = () => {
            const rows = [...slots.querySelectorAll('[data-slot]')];
            rows.forEach((row, index) => {
                row.querySelector('[data-slot-number]').textContent = index + 1;
                row.querySelectorAll('[name]').forEach((input) => { input.name = input.name.replace(/slots\[\d+\]/, `slots[${index}]`); });
                row.querySelector('[data-remove-slot]').hidden = rows.length === 1;
            });
            add.hidden = rows.length >= Number(slots.dataset.max);
        };
        add.addEventListener('click', () => {
            const row = slots.querySelector('[data-slot]').cloneNode(true);
            row.querySelectorAll('label:has(select)').forEach((label) => label.remove());
            slots.append(row);
            refresh();
            row.querySelector('input').focus();
        });
        slots.addEventListener('click', (event) => {
            if (!event.target.matches('[data-remove-slot]')) return;
            event.target.closest('[data-slot]').remove();
            refresh();
            add.focus();
        });
        refresh();
    }

    // Some simulators have their own channel and driver role. The server applies the same rule.
    const simulator = document.querySelector('[data-sets]');
    if (simulator) {
        const sets = JSON.parse(simulator.dataset.sets);
        const apply = () => document.querySelectorAll('[data-set-note]').forEach((note) => {
            const select = simulator.form.elements[note.dataset.setNote];
            const value = sets[simulator.value]?.[select.name];
            if (value) select.value = value;
            else if (select.disabled) select.value = '';
            select.disabled = Boolean(value);
            note.hidden = !value;
        });
        simulator.addEventListener('change', apply);
        apply();
    }

    // Picking a class means the driver can race. "Unavailable" has no classes.
    document.querySelectorAll('.team-answer').forEach((answer) => answer.addEventListener('change', ({ target }) => {
        const chosen = answer.querySelector('[type=radio]:checked')?.value;
        if (target.type === 'checkbox' && target.checked && (!chosen || chosen === 'unavailable')) {
            answer.querySelector('[value=available]').checked = true;
        } else if (target.type === 'radio' && chosen === 'unavailable') {
            answer.querySelectorAll('[type=checkbox]').forEach((box) => { box.checked = false; });
        }
    }));

    document.querySelectorAll('form[data-confirm]').forEach((form) => form.addEventListener('submit', (event) => {
        if (!window.confirm(form.dataset.confirm)) event.preventDefault();
    }));
})();
