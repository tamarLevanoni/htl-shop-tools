(() => {
    const form = document.querySelector('[data-htl-print-batch]');
    if (!form) return;

    const checkboxes = [...form.elements].filter((input) => input.type === 'checkbox');
    const button = form.querySelector('button');
    const table = form.closest('.th-lod-cheetah-dashboard');

    function updatePrintButton() {
        button.disabled = !checkboxes.some((input) => input.checked);
    }

    table.addEventListener('change', updatePrintButton);
    updatePrintButton();
})();

(() => {
    const form = document.querySelector('[data-category-shipping]');
    if (!form) return;

    const selector = form.querySelector('[data-shipping-category]');
    const addButton = form.querySelector('[data-add-category-rule]');
    const list = form.querySelector('[data-category-rules]');
    const template = form.querySelector('[data-category-rule-template]');

    function updatePicker() {
        const added = new Set([...list.children].map((rule) => rule.dataset.categoryRule));
        for (const option of selector.options) {
            option.hidden = option.disabled = added.has(option.value);
        }
        addButton.disabled = !selector.value;
    }

    selector.addEventListener('change', updatePicker);
    addButton.addEventListener('click', () => {
        const option = selector.selectedOptions[0];
        if (!option?.value || option.disabled) return;

        const rule = template.content.firstElementChild.cloneNode(true);
        rule.dataset.categoryRule = option.value;
        rule.querySelector('[data-category-name]').textContent = option.textContent;
        for (const checkbox of rule.querySelectorAll('input[type="checkbox"]')) {
            checkbox.name = `${form.dataset.categoryShipping}[${option.value}][]`;
        }
        rule.open = true;
        list.append(rule);
        selector.value = '';
        updatePicker();
        rule.querySelector('summary').focus();
    });
    list.addEventListener('click', (event) => {
        const button = event.target.closest('[data-remove-category-rule]');
        if (!button) return;

        button.closest('[data-category-rule]').remove();
        updatePicker();
        selector.focus();
    });
    updatePicker();
})();
