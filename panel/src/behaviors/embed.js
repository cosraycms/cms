// An editor framed by another application reports to its frame:
// `cms-dirty` and `cms-pristine` as the unsaved-changes indicator flips,
// `cms-ok` after a save or a creation, with `close: true` when the user
// saved with the button that closes, `cms-cancel` when the user cancels or
// presses Escape, `cms-unauthorized` once its session is over, and
// `cms-resize` with the height its content needs. Messages carry the node uid
// and only go to the origins the site allows to frame the panel. While the
// editor is open, it keeps its session alive: typing sends no requests, and
// the session ends after an hour without one.

import { composing } from '../lib/composing.js';
import { noticeRefusal, SESSION_EVENT } from '../lib/csrf.js';
import { openDialog } from '../lib/dialogs.js';
import { panelBase } from '../lib/runtime.js';

const ROOT = '[data-embed]';
const INDICATOR = 'editor-dirty';
const STATUS = 'editor-status';
const KEEP_ALIVE = 5 * 60 * 1000;
const HEAD = '.cms-node > .cms-page-head';
const SCROLLER = '.cms-node-pane-scroll';
const COLUMN = '.cms-node-column';
// Room below an open menu, so its last entry does not touch the frame's edge.
const OVERLAY_MARGIN = 16;

/** @type {WeakSet<Element>} */
const reported = new WeakSet();
let over = false;
let reportedHeight = 0;
let frame = 0;
// Whether the latest save came from the button that saves and closes.
let closing = false;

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

		if (record.target instanceof HTMLDialogElement) {
			schedule();
		}
	}
}

/**
 * The height the editor needs to show all of its content: the frame's height
 * minus the scrolling pane's, plus what the pane holds. The pane itself fills
 * the frame, so its own height would only ever grow with the frame.
 *
 * @returns {number | null}
 */
function contentHeight() {
	const scroller = document.querySelector(SCROLLER);
	const column = scroller?.querySelector(COLUMN);

	if (!(scroller instanceof HTMLElement) || !(column instanceof HTMLElement)) {
		return null;
	}

	// The column's scroll height counts what reaches past its box, such as the
	// field grid's trailing margin, which a negative margin takes back. The pane
	// scrolls for that only where it reaches past the padding below the column too.
	const style = getComputedStyle(scroller);
	const boxed =
		column.getBoundingClientRect().height + (Number.parseFloat(style.paddingBottom) || 0);
	const held =
		(Number.parseFloat(style.borderTopWidth) || 0) +
		(Number.parseFloat(style.paddingTop) || 0) +
		Math.max(boxed, column.scrollHeight) +
		(Number.parseFloat(style.borderBottomWidth) || 0);

	// Where a CSS pixel is no whole device pixel, the frame and the pane end on
	// a device pixel. Whole-pixel sizes such as clientHeight round the two
	// apart, by a pixel more or less from one frame height to the next, and the
	// host would switch between those heights for good.
	const frame = document.documentElement.getBoundingClientRect().height;

	return frame - scroller.getBoundingClientRect().height + held;
}

// Menus and dialogs cannot reach outside the frame: an open menu needs the
// frame to reach below it, an open dialog as much room as the host can give.
/** @param {number} height */
function withOverlays(height) {
	let needed = height;

	if (document.querySelector('dialog[open]') !== null) {
		needed = Math.max(needed, window.screen.availHeight || 0);
	}

	for (const popover of document.querySelectorAll('[popover]')) {
		if (popover.matches(':popover-open')) {
			needed = Math.max(needed, popover.getBoundingClientRect().bottom + OVERLAY_MARGIN);
		}
	}

	return needed;
}

function measure() {
	frame = 0;
	const content = contentHeight();

	if (content === null) {
		return;
	}

	const height = Math.ceil(withOverlays(content));

	if (Math.abs(height - reportedHeight) >= 1) {
		reportedHeight = height;
		post('cms-resize', { height });
	}
}

function schedule() {
	if (root() !== null && frame === 0) {
		frame = requestAnimationFrame(measure);
	}
}

/** @param {SubmitEvent} event */
function remember(event) {
	closing = event.submitter instanceof Element && event.submitter.hasAttribute('data-embed-close');
}

/** @returns {Record<string, unknown>} */
function closes() {
	return closing ? { close: true } : {};
}

// A save swaps in a new status element; a successful one carries is-success.
function settle() {
	observe();
	const status = document.getElementById(STATUS);

	if (status !== null && status.classList.contains('is-success') && !reported.has(status)) {
		reported.add(status);
		post('cms-ok', closes());
	}

	announceCreation();
}

// Creating opens the new node's editor, flagged so the frame learns the node
// exists. htmx swaps it in, so the save that created it is still remembered.
function announceCreation() {
	const element = root();

	if (element !== null && element.hasAttribute('data-embed-created') && !reported.has(element)) {
		reported.add(element);
		post('cms-ok', { created: true, ...closes() });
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

/** @type {ResizeObserver | null} */
let sizes = null;

// A swap may replace the head and the column, so they are observed anew.
function observe() {
	if (sizes === null) {
		return;
	}

	sizes.disconnect();

	for (const selector of [HEAD, SCROLLER, COLUMN]) {
		const element = document.querySelector(selector);

		if (element !== null) {
			sizes.observe(element);
		}
	}

	schedule();
}

/** @returns {() => void} */
export function install() {
	const observer = new MutationObserver(watch);
	observer.observe(document.body, {
		attributes: true,
		attributeFilter: ['hidden', 'open'],
		subtree: true,
	});
	sizes = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(schedule);
	document.addEventListener('htmx:after:swap', settle);
	document.addEventListener('click', cancel);
	document.addEventListener('submit', remember, true);
	document.addEventListener('toggle', schedule, true);
	window.addEventListener('keydown', escape);
	document.addEventListener(SESSION_EVENT, expire);
	const timer = window.setInterval(() => void keepAlive(), KEEP_ALIVE);
	announceCreation();
	observe();

	// The page a frame lands on that loads after its session ended.
	if (root()?.hasAttribute('data-embed-expired')) {
		over = true;
		post('cms-unauthorized');
	}

	return () => {
		observer.disconnect();
		sizes?.disconnect();
		sizes = null;
		cancelAnimationFrame(frame);
		frame = 0;
		reportedHeight = 0;
		closing = false;
		document.removeEventListener('htmx:after:swap', settle);
		document.removeEventListener('click', cancel);
		document.removeEventListener('submit', remember, true);
		document.removeEventListener('toggle', schedule, true);
		window.removeEventListener('keydown', escape);
		document.removeEventListener(SESSION_EVENT, expire);
		window.clearInterval(timer);
		over = false;
	};
}
