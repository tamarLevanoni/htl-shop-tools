(function ($, config) {
    'use strict';

    const dialog = document.getElementById('th-lod-pickup-dialog');
    if (!dialog || !config) {
        return;
    }

    const search = dialog.querySelector('input[type="search"]');
    const status = dialog.querySelector('[role="status"]');
    const results = dialog.querySelector('.th-lod-pickup-results');
    const close = dialog.querySelector('.th-lod-pickup-close');
    const collator = new Intl.Collator('he');
    const choices = new Map();
    const widgetSelector = '.th-lod-pickup[data-cheetah-rate]';
    const cityLimit = 20;
    let catalogue;
    let active;
    let saving = false;

    function normalize(text) {
        return text.normalize('NFKD').toLocaleLowerCase('he')
            .replace(/[\u0591-\u05BD\u05BF-\u05C7]/g, '')
            .replace(/['"׳״]/g, '')
            .replace(/[^\p{L}\p{N}]+/gu, ' ').trim();
    }

    function choiceKey(widget) {
        return widget.dataset.cheetahPackage + ':' + widget.dataset.cheetahRate;
    }

    function restoreChoices() {
        for (const widget of document.querySelectorAll(widgetSelector)) {
            const choice = choices.get(choiceKey(widget));
            if (choice) {
                widget.querySelector('input[type="hidden"]').value = choice.id;
                widget.querySelector('.th-lod-pickup-choice').textContent = choice.description;
                widget.querySelector('.th-lod-pickup-trigger').textContent = 'שינוי נקודת איסוף';
            }
        }
    }

    async function getCatalogue() {
        if (!catalogue) {
            const url = new URL(config.catalogueUrl, window.location.href);
            url.searchParams.set('nonce', config.nonce);
            catalogue = fetch(url, { credentials: 'same-origin' })
                .then(async (response) => {
                    const result = await response.json();
                    if (!response.ok || !result.success || !Array.isArray(result.data)) {
                        throw new Error('Pickup catalogue unavailable');
                    }
                    const cities = new Map();
                    const pointCities = new Map();
                    for (const point of result.data) {
                        const key = normalize(point.city);
                        if (!key) {
                            continue;
                        }
                        if (!cities.has(key)) {
                            cities.set(key, { name: point.city, points: [] });
                        }
                        cities.get(key).points.push(point);
                        pointCities.set(point.id, key);
                    }
                    return { cities, pointCities };
                })
                .catch((error) => {
                    catalogue = undefined;
                    throw error;
                });
        }
        return catalogue;
    }

    function renderCities() {
        if (!active?.catalogue) {
            return;
        }
        const query = normalize(search.value);
        active.suggestions = [];
        results.replaceChildren();
        if (!query) {
            status.textContent = 'הקלידו שם יישוב כדי להציג אפשרויות.';
            return;
        }

        active.suggestions = [...active.catalogue.cities.keys()]
            .filter((key) => key.includes(query))
            .sort((left, right) => Number(right.startsWith(query)) - Number(left.startsWith(query))
                || collator.compare(left, right));
        if (!active.suggestions.length) {
            status.textContent = 'לא נמצאו יישובים מתאימים.';
            return;
        }
        status.textContent = active.suggestions.length > cityLimit ? 'המשיכו להקליד כדי לצמצם את הרשימה.' : 'בחרו יישוב.';
        for (const key of active.suggestions.slice(0, cityLimit)) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'th-lod-pickup-city';
            button.dataset.city = key;
            button.textContent = active.catalogue.cities.get(key).name;
            results.append(button);
        }
    }

    function showCity(key, focus = true) {
        const city = active?.catalogue?.cities.get(key);
        if (!city) {
            return;
        }
        active.suggestions = [];
        search.value = city.name;
        results.replaceChildren();
        status.textContent = city.points.length === 1
            ? 'נקודת איסוף אחת ביישוב ' + city.name
            : city.points.length + ' נקודות איסוף ביישוב ' + city.name;

        const points = [...city.points].sort((left, right) => collator.compare(left.name, right.name));
        for (const point of points) {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'th-lod-pickup-result';
            button.dataset.point = point.id;
            const title = document.createElement('strong');
            title.textContent = point.name;
            const detail = document.createElement('span');
            detail.textContent = [point.city, point.address].filter(Boolean).join(', ');
            button.append(title, detail);
            if (point.id === active.selectedId) {
                const selected = document.createElement('span');
                selected.className = 'th-lod-pickup-current';
                selected.textContent = 'הנקודה שנבחרה';
                button.append(selected);
            }
            results.append(button);
        }
        if (focus) {
            results.querySelector('button')?.focus();
        }
    }

    async function openPicker(widget, trigger) {
        const context = {
            trigger,
            widget,
            key: choiceKey(widget),
            selectedId: widget.querySelector('input[type="hidden"]').value,
            catalogue: null,
            suggestions: [],
        };
        active = context;
        search.value = '';
        search.disabled = true;
        results.replaceChildren();
        status.textContent = 'טוען נקודות איסוף…';
        dialog.showModal();
        close.focus();

        try {
            context.catalogue = await getCatalogue();
            if (active === context) {
                search.disabled = false;
                const savedCity = context.catalogue.pointCities.get(context.selectedId);
                if (savedCity) {
                    showCity(savedCity, false);
                } else {
                    renderCities();
                }
                if (document.activeElement === close) {
                    search.focus();
                }
            }
        } catch {
            if (active === context) {
                status.textContent = 'רשימת נקודות האיסוף אינה זמינה כרגע. סגרו את החלון ונסו שוב.';
            }
        }
    }

    async function commitPoint(pointId, button) {
        const context = active;
        if (!context || saving) {
            return;
        }

        saving = true;
        close.disabled = true;
        search.disabled = true;
        results.inert = true;
        status.textContent = 'שומר את נקודת האיסוף…';
        try {
            const payload = new URLSearchParams({
                nonce: config.nonce,
                rate: context.widget.dataset.cheetahRate,
                package: context.widget.dataset.cheetahPackage,
                point: pointId,
            });
            const response = await fetch(config.saveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                body: payload,
            });
            const result = await response.json();
            if (!response.ok || !result.success) {
                throw new Error(result.data?.message || 'לא הצלחנו לשמור את הבחירה. נסו שוב.');
            }

            choices.set(context.key, result.data);
            restoreChoices();
            dialog.close();
        } catch (error) {
            status.textContent = error instanceof SyntaxError
                ? 'לא הצלחנו לשמור את הבחירה. נסו שוב.'
                : error.message;
        } finally {
            saving = false;
            close.disabled = false;
            search.disabled = false;
            results.inert = false;
            if (dialog.open) {
                button.focus();
            }
        }
    }

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('.th-lod-pickup-trigger');
        const widget = trigger?.closest(widgetSelector);
        if (widget && !dialog.open) {
            openPicker(widget, trigger);
        }
    });
    close.addEventListener('click', () => dialog.close());
    dialog.addEventListener('keydown', (event) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            if (!saving) {
                dialog.close();
            }
        }
    });
    dialog.addEventListener('cancel', (event) => {
        if (saving) {
            event.preventDefault();
        }
    });
    dialog.addEventListener('close', () => {
        const previous = active;
        active = undefined;
        if (previous) {
            const trigger = previous.trigger.isConnected ? previous.trigger
                : [...document.querySelectorAll(widgetSelector)].find((widget) => choiceKey(widget) === previous.key)
                    ?.querySelector('.th-lod-pickup-trigger');
            trigger?.focus();
        }
    });
    search.addEventListener('input', renderCities);
    search.addEventListener('keydown', (event) => {
        if (event.key === 'ArrowDown') {
            const first = results.querySelector('button');
            if (first) {
                event.preventDefault();
                first.focus();
            }
        }
        if (event.key === 'Enter' && active?.suggestions.length) {
            const query = normalize(search.value);
            const city = active.suggestions.includes(query) ? query
                : active.suggestions.length === 1 ? active.suggestions[0] : '';
            if (city) {
                event.preventDefault();
                showCity(city);
            }
        }
    });
    results.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (button?.dataset.city) {
            showCity(button.dataset.city);
        } else if (button?.dataset.point) {
            commitPoint(button.dataset.point, button);
        }
    });
    $(document.body).on('updated_wc_div updated_cart_totals updated_checkout', restoreChoices);
})(jQuery, window.thLodCheetah);
