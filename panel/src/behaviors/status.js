// The node editor's status between saves. The server renders the status
// (marks in the head, the summary in the inspector) with every page and
// save; in between, the user's own edits move through client states the
// server never sees: saving while an autosave is pending or in flight,
// kept once the server holds it, error when it failed. The head's buttons
// follow: saving needs edits of the user's, and publishing a published
// node needs them or a draft. The inspector shows the unsaved line only
// while it holds something, and loading an earlier version or discarding
// the draft asks first only then. Forms marked data-done-toast say they
// succeeded in a toast, which outlives the editor they reload.

/** @import { Context } from './dialogs.js' */

/** @import { Autosave } from './autosave.js' */

import { __ } from '../lib/locale.js';
import { toast } from '../lib/toast.js';
import { EVENT } from './autosave.js';

const DOTS = 'editor-status-dots';
const PANEL = 'editor-status-panel';
const ACTIONS = 'editor-actions';
const DISCARD = 'node-editor-discard';

/** @returns {HTMLElement | null} */
function dots() {
	return document.getElementById(DOTS);
}

/**
 * @param {string} state
 * @returns {string}
 */
function text(state) {
	switch (state) {
		case 'saving':
			return __('status:mine-saving');
		case 'error':
			return __('status:mine-error');
		case 'conflict':
			return __('status:mine-conflict');
		case 'present':
			return __('status:mine-present', { time: now() });
		default:
			return __('status:mine-none');
	}
}

/**
 * Now as the server writes a time of today in the status: the word for
 * today, the day and month, and the time of day, "heute, 29.11., 20:05".
 *
 * @returns {string}
 */
function now() {
	const lang = document.documentElement.lang || undefined;
	const timeZone = document.documentElement.dataset.timezone || undefined;
	const date = new Date();
	const today = new Intl.RelativeTimeFormat(lang, { numeric: 'auto' }).format(0, 'day');
	const day = date.toLocaleDateString(lang, { day: '2-digit', month: '2-digit', timeZone });
	const time = date.toLocaleTimeString(lang, { timeStyle: 'short', timeZone });

	return `${today}, ${day}, ${time}`;
}

/**
 * Moves the unsaved mark to a state in the head and the inspector.
 *
 * @param {string} state
 */
function show(state) {
	const head = dots();
	const label = text(state);

	document
		.querySelectorAll(`#${DOTS} [data-stage="mine"], #${PANEL} [data-stage="mine"]`)
		.forEach((element) => {
			if (element instanceof HTMLElement && element.dataset.state !== undefined) {
				element.dataset.state = state;
			}
		});
	document
		.querySelectorAll(
			`#${DOTS} .cms-status-dots-row[data-stage="mine"] .cms-status-dots-text, #${PANEL} [data-stage="mine"] [data-stage-text]`,
		)
		.forEach((element) => {
			element.textContent = label;
		});

	if (head) {
		const rows = Array.from(
			head.querySelectorAll('.cms-status-dots-row:not([data-state="none"])'),
			(row) =>
				[
					row.querySelector('strong')?.textContent ?? '',
					row.querySelector('.cms-status-dots-text')?.textContent ?? '',
				].join(' – '),
		);
		head.setAttribute('aria-label', __('status:label', { status: rows.join('; ') }));
	}

	follow();
}

/**
 * Enables saving for edits of the user's, and publishing for them or a
 * draft; an unpublished node can always be published. Edits on an outdated
 * state are saved only anyway, never published.
 */
function follow() {
	const head = dots();

	if (!head) {
		return;
	}

	const mine = head.querySelector('[data-stage="mine"]');
	const state = mine instanceof HTMLElement ? (mine.dataset.state ?? 'none') : 'none';
	const conflict = head.dataset.mine === 'conflict' && state !== 'none';

	document.querySelectorAll('[data-needs="mine"]').forEach((save) => {
		if (!(save instanceof HTMLButtonElement)) {
			return;
		}

		save.disabled = state === 'none';
		save.name = conflict ? 'force' : '';
		save.value = conflict ? '1' : '';
		const label = save.querySelector('[data-save-label]');

		if (label instanceof HTMLElement) {
			label.textContent =
				(conflict ? label.dataset.conflict : label.dataset.normal) ?? label.textContent;
		}
	});

	const actions = document.getElementById(ACTIONS);
	const waiting =
		actions?.dataset.published === 'true' && actions.dataset.draft !== 'true' && state === 'none';

	actions?.querySelectorAll('[data-publish]').forEach((button) => {
		if (button instanceof HTMLButtonElement) {
			button.disabled = conflict || waiting;
		}
	});

	const panel = document.getElementById(PANEL);
	const line = panel?.querySelector('.cms-status-summary-mine');

	if (line instanceof HTMLElement) {
		line.hidden = state === 'none';
	}

	const idle = panel?.querySelector('[data-idle-hint]');

	if (idle instanceof HTMLElement) {
		idle.hidden = state !== 'none';
	}

	discardMineToo(state);
	askWhileMine(state);
}

/**
 * Actions that ask first only while there are edits of the user's, as
 * loading a version replaces them and discarding the draft may keep them,
 * open their question then and submit at once otherwise: a submit button
 * opens no popover. Their words follow, without the ellipsis of a question.
 *
 * @param {string} state
 */
function askWhileMine(state) {
	const asks = state !== 'none';

	document.querySelectorAll('[data-asks-mine]').forEach((button) => {
		if (!(button instanceof HTMLButtonElement)) {
			return;
		}

		const { nameAsks, nameNow, labelAsks, labelNow } = button.dataset;
		const name = asks ? nameAsks : nameNow;
		const text = asks ? labelAsks : labelNow;
		const label = button.querySelector('[data-label]');
		button.type = asks ? 'button' : 'submit';

		if (name !== undefined) {
			button.setAttribute('aria-label', name);
		}

		if (label && text !== undefined) {
			label.textContent = text;
		}
	});
}

/**
 * Discarding the draft offers to keep the user's edits while there are
 * some. Kept, their pending part goes out with the request.
 *
 * @param {string} state
 */
function discardMineToo(state) {
	const option = document.querySelector('[data-discard-mine]');
	const form = document.getElementById(DISCARD);

	if (option instanceof HTMLElement) {
		option.hidden = state === 'none';
	}

	const box = option?.querySelector('input');

	form?.toggleAttribute('data-autosave-drop', !(box instanceof HTMLInputElement) || box.checked);
}

/**
 * @param {Event} event
 */
function change(event) {
	if (event.target instanceof Element && event.target.closest('[data-discard-mine]')) {
		follow();
	}
}

/**
 * @param {Event} event
 */
function autosave(event) {
	const head = dots();
	const state = /** @type {CustomEvent<{ state: Autosave }>} */ (event).detail?.state;

	if (!head || !state) {
		return;
	}

	// An autosave keeps the base it started from: edits on an older state stay a conflict.
	const kept = head.dataset.mine === 'conflict' ? 'conflict' : 'present';

	show(
		{ pending: 'saving', saving: 'saving', kept, dropped: 'none', failed: 'error' }[state] ??
			'none',
	);
}

/**
 * @param {Event} event
 */
function done(event) {
	const ctx =
		/** @type {CustomEvent<{ ctx?: Context & { request?: { method?: string }, response?: { status: number } } }>} */ (
			event
		).detail?.ctx;
	const source = ctx?.sourceElement;
	const message = source instanceof HTMLElement ? source.dataset.doneToast : undefined;
	const post = ctx?.request?.method?.toUpperCase() === 'POST';

	// The editor the form reloads names the form as its source too.
	if (message && post && ctx?.response && ctx.response.status < 400) {
		toast('success', message);
	}
}

/** @returns {() => void} */
/**
 * Escape hides the head's tooltip until the pointer or focus leaves.
 *
 * @param {KeyboardEvent} event
 */
function dismissTip(event) {
	const dots = document.getElementById(DOTS);

	if (
		event.key === 'Escape' &&
		dots &&
		!dots.hasAttribute('data-dismissed') &&
		(dots.matches(':hover') || dots === document.activeElement)
	) {
		dots.setAttribute('data-dismissed', '');
		event.preventDefault();
	}
}

/** @param {Event} event */
function restoreTip(event) {
	if (event.target instanceof Element && event.target.id === DOTS) {
		event.target.removeAttribute('data-dismissed');
	}
}

export function install() {
	document.addEventListener('keydown', dismissTip);
	// pointerleave does not bubble; the capture phase still sees it.
	document.addEventListener('pointerleave', restoreTip, true);
	document.addEventListener('focusout', restoreTip);
	document.addEventListener(EVENT, autosave);
	document.addEventListener('change', change);
	document.addEventListener('htmx:after:swap', follow);
	document.addEventListener('htmx:after:request', done);
	follow();

	return () => {
		document.removeEventListener('keydown', dismissTip);
		document.removeEventListener('pointerleave', restoreTip, true);
		document.removeEventListener('focusout', restoreTip);
		document.removeEventListener(EVENT, autosave);
		document.removeEventListener('change', change);
		document.removeEventListener('htmx:after:swap', follow);
		document.removeEventListener('htmx:after:request', done);
	};
}
