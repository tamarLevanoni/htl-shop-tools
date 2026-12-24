(() => {
    const form = document.querySelector('[data-htl-logo]');
    if (!form) {
        return;
    }

    const id = form.elements.logo_id;
    const visible = form.elements.show_logo;
    const preview = form.querySelector('[data-htl-logo-preview]');
    const reset = form.querySelector('[data-htl-reset-logo]');
    const defaultUrl = reset.dataset.url;
    let picker;

    function update(attachmentId, url) {
        id.value = attachmentId;
        visible.value = url ? '1' : '0';
        preview.hidden = !url;
        if (url) {
            preview.src = url;
        }
    }

    form.querySelector('[data-htl-choose-logo]').addEventListener('click', () => {
        if (!picker) {
            picker = wp.media({ title: 'בחירת לוגו לתעודת אריזה', library: { type: 'image' }, multiple: false });
            picker.on('select', () => {
                const image = picker.state().get('selection').first().toJSON();
                update(image.id, image.sizes?.medium?.url || image.url);
            });
        }
        picker.open();
    });
    reset.addEventListener('click', () => update(0, defaultUrl));
    form.querySelector('[data-htl-remove-logo]').addEventListener('click', () => update(0, ''));
})();
