// An editor framed by another application reports to its frame:
// `cms-dirty` and `cms-pristine` as the unsaved-changes indicator flips,
// `cms-ok` after a save or a creation, `cms-cancel` when the user cancels or
// presses Escape, and `cms-unauthorized` once its session is over. Messages
// carry the node uid and only go to the origins the site allows to frame the
// panel. While the editor is open, it keeps its session alive: typing sends
// no requests, and the session ends after an hour without one.

import { composing } from '../lib/composing.js';
import { noticeRefusal, SESSION_EVENT } from '../lib/csrf.js';
import { openDialog } from '../lib/dialogs.js';
import { panelBase } from '../lib/runtime.js';

const ROOT = '[data-embed]';
const INDICATOR = 'editor-dirty';
const STATUS = 'editor-status';
const KEEP_ALIVE = 5 * 60 * 1000;

/** @type {WeakSet<Element>} */
const reported = new WeakSet();
let over = false;

/** @returns {HTMLElement | null} */
function root() {
	const element = document.querySelector(ROOT);

	return element instanceof HTMLElement ? element : null;
}

/**
 * @param {string} type
 * @param {Record<string, unknown>} [extra]
 */
function post(type, extra = {}) {
	const element = root();

	if (element === null || window.parent === window) {
		return;
	}

	/** @type {unknown} */
	let origins = [];

	try {
		origins = JSON.parse(element.dataset.embedOrigins ?? '[]');
	} catch {
		origins = [];
	}

	const message = { type, uid: element.dataset.embedUid ?? null, ...extra };

	for (const origin of Array.isArray(origins) ? origins : []) {
		if (typeof origin === 'string') {
			window.parent.postMessage(message, origin);
		}
	}
}

/** @param {MutationRecord[]} records */
function watch(records) {
	for (const record of records) {
		if (record.target instanceof HTMLElement && record.target.id === INDICATOR) {
			post(record.target.hidden ? 'cms-pristine' : 'cms-dirty');
		}
	}
}

// A save swaps in a new status element; a successful one carries is-success.
function settle() {
	const status = document.getElementById(STATUS);

	if (status !== null && status.classList.contains('is-success') && !reported.has(status)) {
		reported.add(status);
		post('cms-ok');
	}

	announceCreation();
}

// Creating redirects to the new node's editor, flagged so the frame learns
// the node exists.
function announceCreation() {
	const element = root();

	if (element !== null && element.hasAttribute('data-embed-created') && !reported.has(element)) {
		reported.add(element);
		post('cms-ok', { created: true });
	}
}

/** @param {Event} event */
function cancel(event) {
	if (event.target instanceof Element && event.target.closest('[data-embed-cancel]')) {
		post('cms-cancel');
	}
}

// The frame never sees key presses inside the panel. Overlays that close on
// Escape claim it at the document or below; only an unclaimed one cancels.
/** @param {KeyboardEvent} event */
function escape(event) {
	if (
		event.key !== 'Escape' ||
		event.defaultPrevented ||
		composing(event) ||
		document.querySelector('dialog[open]') !== null ||
		[...document.querySelectorAll('[popover]')].some((element) => element.matches(':popover-open'))
	) {
		return;
	}

	post('cms-cancel');
}

// The session is over, as a refused request says. The frame learns it at
// once, and the editor stays as it is behind a dialog that says so: loading
// anything would discard what the user typed, which can still be copied.
function expire() {
	if (root() === null) {
		return;
	}

	if (!over) {
		over = true;
		post('cms-unauthorized');
	}

	const dialog = document.querySelector('dialog[data-dialog="embed-expired"]');

	if (dialog instanceof HTMLDialogElement) {
		openDialog(dialog);
	}
}

async function keepAlive() {
	if (root() === null || over) {
		return;
	}

	try {
		noticeRefusal(
			await fetch(`${panelBase()}alive`, {
				credentials: 'same-origin',
				headers: { 'X-Requested-With': 'xmlhttprequest' },
			}),
		);
	} catch {
		// Offline for a moment: the next round tries again.
	}
}

/** @returns {() => void} */
export function install() {
	const observer = new MutationObserver(watch);
	observer.observe(document.body, { attributes: true, attributeFilter: ['hidden'], subtree: true });
	document.addEventListener('htmx:after:swap', settle);
	document.addEventListener('click', cancel);
	window.addEventListener('keydown', escape);
	document.addEventListener(SESSION_EVENT, expire);
	const timer = window.setInterval(() => void keepAlive(), KEEP_ALIVE);
	announceCreation();

	// The page a frame lands on that loads after its session ended.
	if (root()?.hasAttribute('data-embed-expired')) {
		over = true;
		post('cms-unauthorized');
	}

	return () => {
		observer.disconnect();
		document.removeEventListener('htmx:after:swap', settle);
		document.removeEventListener('click', cancel);
		window.removeEventListener('keydown', escape);
		document.removeEventListener(SESSION_EVENT, expire);
		window.clearInterval(timer);
		over = false;
	};
}
