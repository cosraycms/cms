// Keeps the editor's unsaved edits on the server while they are made, so a
// reload, a closed tab or a crash loses nothing: the editor opens with them
// again. An autosave is not a save: it never changes the node. The editor
// page's #editor-autosave element says where to send the edits; without
// it, as for a new node, nothing is kept.
//
// Saving, discarding and loading a version replace the autosave on the
// server, so none may arrive after them: they wait for the one on its way,
// and no new one goes out before they are answered.

import { csrfToken, HEADER, noticeRefusal } from '../lib/csrf.js';
import { nest } from '../lib/form-json.js';

const FORM = '#node-editor-form';
const STATE = 'editor-autosave';
// Dispatched on the document as the autosave moves: an edit waits for it,
// it is sent, the server kept or dropped it, or it failed and is retried.
export const EVENT = 'cosray-autosave';

/** @typedef {'pending' | 'saving' | 'kept' | 'dropped' | 'failed'} Autosave */
// A form that drops the autosave, so its pending edits must not outlive it.
const DROP = '[data-autosave-drop]';
const PAUSE = 2000;
const LONGEST = 15000;
// Browsers refuse a keepalive request whose body exceeds 64 KiB.
const KEEPALIVE_BYTES = 60000;
// How long a save waits at most for an autosave the server does not answer.
const PATIENCE = 5000;

/**
 * The part of an htmx request context this behavior reads and writes.
 *
 * @typedef {object} Context
 * @property {Element} [sourceElement]
 * @property {{ method?: string }} [request]
 * @property {typeof fetch} [fetch]
 */

// Counters of the form they belong to, so a swapped-in editor starts over.
/** @type {HTMLFormElement | null} */
let form = null;
let edits = 0;
let kept = 0;
let submitted = 0;
let failed = false;
/** @type {Promise<void> | null} The autosave on its way. */
let flight = null;
/** @type {Set<Context>} The requests on their way that no autosave may overlap. */
const writes = new Set();
/** @type {ReturnType<typeof setTimeout> | undefined} */
let pause;
/** @type {ReturnType<typeof setTimeout> | undefined} */
let longest;

/**
 * @param {Autosave} autosave
 */
function report(autosave) {
	document.dispatchEvent(new CustomEvent(EVENT, { detail: { state: autosave } }));
}

/** @returns {HTMLElement | null} */
function state() {
	return document.getElementById(STATE);
}

/**
 * Whether the server holds every edit the editor shows, so leaving the
 * page loses nothing. Always false where the editor keeps no autosave.
 *
 * @returns {boolean}
 */
export function autosaved() {
	const current = document.querySelector(FORM);

	return state() !== null && current !== null && (current !== form || edits === kept);
}

/**
 * Whether the editor keeps its edits as an autosave and the last attempt
 * to send them did not fail, so leaving inside the panel loses nothing:
 * the pending edits go out on the way.
 *
 * @returns {boolean}
 */
export function keeping() {
	return state() !== null && !failed;
}

function clear() {
	clearTimeout(pause);
	clearTimeout(longest);
	pause = undefined;
	longest = undefined;
}

function schedule() {
	clearTimeout(pause);
	pause = setTimeout(() => send(), PAUSE);
	longest ??= setTimeout(() => send(), LONGEST);
}

/**
 * @param {Event} event
 */
function mark(event) {
	const target = event.target;

	if (!(target instanceof Element) || target.closest('[data-editor-state]') || !state()) {
		return;
	}

	const edited = target.closest(FORM);

	if (!(edited instanceof HTMLFormElement)) {
		return;
	}

	if (edited !== form) {
		form = edited;
		edits = kept = submitted = 0;
		failed = false;
		clear();
	}

	edits++;
	schedule();
	report('pending');
}

/**
 * @param {boolean} [keepalive] Outlives the page, for its last edits.
 */
function send(keepalive = false) {
	clear();
	const element = state();
	const target = form;

	if (!element || !target?.isConnected || edits === kept) {
		return;
	}

	// The page's last edits have no later: better a conflict than none.
	if (flight || (writes.size > 0 && !keepalive)) {
		schedule();

		return;
	}

	flight = deliver(element, target, keepalive).finally(() => {
		flight = null;

		if (form === target && edits !== kept) {
			longest ??= setTimeout(() => send(), LONGEST);
		}
	});
}

/**
 * @param {HTMLElement} element
 * @param {HTMLFormElement} target
 * @param {boolean} keepalive
 */
async function deliver(element, target, keepalive) {
	const sent = edits;
	report('saving');

	try {
		const entries = /** @type {[string, string][]} */ (
			[...new FormData(target)].filter(([, value]) => typeof value === 'string')
		);
		const body = JSON.stringify({ ...nest(entries), _base: element.dataset.base ?? '' });
		const response = await fetch(element.dataset.url ?? '', {
			method: 'POST',
			credentials: 'same-origin',
			keepalive: keepalive && new TextEncoder().encode(body).length <= KEEPALIVE_BYTES,
			headers: {
				'Content-Type': 'application/json',
				Accept: 'application/json',
				'X-Requested-With': 'xmlhttprequest',
				[HEADER]: csrfToken(),
			},
			body,
		});
		noticeRefusal(response, { quiet: true });

		if (response.ok && form === target) {
			failed = false;
			kept = Math.max(kept, sent);
			/** @type {{ kept?: boolean }} */
			const result = await response.json().catch(() => ({}));

			if (edits === kept) {
				report(result.kept === false ? 'dropped' : 'kept');
			}
		} else if (form === target) {
			failed = true;
			report('failed');
		}
	} catch {
		// Offline or refused: the edits stay pending and are tried again.
		if (form === target) {
			failed = true;
			report('failed');
		}
	}
}

/** The autosave on its way, or nothing once the wait for it is too long. */
function landed() {
	return Promise.race([flight, new Promise((resolve) => setTimeout(resolve, PATIENCE))]);
}

/**
 * Sends the pending edits and waits for them, so the server has what the
 * editor shows, as far as it answers.
 *
 * @returns {Promise<void>}
 */
export async function flush() {
	if (flight) {
		await landed();
	}

	send();

	if (flight) {
		await landed();
	}
}

/**
 * Has a request that replaces the autosave wait for the one on its way.
 *
 * @param {Context} ctx
 */
function follow(ctx) {
	writes.add(ctx);

	if (!flight) {
		return;
	}

	const arrival = landed();
	const request = ctx.fetch ?? window.fetch.bind(window);
	ctx.fetch = async (...args) => {
		await arrival;

		return request(...args);
	};
}

/**
 * @param {Event} event
 */
function answered(event) {
	const ctx = /** @type {CustomEvent<{ ctx?: Context }>} */ (event).detail?.ctx;

	if (ctx) {
		writes.delete(ctx);
	}
}

/**
 * @param {SubmitEvent} event
 */
function submit(event) {
	if (event.target === form) {
		submitted = edits;
	}
}

/**
 * Sends what is pending before a request takes the editor away, and keeps
 * a form's request in order with the autosaves.
 *
 * @param {Event} event
 */
function leave(event) {
	const ctx = /** @type {CustomEvent<{ ctx?: Context }>} */ (event).detail?.ctx;
	const source = ctx?.sourceElement ?? (event.target instanceof Element ? event.target : null);

	if (form && edits !== kept && !source?.closest(FORM)) {
		if (source?.closest(DROP)) {
			kept = edits;
			clear();
		} else {
			send();
		}
	}

	if (ctx && state() && source instanceof HTMLFormElement && ctx.request?.method !== 'GET') {
		follow(ctx);
	}
}

/**
 * A hidden tab may be discarded without a pagehide, as on mobile.
 *
 * @param {Event} event
 */
function hide(event) {
	if (event.type === 'visibilitychange' && document.visibilityState !== 'hidden') {
		return;
	}

	if (form && edits !== kept) {
		send(true);
	}
}

// A save swaps the state in again, marked, with the base it wrote; the
// server dropped the autosave, so only edits made since the submit remain.
function settle() {
	const element = state();

	if (element?.hasAttribute('data-saved')) {
		element.removeAttribute('data-saved');
		kept = Math.max(kept, submitted);
		document.querySelectorAll('[data-restored-mark]').forEach((mark) => mark.remove());

		if (edits === kept) {
			clear();
		} else {
			schedule();
		}
	}
}

/** @returns {() => void} */
export function install() {
	document.addEventListener('input', mark);
	document.addEventListener('change', mark);
	document.addEventListener('cosray-change', mark);
	document.addEventListener('submit', submit, true);
	document.addEventListener('htmx:before:request', leave);
	document.addEventListener('htmx:finally:request', answered);
	document.addEventListener('htmx:after:swap', settle);
	document.addEventListener('visibilitychange', hide);
	window.addEventListener('pagehide', hide);

	return () => {
		clear();
		form = null;
		edits = kept = submitted = 0;
		failed = false;
		flight = null;
		writes.clear();
		document.removeEventListener('input', mark);
		document.removeEventListener('change', mark);
		document.removeEventListener('cosray-change', mark);
		document.removeEventListener('submit', submit, true);
		document.removeEventListener('htmx:before:request', leave);
		document.removeEventListener('htmx:finally:request', answered);
		document.removeEventListener('htmx:after:swap', settle);
		document.removeEventListener('visibilitychange', hide);
		window.removeEventListener('pagehide', hide);
	};
}
