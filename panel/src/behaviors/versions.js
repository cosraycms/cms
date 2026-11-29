// The node's history in a dialog: a button marked data-history-open opens
// the address it names in a modal, which the server fills with every entry
// as a vertical list of tabs (tabs.js) beside the chosen entry's detail. An
// item of an action menu opens it as from the menu's button, which focus
// returns to. Once loaded, focus goes to the chosen entry; a page of older
// entries the dialog appends takes it to its first. Loading a version from
// the dialog closes it as the request leaves, so its answer, a toast and
// the editor opened again, is not held behind it.
//
// The chosen entry's detail loads how its version differs from a baseline
// it offers (node-history-diff) in place of the list of changed fields,
// which stays where the comparison fails. The baseline last chosen holds
// while the dialog is open, where the next entry offers it.

import { openModal } from '../lib/modal.js';
import { keydown } from './tabs.js';

const OPEN = '[data-history-open]';
const ROOT = '[data-history]';
const CHOSEN = '[role="tab"][aria-selected="true"]';
const PAGE = '[data-history-page]';
// The form loading a version posts through, outside the dialog.
const LOAD = '#node-editor-history';
const DIFF = '[data-diff]';
const OPTION = '[data-against]';
const STATUS = '[data-diff-status]';

/**
 * Opens the history at the address, the editor's history route with its
 * `revision` to reach a version.
 *
 * @param {string} url
 * @param {string} [label] the dialog's name until its heading arrives
 * @returns {{ close(): void }}
 */
export function openHistory(url, label) {
	/** @type {{ close(): void } | undefined} */
	let handle;

	handle = openModal(
		(host) => {
			/** @type {{ against: string | undefined }} */
			const baseline = { against: undefined };

			/** @param {Event} swap */
			const swapped = (swap) => {
				const ctx = /** @type {CustomEvent<{ ctx?: { target?: Element } }>} */ (swap).detail?.ctx;

				if (ctx?.target === host) {
					const root = host.querySelector(ROOT);
					baseline.against = root instanceof HTMLElement ? root.dataset.historyAgainst : undefined;
					compare(host, baseline.against);
					reveal(host.querySelector(CHOSEN) ?? host.querySelector('[role="tab"][tabindex="0"]'));
				} else if (
					host.contains(document.activeElement) ||
					document.activeElement === document.body
				) {
					const page = host.querySelectorAll(PAGE);
					const first = page[page.length - 1];

					if (first instanceof HTMLElement && first.dataset.historyPage !== 'seen') {
						first.dataset.historyPage = 'seen';
						reveal(first);
					}
				}
			};

			/** @param {Event} request */
			const leaving = (request) => {
				const ctx = /** @type {CustomEvent<{ ctx?: { sourceElement?: Element } }>} */ (request)
					.detail?.ctx;

				if (ctx?.sourceElement?.matches(LOAD)) {
					handle?.close();
				}
			};

			/** @param {MouseEvent} event */
			const chose = (event) => {
				const option = event.target instanceof Element ? event.target.closest(OPTION) : null;

				if (option instanceof HTMLElement) {
					baseline.against = option.dataset.against;
					compare(host, baseline.against);
				}
			};
			// Another entry chosen: its detail shows, and compares.
			const shown = new MutationObserver(() => compare(host, baseline.against));

			document.addEventListener('htmx:after:swap', swapped);
			document.addEventListener('htmx:before:request', leaving);
			host.addEventListener('keydown', keydown);
			host.addEventListener('click', chose);
			shown.observe(host, { attributes: true, attributeFilter: ['hidden'], subtree: true });
			void htmx.ajax('GET', url, { target: host, swap: 'innerHTML' });

			return () => {
				document.removeEventListener('htmx:after:swap', swapped);
				document.removeEventListener('htmx:before:request', leaving);
				shown.disconnect();
			};
		},
		{ hideClose: true, label, size: 'stage' },
	);

	return handle;
}

/**
 * Compares the shown entry's version with the baseline asked for, where
 * it offers that one, else with the first it offers.
 *
 * @param {HTMLElement} host
 * @param {string | undefined} against
 */
function compare(host, against) {
	const panel = host.querySelector('[role="tabpanel"]:not([hidden])');
	const box = panel?.querySelector(DIFF);
	const options = Array.from(panel?.querySelectorAll(OPTION) ?? []).filter(
		(option) => option instanceof HTMLElement,
	);
	const option = options.find((candidate) => candidate.dataset.against === against) ?? options[0];

	if (!(panel instanceof HTMLElement) || !(box instanceof HTMLElement) || !option) {
		return;
	}

	for (const other of options) {
		other.setAttribute('aria-pressed', String(other === option));
	}

	void load(panel, box, option.dataset.revision ?? '');
}

/**
 * Loads the comparison with a baseline into the detail, once per
 * baseline; a later choice wins over an earlier answer.
 *
 * @param {HTMLElement} panel
 * @param {HTMLElement} box
 * @param {string} against
 */
async function load(panel, box, against) {
	if (box.dataset.against === against) {
		return;
	}

	box.dataset.against = against;
	const status = panel.querySelector(STATUS);
	const say = (/** @type {string | undefined} */ text) => {
		if (status instanceof HTMLElement && text) {
			status.textContent = text;
		}
	};
	const url = new URL(box.dataset.diff ?? '', location.href);
	url.searchParams.set('against', against);
	box.setAttribute('aria-busy', 'true');
	say(status instanceof HTMLElement ? status.dataset.loading : undefined);

	try {
		const response = await fetch(url, { headers: { 'HX-Request': 'true' } });

		if (!response.ok) {
			throw new Error(String(response.status));
		}

		const html = await response.text();

		if (box.dataset.against === against) {
			box.innerHTML = html;
			say(status instanceof HTMLElement ? status.dataset.loaded : undefined);
		}
	} catch {
		if (box.dataset.against !== against) {
			return;
		}

		delete box.dataset.against;

		if (!box.querySelector('[data-diff-error]')) {
			const note = document.createElement('p');
			note.className = 'cms-history-detail-note';
			note.dataset.diffError = '';
			note.textContent = box.dataset.diffFailed ?? '';
			box.append(note);
		}

		say(box.dataset.diffFailed);
	} finally {
		if (box.dataset.against === against || box.dataset.against === undefined) {
			box.removeAttribute('aria-busy');
		}
	}
}

/**
 * @param {Element | null} tab
 */
function reveal(tab) {
	if (tab instanceof HTMLElement && tab.closest(ROOT)) {
		tab.focus({ preventScroll: true });
		tab.scrollIntoView({ block: 'nearest' });
	}
}

/**
 * @param {MouseEvent} event
 */
function click(event) {
	const button = event.target instanceof Element ? event.target.closest(OPEN) : null;

	if (!(button instanceof HTMLElement)) {
		return;
	}

	const menu = button.closest('[data-action-menu]');
	const trigger = menu?.id
		? document.querySelector(`button[popovertarget="${CSS.escape(menu.id)}"]`)
		: null;

	if (menu instanceof HTMLElement && menu.matches(':popover-open')) {
		menu.hidePopover();
	}

	// The dialog returns focus to what had it when it opened.
	if (trigger instanceof HTMLElement) {
		trigger.focus({ preventScroll: true });
	}

	openHistory(button.dataset.historyOpen ?? '', button.dataset.historyTitle);
}

/** @returns {() => void} */
export function install() {
	document.addEventListener('click', click);

	return () => document.removeEventListener('click', click);
}
