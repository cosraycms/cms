import { closeMenu } from '../lib/action-menu.js';
import { nearestDialog } from '../lib/dialogs.js';
import { __, __n } from '../lib/locale.js';
import { selectContentLocale } from './content-locales.js';
import { revealInspector } from './inspector.js';
import { revealTab } from './tabs.js';

// Field-level validation errors for the SSR editor form.
//
// A failed save swaps the #editor-errors summary out-of-band; each issue
// carries the sire data path of the failing value in data-error-path.
// Form control names mirror that data structure (content[f][value][de]),
// so a path resolves to its control by building the name and falling
// back to ever shorter prefixes — the fallback is what finds an element
// control's host, whose single [json] leaf has no per-locale input.
//
// The issues are grouped per field into problems, re-derived whenever a
// NEW summary arrives (tracked by element identity — other swaps, like the
// route-path preview, must not repaint or steal focus). The summary's jump
// chips, the header's problem menu and the field messages all follow the
// open problems: editing a field resolves its problem, and a required
// native control left empty again opens it once more on blur. Nothing is
// validated here; the next save is what checks the values.

const BOX = 'editor-errors';
const PROBLEMS = 'editor-problems';
const FORM = 'node-editor-form';
const INVALID = 'data-invalid';
const MESSAGE = 'data-error-message';
const NOTE = 'cms-error-';
const BADGE_TEXT = 'cms-error-badge-text';
// A block or list item; a split is none, its parts are.
const ROW = '[data-row-label]';
const EMPTY = new Set(['missing', 'null', 'rule.required']);

/**
 * @typedef {object} Issue
 * @property {Element} control
 * @property {string} message
 * @property {boolean} empty The value is missing rather than invalid.
 * @property {string | undefined} locale
 */

/**
 * @typedef {object} Problem
 * @property {Element} field
 * @property {Path} path
 * @property {Issue[]} issues
 * @property {boolean} open
 */

/** @type {Element | null} */
let lastBox = null;
let counter = 0;
/** @type {Problem[]} */
let problems = [];
/** @type {string[]} */
let general = [];
/** @type {WeakMap<Element, Problem>} */
let jumps = new WeakMap();

/** @typedef {Array<string | number>} Path */

/**
 * @param {Path} path
 * @returns {string}
 */
function nameFor(path) {
	return (
		String(path[0]) +
		path
			.slice(1)
			.map((segment) => `[${String(segment)}]`)
			.join('')
	);
}

/**
 * @param {Element} item
 * @returns {Path | null}
 */
function parsePath(item) {
	try {
		/** @type {unknown} */
		const parsed = JSON.parse(item.getAttribute('data-error-path') ?? '');

		if (
			Array.isArray(parsed) &&
			parsed.length > 0 &&
			parsed.every((segment) => typeof segment === 'string' || typeof segment === 'number')
		) {
			return /** @type {Path} */ (parsed);
		}
	} catch {
		// Fall through to null: a malformed path renders in the summary
		// but cannot be targeted.
	}

	return null;
}

// Escapes a form name for use inside a quoted attribute selector; the
// brackets need it too — not per CSS grammar, but jsdom's selector
// engine rejects them unescaped.
/**
 * @param {string} name
 * @returns {string}
 */
function selectorValue(name) {
	return name.replace(/[\\"[\]]/g, '\\$&');
}

/**
 * @param {Element} form
 * @param {Path} path
 * @returns {Element | null}
 */
function resolve(form, path) {
	for (let end = path.length; end > 0; end--) {
		const name = nameFor(path.slice(0, end));
		const exact = form.querySelector(`[name="${selectorValue(name)}"]`);

		if (exact) {
			return exact.closest('[data-youtube]')?.querySelector('[data-youtube-input]') ?? exact;
		}

		// The prefix probe appends "[" so content[f] cannot match a
		// sibling field content[ff]. It never runs on a single segment:
		// "content[" would claim the first content field for any path.
		if (end > 1) {
			const prefixed = form.querySelector(`[name^="${selectorValue(`${name}[`)}"]`);

			if (prefixed) {
				return prefixed;
			}
		}
	}

	return null;
}

/**
 * A control inside a meta dialog belongs to the dialog's owner — the field
 * wrapper, or the block row whose settings dialog took the group.
 *
 * @param {Element} control
 * @returns {Element}
 */
function wrapper(control) {
	const owner = control.closest('dialog[data-dialog="meta"]')?.closest('[data-meta-owner]');

	return owner ?? control.closest('.cms-field') ?? control.parentElement ?? control;
}

/**
 * @param {HTMLElement} control
 * @returns {Set<string>}
 */
function contentLocaleIds(control) {
	if (control instanceof HTMLSelectElement) {
		return new Set(Array.from(control.options, (option) => option.value));
	}

	return new Set(
		Array.from(
			/** @type {NodeListOf<HTMLElement>} */ (
				control.querySelectorAll('[data-content-locale-option]')
			),
			(option) => option.dataset.contentLocaleOption ?? '',
		).filter((locale) => locale !== ''),
	);
}

/**
 * @param {Element} form
 * @param {Path} path
 * @param {Element} control
 * @returns {string | undefined}
 */
function contentLocale(form, path, control) {
	const localeControl = /** @type {HTMLElement | null} */ (
		form.querySelector('[data-content-locale-control]')
	);

	if (!localeControl || path[0] !== 'content') {
		return undefined;
	}

	const ids = contentLocaleIds(localeControl);
	const variant = /** @type {HTMLElement | null} */ (
		control.closest('.cms-locale-variant[data-locale]')
	);

	if (variant?.dataset.locale && ids.has(variant.dataset.locale)) {
		return variant.dataset.locale;
	}

	return path
		.slice(2)
		.find(
			/** @returns {segment is string} */ (segment) =>
				typeof segment === 'string' && ids.has(segment),
		);
}

/**
 * Marks a language, tab or button whose content holds an issue: a mark that
 * does not rest on colour alone, and a description for assistive technology.
 *
 * @param {Element} element
 * @param {boolean} on
 */
function flag(element, on) {
	element.classList.toggle('has-error', on);

	const mark = element.querySelector(':scope > .cms-error-badge');
	const ids = (element.getAttribute('aria-describedby') ?? '')
		.split(' ')
		.filter((id) => id !== '' && id !== BADGE_TEXT);

	if (on) {
		if (!document.getElementById(BADGE_TEXT)) {
			const text = create('span', undefined, __('editor:has-errors'));
			text.id = BADGE_TEXT;
			text.hidden = true;
			document.body.append(text);
		}

		if (!mark) {
			const badge = create('span', 'cms-error-badge');
			badge.setAttribute('aria-hidden', 'true');
			element.append(badge);
		}

		ids.push(BADGE_TEXT);
	} else {
		mark?.remove();
	}

	if (ids.length > 0) {
		element.setAttribute('aria-describedby', ids.join(' '));
	} else {
		element.removeAttribute('aria-describedby');
	}
}

/**
 * @param {Element} form
 */
function refreshContentBadge(form) {
	const locales = /** @type {Set<string>} */ (new Set());

	form.querySelectorAll(`[${INVALID}][data-error-locales]`).forEach((field) => {
		for (const locale of field.getAttribute('data-error-locales')?.split(' ') ?? []) {
			if (locale !== '') locales.add(locale);
		}
	});

	/** @type {NodeListOf<HTMLElement>} */ (
		form.querySelectorAll('[data-content-locale-control]')
	).forEach((control) => {
		control.classList.toggle('has-error', locales.size > 0);

		if (locales.size > 0) {
			control.setAttribute('aria-invalid', 'true');
		} else {
			control.removeAttribute('aria-invalid');
		}

		/** @type {NodeListOf<HTMLElement>} */ (
			control.querySelectorAll('[data-content-locale-option]')
		).forEach((option) => {
			flag(option, locales.has(option.dataset.contentLocaleOption ?? ''));
		});

		if (locales.size > 0) {
			control.dataset.errorLocales = [...locales].join(' ');
		} else {
			delete control.dataset.errorLocales;
		}
	});
}

// A tab whose panel holds an issue shows it, since the panel may be hidden,
// and so does its shortcut in the collapsed inspector.
/**
 * @param {Element} form
 */
function refreshTabBadges(form) {
	/** @type {NodeListOf<HTMLElement>} */ (
		form.querySelectorAll('[data-tabs] [role="tab"][aria-controls]')
	).forEach((tab) => {
		const panel = document.getElementById(tab.getAttribute('aria-controls') ?? '');
		const invalid = panel?.querySelector(`[${INVALID}]`) != null;

		flag(tab, invalid);
		const shortcut = form.querySelector(`[data-inspector-open="${tab.id}"]`);

		if (shortcut) {
			flag(shortcut, invalid);
		}
	});
}

/**
 * @param {Element} field
 * @param {string | undefined} locale
 */
function addErrorLocale(field, locale) {
	if (!locale) {
		return;
	}

	const locales = new Set(field.getAttribute('data-error-locales')?.split(' ') ?? []);
	locales.delete('');
	locales.add(locale);
	field.setAttribute('data-error-locales', [...locales].join(' '));
}

/**
 * Adds an error note to the control's descriptions, or without a note
 * takes all of them out again; the field's own description stays.
 *
 * @param {Element} control
 * @param {string} [note]
 */
function describe(control, note) {
	const ids = (control.getAttribute('aria-describedby') ?? '')
		.split(' ')
		.filter((id) => id !== '' && (note !== undefined || !id.startsWith(NOTE)));

	if (note && !ids.includes(note)) {
		ids.push(note);
	}

	if (ids.length > 0) {
		control.setAttribute('aria-describedby', ids.join(' '));
	} else {
		control.removeAttribute('aria-describedby');
	}
}

/**
 * @param {Element} field
 */
function unmark(field) {
	field.querySelectorAll(`[${MESSAGE}]`).forEach((message) => message.remove());
	field.querySelectorAll('[aria-invalid]').forEach((control) => {
		control.removeAttribute('aria-invalid');
		describe(control);
	});
	field.querySelectorAll('.has-error').forEach((badge) => flag(badge, false));
	field.querySelectorAll('cosray-host').forEach((host) => {
		if (hosted(host) && host.errorIds.length > 0) {
			host.errorIds = [];
		}
	});
	field.removeAttribute(INVALID);
	field.removeAttribute('data-error-locales');

	const form = field.closest('form');

	if (form) {
		refreshContentBadge(form);
		refreshTabBadges(form);
	}
}

function wipe() {
	document.querySelectorAll(`[${INVALID}]`).forEach(unmark);
	document.querySelectorAll(`[${MESSAGE}]`).forEach((message) => message.remove());
	document.querySelectorAll('[data-content-locale-control]').forEach((control) => {
		control.classList.remove('has-error');
		control.removeAttribute('aria-invalid');
		control
			.querySelectorAll('[data-content-locale-option].has-error')
			.forEach((option) => flag(option, false));
		delete (/** @type {HTMLElement} */ (control).dataset.errorLocales);
	});
	document
		.querySelectorAll('[data-tabs] [role="tab"].has-error')
		.forEach((tab) => flag(tab, false));
	problems = [];
	general = [];
	jumps = new WeakMap();
}

/**
 * @param {Element} control
 * @returns {control is HTMLInputElement | HTMLTextAreaElement | HTMLSelectElement}
 */
function native(control) {
	return (
		control instanceof HTMLTextAreaElement ||
		control instanceof HTMLSelectElement ||
		(control instanceof HTMLInputElement &&
			!['checkbox', 'radio', 'hidden', 'file'].includes(control.type))
	);
}

/**
 * An element control's host, which hands error messages to the element.
 *
 * @param {Element} control
 * @returns {control is Element & { errorIds: readonly string[], ready: Promise<void> }}
 */
function hosted(control) {
	return control.localName === 'cosray-host' && 'errorIds' in control && 'ready' in control;
}

// What the field asks for: text is filled in, anything else chosen.
/**
 * @param {Element} control
 * @returns {string}
 */
function request(control) {
	const typed =
		control instanceof HTMLTextAreaElement ||
		(control instanceof HTMLInputElement &&
			!['date', 'time', 'datetime-local', 'month', 'week', 'color'].includes(control.type)) ||
		['cosray-richtext', 'cosray-code', 'cosray-link'].includes(control.getAttribute('tag') ?? '');

	return typed ? __('editor:error-fill') : __('editor:error-choose');
}

/**
 * A block or list item as the user finds it: its place among the field's
 * rows, where a split counts as its parts, and its type.
 *
 * @param {HTMLElement} row
 * @returns {string}
 */
function rowName(row) {
	const field = row.parentElement?.closest('.cms-field');
	const rows = [...(field?.querySelectorAll(ROW) ?? [])].filter(
		(other) => other.parentElement?.closest('.cms-field') === field,
	);
	const args = { position: rows.indexOf(row) + 1, type: row.dataset.rowLabel ?? '' };

	return row.classList.contains('cms-block')
		? __('editor:error-block', args)
		: __('editor:error-item', args);
}

/**
 * The field's name, led by the names of the fields, blocks and list items
 * it sits in.
 *
 * @param {Problem} problem
 * @returns {string}
 */
function labelOf(problem) {
	const control = problem.issues[0]?.control ?? problem.field;
	const names = [];

	for (
		let element = control.closest(`.cms-field, ${ROW}`);
		element;
		element = element.parentElement?.closest(`.cms-field, ${ROW}`) ?? null
	) {
		const name =
			element instanceof HTMLElement && element.matches(ROW)
				? rowName(element)
				: element.querySelector(':scope > .cms-field-label .cms-field-name')?.textContent?.trim();

		if (name) {
			names.unshift(name);
		}
	}

	if (names.length > 0) {
		return names.join(' › ');
	}

	const own =
		native(control) && control.labels?.[0]
			? control.labels[0].textContent
			: control.getAttribute('aria-label');

	return (
		own?.trim() ||
		/** @type {HTMLElement | null} */ (control.closest('[data-field]'))?.dataset.field ||
		String(problem.path.at(-1))
	);
}

// A required native control is fixed once it holds a value; for anything
// else, any edit counts, since only the server can tell.
/**
 * @param {Problem} problem
 * @returns {boolean}
 */
function checkable(problem) {
	return problem.issues.every((issue) => issue.empty && native(issue.control));
}

/**
 * @param {Problem} problem
 * @returns {boolean}
 */
function filled(problem) {
	return problem.issues.every(
		(issue) => native(issue.control) && issue.control.value.trim() !== '',
	);
}

/**
 * @param {Problem} problem
 */
function show(problem) {
	const field = problem.field;
	field.setAttribute(INVALID, 'true');

	const body = field.querySelector(':scope > .cms-field-body') ?? field;
	/** @type {Map<string, HTMLElement>} */
	const notes = new Map();

	for (const issue of problem.issues) {
		addErrorLocale(field, issue.locale);

		const text = issue.empty ? request(issue.control) : issue.message;
		let note = notes.get(text);

		if (!note) {
			note = document.createElement('p');
			note.className = 'cms-field-error';
			note.setAttribute(MESSAGE, '');
			note.id = `${NOTE}${++counter}`;
			note.textContent = text;
			notes.set(text, note);

			const messages = body.querySelectorAll(`:scope > [${MESSAGE}]`);
			const anchor =
				messages[messages.length - 1] ??
				body.querySelector(':scope > .cms-field-description') ??
				body.querySelector(':scope > .cms-field-control');

			if (anchor) {
				anchor.after(note);
			} else {
				body.append(note);
			}
		}

		if (native(issue.control)) {
			issue.control.setAttribute('aria-invalid', 'true');
			describe(issue.control, note.id);
		} else if (hosted(issue.control)) {
			issue.control.errorIds = [...new Set([...issue.control.errorIds, note.id])];
		}

		// An issue inside the meta dialog is invisible until opened.
		if (issue.control.closest('dialog[data-dialog="meta"]')) {
			const opener = field.querySelector('[data-dialog-open="meta"]');

			if (opener) {
				flag(opener, true);
			}
		}
	}

	const form = field.closest('form');

	if (form) {
		refreshContentBadge(form);
		refreshTabBadges(form);
	}
}

/**
 * @param {string} tag
 * @param {string} [className]
 * @param {string} [text]
 * @returns {HTMLElement}
 */
function create(tag, className, text) {
	const element = document.createElement(tag);

	if (className) element.className = className;
	if (text !== undefined) element.textContent = text;

	return element;
}

/**
 * @param {Problem} problem
 * @param {HTMLElement} button
 * @returns {HTMLElement}
 */
function jumpTo(problem, button) {
	button.setAttribute('type', 'button');
	button.setAttribute('data-error-jump', '');
	jumps.set(button, problem);

	return button;
}

/**
 * @param {HTMLElement} box
 */
function renderBox(box) {
	const open = problems.filter((problem) => problem.open);
	const resolved = open.length === 0 && general.length === 0;
	const summary = box.querySelector(':scope > .cms-errors-summary');
	const mark = box.querySelector(':scope > .cms-errors-mark');

	if (!summary) {
		return;
	}

	box.classList.toggle('is-resolved', resolved);

	if (mark) {
		mark.textContent = resolved ? '✓' : '!';
	}

	summary
		.querySelectorAll(':scope > :is(.cms-errors-title, [data-errors-note])')
		.forEach((element) => element.toggleAttribute('hidden', resolved));
	summary
		.querySelectorAll(':scope > :not(.cms-errors-title, [data-errors-note], [data-errors-status])')
		.forEach((element) => element.remove());

	// A live region from the start, so filling it is announced.
	const status = summary.querySelector(':scope > [data-errors-status]');

	if (status) {
		status.textContent = resolved ? __('editor:errors-resolved') : '';
	} else if (resolved) {
		summary.append(create('p', 'cms-errors-lead', __('editor:errors-resolved')));
	}

	if (resolved) {
		return;
	}

	if (open.length > 0) {
		const empty = open.every((problem) => problem.issues.every((issue) => issue.empty));
		const lead = empty
			? __n('editor:errors-empty', 'editor:errors-empty-plural', open.length)
			: __n('editor:errors-invalid', 'editor:errors-invalid-plural', open.length);
		const chips = create('ul', 'cms-errors-chips');

		for (const problem of open) {
			const chip = jumpTo(problem, create('button', 'cms-errors-chip', `${labelOf(problem)} `));
			chip.append(create('span', undefined, '→'));
			chip.lastElementChild?.setAttribute('aria-hidden', 'true');

			const item = create('li');
			item.append(chip);
			chips.append(item);
		}

		summary.append(create('p', 'cms-errors-lead', lead), chips);
	}

	if (general.length > 0) {
		const list = create('ul', 'cms-errors-general');

		for (const message of general) {
			list.append(create('li', undefined, message));
		}

		summary.append(list);
	}
}

function renderProblems() {
	const holder = document.getElementById(PROBLEMS);

	if (!holder) {
		return;
	}

	const open = problems.filter((problem) => problem.open);
	const total = open.length + general.length;
	const menu = holder.querySelector('[popover]');

	holder.hidden = total === 0;

	if (total === 0 && menu instanceof HTMLElement) {
		closeMenu(menu);
	}

	const count = holder.querySelector('.cms-node-problems-count');

	if (count) {
		count.textContent = __n('editor:problems', 'editor:problems-plural', total);
	}

	const entries = holder.querySelector('.cms-node-problems-entries');

	if (!entries) {
		return;
	}

	entries.replaceChildren();

	for (const problem of open) {
		const short = problem.issues.every((issue) => issue.empty)
			? __('editor:error-missing')
			: __('editor:error-invalid');
		const text = create('span', 'cms-node-problems-text');
		text.append(create('strong', undefined, labelOf(problem)), ` – ${short}`);
		const arrow = create('span', 'cms-node-problems-arrow', '→');
		arrow.setAttribute('aria-hidden', 'true');
		const button = jumpTo(problem, create('button'));
		button.append(text, arrow);
		entries.append(button);
	}

	for (const message of general) {
		entries.append(create('p', 'cms-node-problems-general', message));
	}
}

function render() {
	const box = document.getElementById(BOX);

	if (box instanceof HTMLElement && !box.hidden) {
		renderBox(box);
	}

	renderProblems();
}

/**
 * @param {Element | null} box
 */
function paint(box) {
	wipe();

	const form = document.getElementById(FORM);

	if (!(box instanceof HTMLElement) || box.hidden || !form) {
		renderProblems();

		return;
	}

	box.querySelectorAll('.cms-errors-issues > li').forEach((item) => {
		const button = item.querySelector('[data-error-path]');
		const message = (button ?? item).textContent?.trim() ?? '';
		const path = button && parsePath(button);
		const control = path && resolve(form, path);

		if (!control || !path) {
			if (message !== '') general.push(message);

			return;
		}

		const field = wrapper(control);
		/** @type {Issue} */
		const issue = {
			control,
			message,
			empty: EMPTY.has(button?.getAttribute('data-error-code') ?? ''),
			locale: contentLocale(form, path, control),
		};
		const known = problems.find((problem) => problem.field === field);

		if (known) {
			known.issues.push(issue);
		} else {
			problems.push({ field, path, issues: [issue], open: true });
		}
	});

	problems.forEach(show);
	render();

	const first = problems[0]?.issues[0]?.control;

	// A failed save renders the fields anew, and an element control mounts later.
	if (first && hosted(first)) {
		const active = document.activeElement;

		void first.ready.then(() => {
			if (lastBox === box && document.activeElement === active) {
				arrive(box);
			}
		});

		return;
	}

	arrive(box);
}

// The error-summary pattern: the box announces itself as an alert while
// the first field that can take focus as it stands gets it.
/**
 * @param {HTMLElement} box
 */
function arrive(box) {
	const problem = problems[0];
	const first = problem?.issues[0]?.control;

	if (problem && first instanceof HTMLElement && first.checkVisibility()) {
		jump(problem);

		if (problem.field.contains(document.activeElement)) {
			return;
		}
	}

	box.focus();
}

function swapped() {
	const box = document.getElementById(BOX);

	if (box === lastBox) {
		return;
	}

	lastBox = box;
	paint(box);
}

// Reveal the control (content language, inspector and its tab, collapsed
// rows, meta or paths dialog), then go there. The inspector opens before a
// dialog inside it: a dialog in a hidden drawer would open invisible.
/**
 * @param {Problem} problem
 */
function jump(problem) {
	const form = document.getElementById(FORM);
	const issue = problem.issues[0];

	if (!form || !issue) {
		return;
	}

	const control = issue.control;
	const field = problem.field;
	const globalScope =
		form.closest('[data-content-locale-scope]') ??
		form.querySelector('[data-content-locale-scope]');

	if (globalScope && issue.locale) {
		selectContentLocale(globalScope, issue.locale);
	}

	revealTab(control);
	revealInspector(control);

	for (
		let body = control.closest('[data-repeater-body]');
		body;
		body = body.parentElement?.closest('[data-repeater-body]') ?? null
	) {
		if (body instanceof HTMLElement && body.hidden) {
			const toggle = body.closest('[data-repeater-row]')?.querySelector('[data-repeater-collapse]');

			if (toggle instanceof HTMLElement) {
				toggle.click();
			}
		}
	}

	const dialog = control.closest('dialog[data-dialog]');

	if (dialog instanceof HTMLDialogElement && !dialog.open) {
		const triggers = dialog.parentElement?.querySelectorAll('[data-dialog-open]') ?? [];
		const trigger = [...triggers].find(
			(element) =>
				element instanceof HTMLElement &&
				nearestDialog(element, element.dataset.dialogOpen ?? '') === dialog,
		);

		/** @type {HTMLElement | undefined} */ (trigger)?.click();
	}

	if (field instanceof HTMLElement) {
		field.scrollIntoView?.({ block: 'center' });
	}

	const focus = control.closest('[data-youtube-entry]')?.hasAttribute('hidden')
		? control.closest('[data-youtube]')?.querySelector('[data-youtube-replace]')
		: control;

	if (focus instanceof HTMLElement) {
		focus.focus({ preventScroll: true });
	}
}

/**
 * @param {Event} event
 */
function activate(event) {
	const target = event.target;
	const button = target instanceof Element ? target.closest('[data-error-jump]') : null;
	const problem = button && jumps.get(button);

	if (!button || !problem) {
		return;
	}

	// Closed first: the menu would hand focus back to its trigger.
	const menu = button.closest('[popover]');

	if (menu instanceof HTMLElement) {
		closeMenu(menu);
	}

	jump(problem);
}

/**
 * The innermost open problem whose field holds the target.
 *
 * @param {EventTarget | null} target
 * @param {boolean} open
 * @returns {Problem | undefined}
 */
function problemAt(target, open) {
	for (
		let element = target instanceof Element ? target : null;
		element;
		element = element.parentElement
	) {
		const found = problems.find((problem) => problem.field === element && problem.open === open);

		if (found) {
			return found;
		}
	}

	return undefined;
}

// Rows moved, came or went: the names follow, and a removed row takes its
// problems along.
function rearranged() {
	const open = problems.filter((problem) => problem.open);

	if (open.length === 0) {
		return;
	}

	open
		.filter((problem) => !problem.field.isConnected)
		.forEach((problem) => {
			problem.open = false;
		});
	render();
}

/**
 * @param {Event} event
 */
function edit(event) {
	if (event.target instanceof Element && event.target.matches('[data-repeater]')) {
		rearranged();
	}

	const problem = problemAt(event.target, true);

	if (!problem || (checkable(problem) && !filled(problem))) {
		return;
	}

	problem.open = false;
	unmark(problem.field);
	problems.filter((other) => other.open && problem.field.contains(other.field)).forEach(show);
	render();
}

/**
 * @param {Event} event
 */
function leave(event) {
	const problem = problemAt(event.target, false);

	if (!problem || !checkable(problem) || filled(problem)) {
		return;
	}

	problem.open = true;
	show(problem);
	render();
}

/** @returns {() => void} */
export function install() {
	document.addEventListener('htmx:after:swap', swapped);
	document.addEventListener('click', activate);
	document.addEventListener('input', edit);
	document.addEventListener('change', edit);
	document.addEventListener('cosray-change', edit);
	document.addEventListener('focusout', leave);

	return () => {
		document.removeEventListener('htmx:after:swap', swapped);
		document.removeEventListener('click', activate);
		document.removeEventListener('input', edit);
		document.removeEventListener('change', edit);
		document.removeEventListener('cosray-change', edit);
		document.removeEventListener('focusout', leave);
		lastBox = null;
		problems = [];
		general = [];
	};
}
