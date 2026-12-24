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
