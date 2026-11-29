// The node's history in a dialog: a button marked data-history-open opens
// the address it names in a modal, which the server fills with every entry
// as a vertical list of tabs (tabs.js) beside the chosen entry's detail. An
// item of an action menu opens it as from the menu's button, which focus
// returns to. Once loaded, focus goes to the chosen entry; a page of older
// entries the dialog appends takes it to its first. Loading a version from
// the dialog closes it as the request leaves, so its answer, a toast and
// the editor opened again, is not held behind it.

import { openModal } from '../lib/modal.js';
import { keydown } from './tabs.js';

const OPEN = '[data-history-open]';
const ROOT = '[data-history]';
const CHOSEN = '[role="tab"][aria-selected="true"]';
const PAGE = '[data-history-page]';
// The form loading a version posts through, outside the dialog.
const LOAD = '#node-editor-history';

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
			/** @param {Event} swap */
			const swapped = (swap) => {
				const ctx = /** @type {CustomEvent<{ ctx?: { target?: Element } }>} */ (swap).detail?.ctx;

				if (ctx?.target === host) {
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

			document.addEventListener('htmx:after:swap', swapped);
			document.addEventListener('htmx:before:request', leaving);
			host.addEventListener('keydown', keydown);
			void htmx.ajax('GET', url, { target: host, swap: 'innerHTML' });

			return () => {
				document.removeEventListener('htmx:after:swap', swapped);
				document.removeEventListener('htmx:before:request', leaving);
			};
		},
		{ hideClose: true, label, size: 'stage' },
	);

	return handle;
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
