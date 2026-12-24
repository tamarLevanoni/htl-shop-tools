'use strict';

const checkoutSelector = 'form[name="checkout"], form.woocommerce-checkout, form.checkout';
const shippingSelector = '[name^="shipping_method["], [name="shipping_method"]';
const original = new WeakMap();

function updateField(form, name, mode) {
	const input = form.elements.namedItem(name);
	const row = form.querySelector('#' + name + '_field') || input?.closest?.('.form-row');
	const label = row?.querySelector('label');
	if (!label || !input) return;
	const baseMode = input.getAttribute('data-htl-base-mode');
	const renderedMode = input.getAttribute('data-htl-rendered-mode');
	if (!mode && baseMode && baseMode !== renderedMode) mode = baseMode;

	let state = original.get(input);
	if (!state && !mode) return;

	if (!state) {
		const marker = document.createElement('span');
		state = {
			requiredClass: row.classList.contains('validate-required'),
			nativeRequired: input.required,
			ariaRequired: input.getAttribute('aria-required'),
			markers: new WeakMap(),
			marker
		};
		original.set(input, state);
	}

	const required = mode === 'required';
	row.classList.toggle('validate-required', mode ? required : state.requiredClass);
	input.required = mode ? required : state.nativeRequired;
	const ariaRequired = mode ? (required ? 'true' : null) : state.ariaRequired;
	if (ariaRequired === null) input.removeAttribute('aria-required');
	else input.setAttribute('aria-required', ariaRequired);

	for (const element of label.querySelectorAll('.required, .optional')) {
		if (element === state.marker) continue;
		if (!state.markers.has(element)) {
			state.markers.set(element, {
				style: element.style.getPropertyValue('display'),
				priority: element.style.getPropertyPriority('display')
			});
		}
		const item = state.markers.get(element);
		element.style.setProperty('display', mode ? 'none' : item.style, mode ? 'important' : item.priority);
	}
	if (state.marker.parentNode !== label) label.append(state.marker);
	state.marker.className = required ? 'required' : 'optional';
	state.marker.style.setProperty('display', mode ? 'inline' : 'none', 'important');
	const text = mode ? (required ? ' *' : ' (רשות)') : '';
	if (state.marker.textContent !== text) state.marker.textContent = text;
}

function refresh(form) {
	const selected = Array.from(form.elements)
		.filter(control => !control.disabled && control.matches(shippingSelector) &&
			control.matches('select, input[type="hidden"], input:checked') && control.value)
		.map(control => control.value);

	for (const [name, fieldRules] of Object.entries(rules)) {
		const modes = selected.map(rate => fieldRules[rate] ?? fieldRules[rate.replace(/:th_lod_pickup$/, '')] ?? '');
		const mode = modes.includes('required') ? 'required' :
			(modes.length && modes.every(value => value === 'optional') ? 'optional' : '');
		updateField(form, name, mode);
	}
}

function initialize() {
	for (const form of document.querySelectorAll(checkoutSelector)) {
		form.addEventListener('change', event => {
			if (event.target.matches(shippingSelector)) refresh(form);
		});
		const observer = new MutationObserver(() => refresh(form));
		observer.observe(form, {childList: true, subtree: true});
		refresh(form);
	}
	if (window.jQuery) {
		window.jQuery(document.body).on('updated_checkout checkout_error country_to_state_changed', () => {
			for (const form of document.querySelectorAll(checkoutSelector)) refresh(form);
		});
	}
}

if (document.readyState === 'loading') {
	document.addEventListener('DOMContentLoaded', initialize, {once: true});
} else {
	initialize();
}
