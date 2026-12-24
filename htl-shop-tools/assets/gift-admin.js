(() => {
    const editor = document.querySelector('[data-htl-gift-editor]');
    if (editor) {
        let nextKey = Date.now();
        const targets = editor.querySelector('[data-htl-target-list]');
        const fields = editor.querySelector('[data-htl-field-list]');

        function syncTargets() {
            const options = [...targets.querySelectorAll('[data-htl-target-label]')].map((input) => (
                [input.dataset.htlTargetLabel, input.value.trim() || 'יעד חדש']
            ));
            for (const group of fields.querySelectorAll('[data-htl-audience]')) {
                const selected = new Set([...group.querySelectorAll('input:checked')].map((input) => input.value));
                const fieldName = group.dataset.htlAudience;
                group.replaceChildren(...options.map(([id, title]) => {
                    const label = document.createElement('label');
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.name = fieldName;
                    checkbox.value = id;
                    checkbox.checked = selected.has(id);
                    label.append(checkbox, ' ' + title);
                    return label;
                }));
            }
        }

        editor.addEventListener('click', (event) => {
            const control = event.target.closest('button');
            if (!control) return;
            const kind = control.dataset.htlAdd;
            if (kind) {
                const list = kind === 'field' ? fields : targets;
                const template = editor.querySelector(`[data-htl-${kind}-template]`);
                list.insertAdjacentHTML('beforeend', template.innerHTML.replaceAll('__key__', kind + '_' + ++nextKey));
                syncTargets();
                list.lastElementChild.querySelector('input').focus();
                return;
            }

            const row = control.closest('[data-htl-row]');
            if (!row) return;
            if (control.hasAttribute('data-htl-remove')) {
                row.remove();
                syncTargets();
            } else if (control.hasAttribute('data-htl-up') && row.previousElementSibling) {
                row.previousElementSibling.before(row);
                control.focus();
            } else if (control.hasAttribute('data-htl-down') && row.nextElementSibling) {
                row.nextElementSibling.after(row);
                control.focus();
            }
        });

        targets.addEventListener('change', syncTargets);
    }
})();
