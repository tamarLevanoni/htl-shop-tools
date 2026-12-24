(() => {
    for (const form of document.querySelectorAll('[data-htl-gift]')) {
        const fields = [...form.querySelectorAll('[data-htl-field]')].map((label) => ({
            label,
            control: label.querySelector('input, textarea'),
            targets: label.dataset.htlField.split(' ').filter(Boolean),
            required: label.dataset.required === '1',
        }));

        function updateFields() {
            const target = form.querySelector('[data-htl-target]:checked')?.value;
            for (const { label, control, targets, required } of fields) {
                const visible = targets.length === 0 || targets.includes(target);
                label.hidden = !visible;
                control.disabled = !visible;
                control.required = visible && required;
            }
        }

        form.addEventListener('change', (event) => {
            if (event.target.matches('[data-htl-target]')) {
                updateFields();
            }
        });

        updateFields();
    }
})();
