// How the user's unsaved edits differ from the state someone saved
// meanwhile: the conflict banner's button, marked data-edits-diff, opens
// the comparison the server makes in a modal. It compares the edits the
// server keeps, so the pending ones go there first.

import { openModal } from '../lib/modal.js';
import { flush } from './autosave.js';

const OPEN = '[data-edits-diff]';
const BODY = '[data-edits-diff-body]';

/**
 * @param {MouseEvent} event
 */
function click(event) {
	const button = event.target instanceof Element ? event.target.closest(OPEN) : null;

	if (!(button instanceof HTMLElement)) {
		return;
	}

	const url = button.dataset.editsDiff ?? '';

	openModal(
		(host) => {
			/** @param {Event} swap */
			const swapped = (swap) => {
				const ctx = /** @type {CustomEvent<{ ctx?: { target?: Element } }>} */ (swap).detail?.ctx;
				const body = ctx?.target === host ? host.querySelector(BODY) : null;

				// So the arrow keys scroll it.
				if (body instanceof HTMLElement) {
					body.focus({ preventScroll: true });
				}
			};

			document.addEventListener('htmx:after:swap', swapped);
			void flush().then(() => {
				if (host.isConnected) {
					void htmx.ajax('GET', url, { target: host, swap: 'innerHTML' });
				}
			});

			return () => document.removeEventListener('htmx:after:swap', swapped);
		},
		{ hideClose: true, label: button.dataset.editsDiffTitle },
	);
}

/** @returns {() => void} */
export function install() {
	document.addEventListener('click', click);

	return () => document.removeEventListener('click', click);
}
