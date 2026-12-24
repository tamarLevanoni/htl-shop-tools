(function (config) {
    'use strict';

    const dashboard = document.getElementById('th-lod-cheetah-dashboard');
    const feedback = document.getElementById('th-lod-dashboard-feedback');
    if (!dashboard || !feedback || !config) {
        return;
    }

    const chooser = document.getElementById('th-lod-label-sheet');
    const selectAll = document.getElementById('th-lod-select-orders');
    const checkboxes = [...dashboard.querySelectorAll('.th-lod-dashboard-order')];
    let busy = false;
    let lastLabelUrl;

    selectAll.addEventListener('change', () => {
        for (const checkbox of checkboxes) {
            checkbox.checked = selectAll.checked;
        }
        selectAll.indeterminate = false;
    });
    for (const checkbox of checkboxes) {
        checkbox.addEventListener('change', () => {
            const selected = checkboxes.filter((item) => item.checked).length;
            selectAll.checked = selected === checkboxes.length;
            selectAll.indeterminate = selected > 0 && selected < checkboxes.length;
        });
    }

    function rowData(row) {
        return { row, id: row.dataset.orderId, number: row.dataset.orderNumber };
    }

    function report(summary, failures = [], printUrl, linkText = 'פתיחת המסמכים להדפסה ידנית') {
        feedback.replaceChildren();
        const line = document.createElement('p');
        line.textContent = summary;
        feedback.append(line);
        if (printUrl) {
            const link = document.createElement('a');
            link.href = printUrl;
            link.target = '_blank';
            link.rel = 'noopener';
            link.textContent = linkText;
            feedback.append(link);
        }
        if (failures.length) {
            const list = document.createElement('ul');
            for (const failure of failures) {
                const item = document.createElement('li');
                item.textContent = (failure.number ? 'הזמנה ' + failure.number + ' · ' : '') + failure.message;
                list.append(item);
            }
            feedback.append(list);
        }
    }

    function setBusy(value) {
        busy = value;
        for (const button of dashboard.querySelectorAll('[data-cheetah-action]')) {
            button.disabled = value;
        }
    }

    async function request(operation, params) {
        const body = new URLSearchParams({ action: config.action, nonce: config.nonce, operation });
        for (const [key, value] of params) {
            body.append(key, value);
        }
        const response = await fetch(config.url, { method: 'POST', body, credentials: 'same-origin', cache: 'no-store' });
        if (operation === 'label' && response.ok && response.headers.get('content-type')?.includes('application/pdf')) {
            return new Uint8Array(await response.arrayBuffer());
        }
        const result = await response.json().catch(() => null);
        if (!response.ok || !result?.success) {
            throw new Error(result?.data?.message || 'השרת לא השלים את הבקשה.');
        }
        return result.data;
    }

    async function processRows(rows, work) {
        let next = 0;
        const finished = [];
        const failures = [];
        const workers = Array.from({ length: Math.min(rows.length, 2) }, async () => {
            while (next < rows.length) {
                const index = next++;
                const item = rows[index];
                try {
                    const result = await work(item);
                    finished[index] = result;
                } catch (error) {
                    failures[index] = { number: item.number, message: error.message };
                }
            }
        });
        await Promise.all(workers);
        return { finished: finished.filter(Boolean), failures: failures.filter(Boolean) };
    }

    async function refresh(rows) {
        report('בודק סטטוסים מול צ׳יטה…');
        const result = await processRows(rows, async (item) => {
            const state = await request('status', [['id', item.id]]);
            item.row.querySelector('[data-cheetah-status]').textContent = state.label;
            item.row.querySelector('[data-cheetah-cancelled]').hidden = !state.cancelled;
            item.row.querySelector('[data-cheetah-checked]').textContent = state.checked;
            item.row.querySelector('[data-order-status]').textContent = state.order_status;
            return true;
        });
        report('רועננו ' + result.finished.length + ' מתוך ' + rows.length + ' הזמנות.', result.failures);
    }

    async function markHandoff(rows) {
        report('מעדכן את ההזמנות שנמסרו לנקודת השירות…');
        const result = await processRows(rows, async (item) => {
            const state = await request('handoff', [['id', item.id]]);
            item.row.querySelector('[data-order-status]').textContent = state.order_status;
            return state;
        });
        const changed = result.finished.filter((state) => state.changed).length;
        const alreadyMarked = result.finished.length - changed;
        const alreadyMarkedText = alreadyMarked ? ' כבר היו מסומנות: ' + alreadyMarked + '.' : '';
        report('סומנו כהועברו למשלוח ' + changed + ' מתוך ' + rows.length + ' הזמנות.' + alreadyMarkedText, result.failures);
    }

    function openPrintWindow(title, message) {
        const popup = window.open('', '_blank');
        if (popup) {
            popup.opener = null;
            popup.document.title = title;
            popup.document.documentElement.lang = 'he';
            popup.document.documentElement.dir = 'rtl';
            popup.document.body.textContent = message;
        }
        return popup;
    }

    async function fetchLabels(rows, options) {
        const result = await processRows(rows, async (row) => ({ ...row, bytes: await request('label', [['id', row.id]]) }));
        const sheet = await window.thLodCheetahLabelSheet.makeLabelSheet(result.finished, options, window.PDFLib);
        return { pdf: sheet.pdf, failures: result.failures.concat(sheet.errors) };
    }

    function chooseSheet() {
        return new Promise((resolve) => {
            const form = chooser.querySelector('form');
            let popup;
            const preparePrint = (event) => {
                if (event.submitter?.value === 'print') {
                    popup = openPrintWindow('מדבקות צ׳יטה להדפסה', 'מכין דף מדבקות להדפסה…');
                }
            };
            chooser.returnValue = '';
            form.addEventListener('submit', preparePrint);
            chooser.addEventListener('close', () => {
                form.removeEventListener('submit', preparePrint);
                if (chooser.returnValue !== 'print') {
                    resolve(null);
                    return;
                }
                const fields = new FormData(form);
                resolve({
                    position: Number(fields.get('position')),
                    offsetX: Number(fields.get('offset_x')),
                    offsetY: Number(fields.get('offset_y')),
                    popup,
                });
            }, { once: true });
            chooser.showModal();
        });
    }

    async function printSelectedLabels(rows, options) {
        report('מכין דף מדבקות להדפסה…');
        const { pdf, failures } = await fetchLabels(rows, options);
        if (!pdf) {
            options.popup?.close();
            report('אין מדבקות זמינות להדפסה בבחירה הזו.', failures);
            return;
        }

        // The native PDF preview prints the vector barcodes and exact A4 dimensions.
        if (lastLabelUrl) {
            URL.revokeObjectURL(lastLabelUrl);
        }
        lastLabelUrl = URL.createObjectURL(new Blob([pdf], { type: 'application/pdf' }));
        const opened = options.popup && !options.popup.closed;
        if (opened) {
            options.popup.location.replace(lastLabelUrl);
        }
        report(opened ? 'דף המדבקות נפתח בכרטיסייה חדשה. לחצי על סמל ההדפסה ובחרי גודל בפועל 100%.'
            : 'פתחי את דף המדבקות בכרטיסייה חדשה והדפיסי בגודל בפועל 100%.',
        failures, lastLabelUrl, 'פתיחת מדבקות A4 להדפסה');
    }

    dashboard.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-cheetah-action]');
        if (!button || busy) {
            return;
        }
        const action = button.dataset.cheetahAction;
        const rows = action === 'refresh-one' ? [rowData(button.closest('tr'))]
            : checkboxes.filter((checkbox) => checkbox.checked).map((checkbox) => rowData(checkbox.closest('tr')));
        if (!rows.length) {
            report('יש לבחור הזמנה אחת לפחות.');
            return;
        }
        setBusy(true);
        let popup;
        try {
            if (action === 'refresh' || action === 'refresh-one') {
                await refresh(rows);
            } else if (action === 'handoff') {
                await markHandoff(rows);
            } else {
                const options = await chooseSheet();
                if (options) {
                    popup = options.popup;
                    await printSelectedLabels(rows, options);
                }
            }
        } catch (error) {
            popup?.close();
            report(error.message);
        } finally {
            setBusy(false);
        }
    });
})(window.thLodCheetahDashboard);
