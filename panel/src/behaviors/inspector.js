import { remember } from '../lib/panel-cookie.js';
import { selectTab } from './tabs.js';

// The node inspector collapses to a strip of quick controls. Beside the fields
// the choice lives in the panel cookie the server reads, so a page arrives in
// its state and never slides on load. Narrower, the inspector starts collapsed
// and data-open lasts for the page; in the shell's middle band, wider than
// the compact layout, it opens over the fields as a layer that Escape and a
// press outside close. The strip's status follows the head's actions,
// which every save and switch draws again.

const ROOT = '[data-inspector]';
const ACTIONS = 'editor-actions';
const BESIDE = '(width >= 88rem)';

/** @type {HTMLElement | null} */
let opener = null;

/** Whether the inspector opens over the fields, as inspector.css lays it out. */
function over() {
	return !document.documentElement.hasAttribute('data-compact') && !matchMedia(BESIDE).matches;
}

/**
 * @param {HTMLElement} inspector
 * @param {boolean} expanded
 * @param {boolean} [keep]
 */
function expand(inspector, expanded, keep = true) {
	if (!matchMedia(BESIDE).matches) {
		inspector.toggleAttribute('data-open', expanded);
		return;
	}

	inspector.toggleAttribute('data-collapsed', !expanded);

	if (keep) {
		remember('inspector', expanded ? null : 'collapsed');
	}
}

/**
 * @param {HTMLElement} inspector
 */
function close(inspector) {
	expand(inspector, false);

	const target = opener?.isConnected
		? opener
		: /** @type {HTMLElement | null} */ (inspector.querySelector('[data-inspector-expand]'));
	target?.focus();
}

function closeLayers() {
	document.querySelectorAll(`${ROOT}[data-open]`).forEach((inspector) => {
		inspector.removeAttribute('data-open');
	});
}

// Opens the inspector around a control an error jump targets, without
// taking that for the editor's choice.
/**
 * @param {Element} control
 */
export function revealInspector(control) {
	const inspector = /** @type {HTMLElement | null} */ (control.closest(ROOT));

	if (inspector) {
		expand(inspector, true, false);
	}
}

/**
 * @param {Event} event
 */
function click(event) {
	const target = event.target;

	if (!(target instanceof Element)) {
		return;
	}

	// The head's status dots open the status tab from outside the inspector.
	const inspector = /** @type {HTMLElement | null} */ (
		target.closest(ROOT) ??
			(target.closest('[data-inspector-open]') ? document.querySelector(ROOT) : null)
	);

	if (!inspector) {
		return;
	}

	if (target.closest('[data-inspector-collapse]')) {
		close(inspector);
		return;
	}

	const trigger = /** @type {HTMLElement | null} */ (
		target.closest('[data-inspector-open], [data-inspector-expand]')
	);

	if (!trigger) {
		return;
	}

	const tab = trigger.dataset.inspectorOpen
		? document.getElementById(trigger.dataset.inspectorOpen)
		: /** @type {HTMLElement | null} */ (
				inspector.querySelector('[role="tab"][aria-selected="true"]')
			);

	if (tab) {
		selectTab(tab);
	}

	opener = trigger;
	expand(inspector, true);
	tab?.focus();
}

/**
 * @param {KeyboardEvent} event
 */
function keydown(event) {
	const target = event.target;

	if (
		event.key !== 'Escape' ||
		event.defaultPrevented ||
		!(target instanceof Element) ||
		target.closest('dialog') ||
		!over()
	) {
		return;
	}

	const inspector = /** @type {HTMLElement | null} */ (target.closest(`${ROOT}[data-open]`));

	if (inspector) {
		event.preventDefault();
		close(inspector);
	}
}

/**
 * @param {Event} event
 */
function pointerdown(event) {
	const target = event.target;

	if (over() && !(target instanceof Element && target.closest(`${ROOT}, dialog, [popover]`))) {
		closeLayers();
	}
}

function syncPublished() {
	const actions = document.getElementById(ACTIONS);

	if (!actions) {
		return;
	}

	document.querySelectorAll('[data-inspector-published]').forEach((status) => {
		if (status instanceof HTMLElement) {
			status.dataset.inspectorPublished = actions.dataset.published ?? 'false';
		}
	});
}

/** @returns {() => void} */
export function install() {
	const beside = matchMedia(BESIDE);

	document.addEventListener('click', click);
	document.addEventListener('keydown', keydown);
	document.addEventListener('pointerdown', pointerdown);
	document.addEventListener('htmx:after:swap', syncPublished);
	beside.addEventListener('change', closeLayers);
	syncPublished();

	return () => {
		document.removeEventListener('click', click);
		document.removeEventListener('keydown', keydown);
		document.removeEventListener('pointerdown', pointerdown);
		document.removeEventListener('htmx:after:swap', syncPublished);
		beside.removeEventListener('change', closeLayers);
		opener = null;
	};
}
