// Maintenance mode in an open page. The server renders the notice with every
// page; a page opened before the mode began learns of it from the first
// request it refuses, and of its end from the first write that passes.

/** @import { Autosave } from './autosave.js' */

import { MAINTENANCE_EVENT, SAFE_METHODS } from '../lib/csrf.js';
import { closeDialog } from '../lib/dialogs.js';
import { __ } from '../lib/locale.js';
import { toast } from '../lib/toast.js';
import { EVENT as AUTOSAVE_EVENT } from './autosave.js';

const NOTICE = 'cms-maintenance';

/**
 * @param {Event} event
 */
function refused(event) {
	document.getElementById(NOTICE)?.removeAttribute('hidden');

	const detail = /** @type {CustomEvent<{ quiet?: boolean, reads?: boolean } | null>} */ (event)
		.detail;

	// The user waits for an answer only to what they did themselves.
	if (detail?.quiet) {
		return;
	}

	toast('error', detail?.reads ? __('maintenance:unavailable') : __('maintenance:refused'));

	// A dialog still waiting for its content gets none, and holds the toast back.
	const waiting = event.target instanceof Element && event.target.childElementCount === 0;
	const dialog = detail?.reads && waiting ? event.target.closest('dialog') : null;

	if (dialog) {
		closeDialog(dialog);
	}
}

function passed() {
	const notice = document.getElementById(NOTICE);

	// A browser with the bypass passes during the mode too.
	if (notice && !notice.hasAttribute('data-passes')) {
		notice.hidden = true;
	}
}

/**
 * @param {Event} event
 */
function answered(event) {
	const ctx =
		/** @type {CustomEvent<{ ctx?: { request?: { method?: string }, response?: { status: number } } }>} */ (
			event
		).detail?.ctx;

	if (
		ctx?.response &&
		ctx.response.status < 400 &&
		!SAFE_METHODS.has((ctx.request?.method ?? 'GET').toUpperCase())
	) {
		passed();
	}
}

/**
 * @param {Event} event
 */
function autosaved(event) {
	const state = /** @type {CustomEvent<{ state: Autosave }>} */ (event).detail?.state;

	if (state === 'kept' || state === 'dropped') {
		passed();
	}
}

/** @returns {() => void} */
export function install() {
	const events = new AbortController();
	const options = { signal: events.signal };

	document.addEventListener(MAINTENANCE_EVENT, refused, options);
	document.addEventListener('htmx:after:request', answered, options);
	document.addEventListener(AUTOSAVE_EVENT, autosaved, options);

	return () => events.abort();
}
