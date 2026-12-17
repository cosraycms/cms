// Defines <cosray-richtext>: the ProseMirror editor for rich text fields.
// The tools decide the menu: a field that may change the document's
// structure gets a toolbar, one that only marks text a bubble over the
// selection. The host assigns the element contract (docs/controls.md);
// edits report the whole value map in the cosray richtext envelope.

/** @import { EditorState } from 'prosemirror-state' */
/** @import { AssetInfo, AssetMap, LocaleMap } from '../types/data' */
/** @import { ControlLocales } from '../lib/control.js' */
/** @import { CmsEditor } from './richtext/editor.js' */
/** @import { RichtextDoc, RichtextValue } from './richtext/format.js' */

import { DOMSerializer } from 'prosemirror-model';
import { redo, undo } from 'prosemirror-history';
import { ZXX } from '../lib/content.js';
import { editedLocale, fallbackLabel, reportChange } from '../lib/control.js';
import { resolveFallback } from '../lib/fallback.js';
import { icon } from '../lib/icons.js';
import { __ } from '../lib/locale.js';
import {
	clearMarks,
	clearNodes,
	insertHardBreak,
	insertHorizontalRule,
	insertImage,
	setHeading,
	setLink,
	setParagraph,
	setParagraphClass,
	setStyle,
	setTextAlign,
	toggleBlockquote,
	toggleBold,
	toggleBulletList,
	toggleItalic,
	toggleOrderedList,
	toggleStrike,
	toggleSubscript,
	toggleSuperscript,
	unsetLink,
	unsetStyle,
	unsetTextAlign,
} from './richtext/commands.js';
import { openImageDialog, openLinkDialog, pagesOffered } from './richtext/dialogs.js';
import createEditor from './richtext/editor.js';
import { FORMAT, VERSION, docToPm, htmlToDoc, isFilledDoc } from './richtext/format.js';
import { schema } from './richtext/schema.js';
import { enterToolbar, toolbarKeys } from './richtext/toolbar-keys.js';
import { vocabulary } from './richtext/vocabulary.js';
import {
	getActiveTextAlign,
	getBlockAttributes,
	getMarkAttributes,
	isMarkActive,
	isNodeActive,
} from './richtext/state-helpers.js';

/**
 * @typedef {object} RichtextField
 * @property {string} name
 * @property {string} [label]
 * @property {string} [descriptionId]
 * @property {boolean} [required]
 * @property {boolean} [immutable]
 * @property {boolean} [translate]
 * @property {string} [presentation]
 * @property {string} [placeholder]
 * @property {string[]} [tools]
 * @property {boolean} [line] A RichLine: one paragraph of text.
 * @property {Record<string, string>} [richtextClasses]
 * @property {Record<string, string>} [richtextStyles]
 */

/**
 * @typedef {object} ToolSpec
 * @property {string} key
 * @property {string} tool
 * @property {string} icon
 * @property {string} label
 * @property {() => void} run
 * @property {() => boolean} [active]
 * @property {() => boolean} [visible]
 */

// Mirrors Cosray\Schema\Tool::DEFAULT: the set an editor gets when
// neither the field nor the project configures one.
const DEFAULT_TOOLS = [
	'undo',
	'redo',
	'bold',
	'italic',
	'strike',
	'h2',
	'h3',
	'bullet-list',
	'ordered-list',
	'link',
];

// Mirrors Cosray\Schema\Tool::structural(): tools that change the
// document's structure act without a selection, so a field with any of
// them needs a toolbar.
const STRUCTURE = new Set([
	'h1',
	'h2',
	'h3',
	'align',
	'bullet-list',
	'ordered-list',
	'blockquote',
	'hr',
	'image',
	'br',
	'source',
]);
// The bubble shows on a selection; these act on the document as a whole.
const HISTORY = new Set(['undo', 'redo']);

let ids = 0;

/**
 * @param {string} tag
 * @param {string} [className]
 * @returns {HTMLElement}
 */
function create(tag, className) {
	const element = document.createElement(tag);

	if (className) element.className = className;

	return element;
}

/**
 * @param {string} name
 * @returns {Element}
 */
function svg(name) {
	const template = document.createElement('template');
	template.innerHTML = icon(name);

	return /** @type {Element} */ (template.content.firstElementChild);
}

// A click in the bubble must not take the focus, or the selection it acts
// on collapses before the command runs.
/** @param {MouseEvent} event */
function keepFocus(event) {
	event.preventDefault();
}

/**
 * A tool button whose active state and presence follow the editor state.
 *
 * @param {(() => void)[]} updates
 * @param {HTMLElement} parent
 * @param {ToolSpec} spec
 * @param {'button' | 'bubble' | 'menu'} kind
 */
function tool(updates, parent, spec, kind) {
	const control = document.createElement('button');
	control.type = 'button';
	control.append(svg(spec.icon));

	if (kind === 'menu') {
		control.setAttribute('role', spec.active ? 'menuitemcheckbox' : 'menuitem');
		const text = create('span');
		text.textContent = spec.label;
		control.append(' ', text);
	} else {
		control.className = 'cms-richtext-toolbar-btn';
		control.title = spec.label;
		control.setAttribute('aria-label', spec.label);
	}

	if (kind === 'bubble') {
		control.addEventListener('mousedown', keepFocus);
	}

	control.addEventListener('click', spec.run);
	// The anchor keeps the place of a tool that is hidden for now.
	const anchor = document.createComment(spec.key);
	parent.append(control, anchor);
	updates.push(() => {
		const active = spec.active?.() ?? false;

		if (kind === 'menu') {
			if (spec.active) control.setAttribute('aria-checked', String(active));

			control.classList.toggle('is-active', active);
		} else if (spec.active) {
			control.setAttribute('aria-pressed', String(active));
		}

		const visible = spec.visible?.() ?? true;

		if (visible && !control.isConnected) anchor.before(control);
		else if (!visible) control.remove();
	});
}

/**
 * An entry of an action menu; with `checked` a radio that follows the
 * editor state.
 *
 * @param {(() => void)[]} updates
 * @param {HTMLElement} menu
 * @param {object} entry
 * @param {string | null} entry.icon
 * @param {string} entry.label
 * @param {() => void} entry.run
 * @param {() => boolean} [entry.checked]
 * @param {boolean} [entry.bubbled] Keeps the editor focused, as in the bubble.
 */
function entry(updates, menu, { icon: name, label, run, checked, bubbled = false }) {
	const control = document.createElement('button');
	control.type = 'button';

	if (name) {
		const text = create('span');
		text.textContent = label;
		control.append(svg(name), ' ', text);
	} else {
		control.append(label);
	}

	control.addEventListener('click', run);

	if (bubbled) control.addEventListener('mousedown', keepFocus);

	if (checked) {
		control.setAttribute('role', 'menuitemradio');
		updates.push(() => {
			control.setAttribute('aria-checked', String(checked()));
			control.classList.toggle('is-active', checked());
		});
	}

	menu.append(control);
}

/**
 * A menu trigger with its popover action menu.
 *
 * @param {string} id
 * @param {Node[]} face
 * @param {Record<string, string>} attributes
 * @returns {{ wrap: HTMLElement, trigger: HTMLButtonElement, menu: HTMLElement }}
 */
function dropdown(id, face, attributes) {
	const wrap = create('div', 'cms-richtext-dropdown');
	const trigger = document.createElement('button');
	trigger.type = 'button';
	trigger.setAttribute('popovertarget', id);
	trigger.setAttribute('aria-haspopup', 'menu');

	for (const [name, value] of Object.entries(attributes)) {
		trigger.setAttribute(name, value);
	}

	trigger.append(...face);
	const menu = create('div', 'cms-action-menu');
	menu.id = id;
	menu.setAttribute('popover', 'auto');
	menu.dataset.actionMenu = '';
	wrap.append(trigger, menu);

	return { wrap, trigger, menu };
}

/**
 * Docks a block's toolbar above its text, inside the field and level with
 * or clear of the block's own chrome, and keeps it at the pane's top while
 * the text scrolls past. Measured whenever the text takes focus, as the toolbar
 * shows only then.
 *
 * @param {HTMLElement} root
 * @param {HTMLElement} toolbar
 */
export function place(root, toolbar) {
	for (const name of ['--dock-shift', '--dock-lift', '--dock-max', '--dock-top']) {
		root.style.removeProperty(name);
	}

	const bar = toolbar.getBoundingClientRect();

	if (bar.width === 0) return;

	const grid = root.closest('.cms-blocks-editor-grid')?.getBoundingClientRect();
	const chrome = root
		.closest('.cms-block')
		?.querySelector(':scope > .cms-block-chrome')
		?.getBoundingClientRect();
	let shift = 0;
	let lift = 0;

	if (grid) {
		const over = bar.right - grid.right;
		shift = over > 0 ? -Math.min(over, Math.max(0, bar.left - grid.left)) : 0;
		root.style.setProperty('--dock-max', `${grid.width}px`);
	}

	const left = bar.left + shift;
	const right = bar.right + shift;

	// Beside the chrome it takes the same band on the block's edge; where
	// the two would meet, it moves up above the chrome.
	if (chrome && chrome.width > 0) {
		if (right > chrome.left && left < chrome.right && bar.bottom > chrome.top) {
			lift = bar.bottom - chrome.top + 4;
		} else if (Math.abs(bar.bottom - chrome.bottom) < bar.height) {
			lift = bar.bottom - chrome.bottom;
		}
	}

	// A sticky box keeps clear of its scroller's padding, so it is taken back.
	let scroller = root.parentElement;

	while (scroller && !/auto|scroll/.test(getComputedStyle(scroller).overflowY)) {
		scroller = scroller.parentElement;
	}

	const inset = scroller ? parseFloat(getComputedStyle(scroller).paddingTop) || 0 : 0;
	const top = root.getBoundingClientRect().top - bar.top + lift + 4 - inset;
	root.style.setProperty('--dock-shift', `${shift}px`);
	root.style.setProperty('--dock-lift', `${lift}px`);
	root.style.setProperty('--dock-top', `${top}px`);
}

export class CosrayRichtext extends HTMLElement {
	/** @type {LocaleMap<RichtextDoc | string | null> | null | undefined} */
	value = {};
	format = '';
	/** @type {RichtextField} */
	field = { name: 'richtext' };
	/** @type {ControlLocales | undefined} */
	locales;
	/** @type {AssetMap} */
	assets = {};

	#locale = ZXX;
	/** @type {readonly string[]} */
	#errorIds = [];
	#rendered = false;
	/** @type {RichtextValue | null} */
	#map = null;
	// Library picks and uploads register here so previews resolve before
	// the payload knows the asset.
	/** @type {AssetMap} */
	#picked = {};
	/** @type {CmsEditor | null} */
	#editor = null;
	/** @type {(() => void) | null} */
	#refresh = null;

	/** @type {string} */
	get locale() {
		return this.#locale;
	}

	// The content-language behavior switches the editing locale through the
	// host; a translated field then edits another document.
	set locale(locale) {
		const previous = editedLocale(this.field, this.#locale);
		this.#locale = locale;

		if (this.#rendered && editedLocale(this.field, locale) !== previous) {
			this.#mount();
		}
	}

	/** @type {readonly string[]} */
	get errorIds() {
		return this.#errorIds;
	}

	set errorIds(ids) {
		this.#errorIds = [...ids];
		this.#editor?.errors(this.#errorIds);
	}

	connectedCallback() {
		if (this.#rendered) {
			return;
		}

		const fresh = this.#map === null;
		this.#rendered = true;
		this.#mount();

		// Legacy content converts once, so an untouched field still submits
		// the structured envelope (saves are writer-strict).
		if (fresh && this.format !== FORMAT) {
			this.#notify();
		}
	}

	// Sorting blocks moves the element; only a removal that outlasts the
	// current task tears the editor down.
	disconnectedCallback() {
		queueMicrotask(() => {
			if (!this.isConnected && this.#rendered) {
				this.#rendered = false;
				this.#editor?.destroy();
				this.#editor = null;
				this.replaceChildren();
			}
		});
	}

	/** @returns {RichtextValue} */
	#values() {
		if (this.#map === null) {
			this.#map = this.#convert();
		}

		return this.#map;
	}

	/**
	 * All locales convert at once: legacy HTML parses through the editor
	 * schema, structured documents pass through. The result is always a
	 * complete map.
	 *
	 * @returns {RichtextValue}
	 */
	#convert() {
		/** @type {RichtextValue} */
		const map = {};
		// A control the host renders without stored data, such as a freshly
		// stamped row, assigns a null value rather than an absent one.
		const source = this.value ?? {};
		const ids = this.field.translate ? (this.locales?.all ?? []).map((entry) => entry.id) : [ZXX];

		for (const id of new Set([...Object.keys(source), ...ids])) {
			const raw = source[id] ?? null;
			map[id] = typeof raw === 'string' ? htmlToDoc(raw) : raw;
		}

		return map;
	}

	#notify() {
		reportChange(this, { value: this.#values(), format: FORMAT, version: VERSION });
	}

	/**
	 * @param {string} uid
	 * @returns {string | null}
	 */
	#assetUrl(uid) {
		const info = this.#picked[uid] ?? this.assets[uid];

		return info?.thumbUrl ?? info?.url ?? null;
	}

	// Builds the editor for the edited locale; a fresh one per locale keeps
	// undo history inside one language.
	#mount() {
		this.#editor?.destroy();
		this.#editor = null;

		const map = this.#values();
		const active = editedLocale(this.field, this.#locale);
		const locales = this.locales?.all ?? [];
		const fallback =
			this.field.translate && !isFilledDoc(map[active])
				? resolveFallback(map, active, locales, (doc) => isFilledDoc(doc))
				: null;

		this.replaceChildren(
			this.#build(
				active,
				fallback?.value ?? null,
				fallback ? fallbackLabel(fallback, locales) : '',
			),
		);
	}

	/**
	 * @param {string} active
	 * @param {RichtextDoc | null} fallback
	 * @param {string} fallbackText
	 * @returns {HTMLElement}
	 */
	#build(active, fallback, fallbackText) {
		const field = this.field;
		const readonly = field.immutable ?? false;
		const tools = new Set(field.tools ?? DEFAULT_TOOLS);
		const structure = [...tools].some((tool) => STRUCTURE.has(tool));
		const menuId = `cms-richtext-${++ids}`;
		const map = this.#values();
		const root = create('div', structure ? 'cms-richtext' : 'cms-richtext has-bubble');
		root.classList.toggle('is-line', field.line === true);
		const stack = create('div', 'cms-richtext-stack');
		const content = create('div', 'cms-richtext-content cms-richtext-layer-base');
		content.dataset.name = field.name;
		const sourceBox = create('div', 'cms-richtext-source cms-richtext-layer-base');
		sourceBox.hidden = true;

		// Spelling, hyphenation and speech follow the text's language, not the panel's.
		if (active !== ZXX) {
			content.lang = active.replaceAll('_', '-');
			sourceBox.lang = content.lang;
		}
		// No name: the host carries the value into the form. A named textarea
		// would submit a bare key that, for a sub-field called "content"
		// inside entries, wipes the whole content tree.
		const source = document.createElement('textarea');
		source.className = 'cms-richtext-source-input';
		source.readOnly = readonly;
		sourceBox.append(source);
		/** @type {HTMLElement | null} */
		let fallbackBox = null;
		let focused = false;
		let showSource = false;
		const state = {
			bold: false,
			heading1: false,
			heading2: false,
			heading3: false,
			/** @type {string | null} */
			paragraphClass: null,
			center: false,
			right: false,
			justify: false,
			italic: false,
			strike: false,
			bulletList: false,
			orderedList: false,
			subscript: false,
			superscript: false,
			blockquote: false,
			link: false,
			/** @type {string | null} */
			styleClass: null,
		};

		if (isFilledDoc(fallback)) {
			fallbackBox = create('div', 'cms-richtext-fallback');
			fallbackBox.setAttribute('aria-hidden', 'true');
			const preview = create('div', 'ProseMirror');
			preview.append(
				DOMSerializer.fromSchema(schema).serializeFragment(docToPm(fallback).content, {
					document,
				}),
			);

			for (const image of preview.querySelectorAll('img[data-uid]')) {
				const url = this.#assetUrl(image.getAttribute('data-uid') ?? '');

				if (url && image instanceof HTMLImageElement) image.src = url;
			}

			const badge = create('span');
			badge.textContent = fallbackText;
			fallbackBox.append(preview, badge);
		}

		const showFallback = () => {
			const shown = fallbackBox !== null && !isFilledDoc(map[active]) && !focused && !showSource;
			stack.classList.toggle('has-fallback', shown);

			if (fallbackBox && shown !== fallbackBox.isConnected) {
				if (shown) stack.prepend(fallbackBox);
				else fallbackBox.remove();
			}
		};

		root.addEventListener('focusin', () => {
			focused = true;
			showFallback();
		});
		root.addEventListener('focusout', (event) => {
			if (!(event.relatedTarget instanceof Node) || !root.contains(event.relatedTarget)) {
				focused = false;
				showFallback();
			}
		});
		stack.append(content, sourceBox);
		/** @type {HTMLElement | undefined} */
		let bubble;

		if (!structure && !readonly) {
			bubble = create('div', 'cms-richtext-bubble');
			root.append(bubble);
		}

		root.append(stack);
		showFallback();

		/** @param {(state: EditorState, dispatch?: any, view?: any) => boolean} command */
		const run = (command) => () => this.#editor?.run(command);

		/** @param {1 | 2 | 3} level */
		const toggleHeading = (level) => () => {
			const active = level === 1 ? state.heading1 : level === 2 ? state.heading2 : state.heading3;
			run(active ? setParagraph() : setHeading(level))();
		};

		const link = () => {
			const editor = this.#editor;

			if (!editor) return;

			const attrs = getMarkAttributes(editor.view.state, schema.marks.link);
			openLinkDialog({
				owner: content,
				href: typeof attrs?.href === 'string' ? attrs.href : '',
				node: typeof attrs?.node === 'string' ? attrs.node : '',
				asset: typeof attrs?.asset === 'string' ? attrs.asset : '',
				blank: (attrs?.target ?? '') === '_blank',
				rel: typeof attrs?.rel === 'string' ? attrs.rel : '',
				add: (target, blank) => {
					const href = target.href ?? '';
					const node = target.node ?? '';
					const asset = target.asset ?? '';

					if (href === '' && node === '' && asset === '') return;

					this.#editor?.run(
						setLink({
							href: href || null,
							node: node || null,
							asset: asset || null,
							target: blank ? '_blank' : '',
							class: undefined,
							rel: target.rel || null,
						}),
					);
				},
			});
		};

		const image = () => {
			if (!this.#editor) return;

			openImageDialog({
				owner: content,
				/**
				 * @param {string} uid
				 * @param {AssetInfo} info
				 */
				add: (uid, info) => {
					this.#picked = { ...this.#picked, [uid]: info };
					this.#editor?.run(insertImage(uid));
				},
			});
		};

		// The full vocabulary in canonical order; `tools` picks the subset, so
		// a configured list is a set, not a layout.
		/** @type {ToolSpec[]} */
		const specs = [
			{
				key: 'undo',
				tool: 'undo',
				icon: 'arrow-counterclockwise',
				label: __('richtext:undo'),
				run: run(undo),
			},
			{
				key: 'redo',
				tool: 'redo',
				icon: 'arrow-clockwise',
				label: __('richtext:redo'),
				run: run(redo),
			},
			{
				key: 'bold',
				tool: 'bold',
				icon: 'type-bold',
				label: __('richtext:bold'),
				run: run(toggleBold()),
				active: () => state.bold,
			},
			{
				key: 'italic',
				tool: 'italic',
				icon: 'type-italic',
				label: __('richtext:italic'),
				run: run(toggleItalic()),
				active: () => state.italic,
			},
			{
				key: 'strike',
				tool: 'strike',
				icon: 'type-strikethrough',
				label: __('richtext:strikethrough'),
				run: run(toggleStrike()),
				active: () => state.strike,
			},
			{
				key: 'h1',
				tool: 'h1',
				icon: 'type-h1',
				label: __('richtext:heading-1'),
				run: toggleHeading(1),
				active: () => state.heading1,
			},
			{
				key: 'h2',
				tool: 'h2',
				icon: 'type-h2',
				label: __('richtext:heading-2'),
				run: toggleHeading(2),
				active: () => state.heading2,
			},
			{
				key: 'h3',
				tool: 'h3',
				icon: 'type-h3',
				label: __('richtext:heading-3'),
				run: toggleHeading(3),
				active: () => state.heading3,
			},
			{
				key: 'sub',
				tool: 'sub',
				icon: 'subscript',
				label: __('richtext:subscript'),
				run: run(toggleSubscript()),
				active: () => state.subscript,
			},
			{
				key: 'sup',
				tool: 'sup',
				icon: 'superscript',
				label: __('richtext:superscript'),
				run: run(toggleSuperscript()),
				active: () => state.superscript,
			},
			{
				key: 'align-left',
				tool: 'align',
				icon: 'text-left',
				label: __('richtext:align-left'),
				run: run(unsetTextAlign()),
			},
			{
				key: 'align-center',
				tool: 'align',
				icon: 'text-center',
				label: __('richtext:align-center'),
				run: run(setTextAlign('center')),
				active: () => state.center,
			},
			{
				key: 'align-right',
				tool: 'align',
				icon: 'text-right',
				label: __('richtext:align-right'),
				run: run(setTextAlign('right')),
				active: () => state.right,
			},
			{
				key: 'align-justify',
				tool: 'align',
				icon: 'justify',
				label: __('richtext:justify'),
				run: run(setTextAlign('justify')),
				active: () => state.justify,
			},
			{
				key: 'bullet-list',
				tool: 'bullet-list',
				icon: 'list-ul',
				label: __('richtext:bullet-list'),
				run: run(toggleBulletList()),
				active: () => state.bulletList,
			},
			{
				key: 'ordered-list',
				tool: 'ordered-list',
				icon: 'list-ol',
				label: __('richtext:numbered-list'),
				run: run(toggleOrderedList()),
				active: () => state.orderedList,
			},
			{
				key: 'blockquote',
				tool: 'blockquote',
				icon: 'blockquote-right',
				label: __('richtext:blockquote'),
				run: run(toggleBlockquote()),
				active: () => state.blockquote,
			},
			{
				key: 'hr',
				tool: 'hr',
				icon: 'hr',
				label: __('richtext:horizontal-line'),
				run: run(insertHorizontalRule()),
			},
			{
				key: 'link',
				tool: 'link',
				icon: 'link-45deg',
				label: __(pagesOffered() ? 'richtext:add-page-link' : 'richtext:add-link'),
				run: link,
			},
			{
				key: 'unlink',
				tool: 'link',
				icon: 'slash-circle',
				label: __('richtext:remove-link'),
				run: run(unsetLink()),
				visible: () => state.link,
			},
			{ key: 'image', tool: 'image', icon: 'image', label: __('image:insert'), run: image },
			{
				key: 'br',
				tool: 'br',
				icon: 'arrow-return-left',
				label: __('richtext:hard-break'),
				run: run(insertHardBreak()),
			},
			{
				key: 'clear',
				tool: 'clear',
				icon: 'eraser',
				label: __('richtext:remove-formats'),
				run: run(clearMarks()),
			},
		].filter((spec) => tools.has(spec.tool));

		/** @type {(() => void)[]} */
		const updates = [];

		const back = () => this.#editor?.view.focus();
		/** @type {(() => boolean)[]} */
		const bars = [];

		if (bubble) {
			const styles = this.#styles(menuId, updates, run, true);

			if (styles) bubble.append(styles);

			for (const spec of specs.filter((spec) => !HISTORY.has(spec.tool))) {
				tool(updates, bubble, spec, 'bubble');
			}

			const shown = bubble;
			const keys = toolbarKeys(bubble, back);
			bars.push(() => shown.style.display !== 'none' && keys.enter());
		}

		if (!readonly && structure) {
			const toolbar = this.#toolbar({
				menuId,
				specs,
				tools,
				updates,
				run,
				source,
				content,
				sourceBox,
				onSource: (next) => {
					showSource = next;
					showFallback();
				},
			});

			bars.push(toolbarKeys(toolbar, back).enter);

			if (field.presentation === 'block') {
				const dock = create('div', 'cms-richtext-dock');
				dock.append(toolbar);
				root.classList.add('is-docked');
				root.prepend(dock);
				root.addEventListener('focusin', () => requestAnimationFrame(() => place(root, toolbar)));
			} else {
				root.prepend(toolbar);
			}
		}

		enterToolbar(content, bars);

		this.#editor = createEditor({
			element: content,
			content: map[active],
			vocabulary: vocabulary(
				tools,
				Object.keys(field.richtextClasses ?? {}),
				Object.keys(field.richtextStyles ?? {}),
			),
			line: field.line === true,
			label: field.label,
			required: field.required === true && !readonly,
			describedBy: field.descriptionId,
			bubbleElement: bubble,
			assetUrl: (uid) => this.#assetUrl(uid),
			editable: () => !readonly,
			placeholder: readonly ? '' : (field.placeholder ?? ''),
			onUpdate: (doc) => {
				map[active] = doc;
				showFallback();
				this.#notify();
			},
			onStateChange: (editorState) => {
				Object.assign(state, this.#state(editorState));

				for (const update of updates) update();
			},
		});

		if (this.#errorIds.length > 0) {
			this.#editor.errors(this.#errorIds);
		}

		return root;
	}

	/**
	 * The toolbar: configured paragraph classes and text styles as menus, the
	 * tools as buttons with an overflow menu for narrow widths, and the
	 * switch to the HTML source.
	 *
	 * @param {object} parts
	 * @param {string} parts.menuId
	 * @param {ToolSpec[]} parts.specs
	 * @param {Set<string>} parts.tools
	 * @param {(() => void)[]} parts.updates
	 * @param {(command: (state: EditorState, dispatch?: any, view?: any) => boolean) => () => void} parts.run
	 * @param {HTMLTextAreaElement} parts.source
	 * @param {HTMLElement} parts.content
	 * @param {HTMLElement} parts.sourceBox
	 * @param {(shown: boolean) => void} parts.onSource
	 * @returns {HTMLElement}
	 */
	#toolbar({ menuId, specs, tools, updates, run, source, content, sourceBox, onSource }) {
		const toolbar = create('div', 'cms-richtext-toolbar is-open');
		const classes = Object.entries(this.field.richtextClasses ?? {});
		/** @type {HTMLElement[]} */
		const editing = [];
		const back = create('div', 'cms-richtext-extras cms-richtext-extras-source');
		const backButton = document.createElement('button');
		backButton.type = 'button';
		backButton.className = 'cms-richtext-source-btn cms-richtext-source-btn-compact';
		const backLabel = create('span', 'cms-richtext-source-label');
		backLabel.textContent = __('richtext:show-content');
		backButton.append(svg('file-earmark-richtext'), backLabel);
		back.append(backButton);

		/** @param {boolean} shown */
		const showSource = (shown) => {
			if (shown) {
				source.value = this.#editor?.getHTML() ?? '';
			}

			toolbar.classList.toggle('is-open', !shown);
			content.hidden = shown;
			sourceBox.hidden = !shown;
			toolbar.replaceChildren(...(shown ? [back] : editing));
			onSource(shown);
		};

		backButton.addEventListener('click', () => showSource(false));
		// setContent dispatches a changed transaction, which routes the parsed
		// document back through onUpdate.
		source.addEventListener('input', () => this.#editor?.setContent(source.value));

		if (classes.length > 0) {
			const { wrap, menu } = dropdown(
				`${menuId}-paragraph`,
				[document.createTextNode(__('richtext:paragraph')), svg('chevron-down')],
				{
					class: 'cms-richtext-dropdown-button',
				},
			);
			const current = () => this.#currentClass;
			entry(updates, menu, {
				icon: 'paragraph',
				label: __('richtext:paragraph'),
				run: run(setParagraph()),
				checked: () => current() === 'default',
			});

			for (const [name, label] of classes) {
				entry(updates, menu, {
					icon: 'type',
					label,
					run: run(setParagraphClass(name)),
					checked: () => current() === name,
				});
			}

			entry(updates, menu, {
				icon: 'eraser',
				label: __('richtext:remove-format'),
				run: run(clearNodes()),
			});
			editing.push(wrap);
		}

		const styleMenu = this.#styles(menuId, updates, run, false);

		if (styleMenu) editing.push(styleMenu);

		const overflow = dropdown(menuId, [svg('three-dots-vertical')], {
			id: `${menuId}-trigger`,
			class: 'cms-richtext-dropdown-button cms-richtext-compact-tools-button',
			title: __('richtext:formatting-tools'),
			'aria-label': __('richtext:formatting-tools'),
		});
		overflow.wrap.classList.add('cms-richtext-overflow');
		overflow.menu.style.setProperty('--width', '18rem');
		const buttons = create('div', 'cms-richtext-toolbar-btns');

		for (const spec of specs) {
			tool(updates, overflow.menu, spec, 'menu');
			tool(updates, buttons, spec, 'button');
		}

		editing.push(overflow.wrap, buttons);

		if (tools.has('source')) {
			const extras = create('div', 'cms-richtext-extras');
			const toggle = document.createElement('button');
			toggle.type = 'button';
			toggle.className = 'cms-richtext-source-btn cms-richtext-source-btn-offset';
			const label = create('span', 'cms-richtext-toolbar-source-label');
			label.textContent = __('richtext:show-source');
			toggle.append(svg('code-slash'), label);
			toggle.addEventListener('click', () => showSource(true));
			extras.append(toggle);
			editing.push(extras);
		}

		toolbar.append(...editing);

		return toolbar;
	}

	/**
	 * The configured text styles as a menu, or null without any.
	 *
	 * @param {string} menuId
	 * @param {(() => void)[]} updates
	 * @param {(command: (state: EditorState, dispatch?: any, view?: any) => boolean) => () => void} run
	 * @param {boolean} bubbled Keeps the editor focused, as in the bubble.
	 * @returns {HTMLElement | null}
	 */
	#styles(menuId, updates, run, bubbled) {
		const styles = Object.entries(this.field.richtextStyles ?? {});

		if (styles.length === 0) return null;

		const { wrap, trigger, menu } = dropdown(
			`${menuId}-style`,
			[svg('fonts'), svg('chevron-down')],
			{
				class: bubbled
					? 'cms-richtext-toolbar-btn cms-richtext-style'
					: 'cms-richtext-dropdown-button',
				title: __('richtext:text-style'),
				'aria-label': __('richtext:text-style'),
			},
		);
		const current = () => this.#currentStyle;

		if (bubbled) trigger.addEventListener('mousedown', keepFocus);

		for (const [name, label] of styles) {
			entry(updates, menu, {
				icon: null,
				label,
				run: run(setStyle(name)),
				checked: () => current() === name,
				bubbled,
			});
		}

		entry(updates, menu, {
			icon: 'eraser',
			label: __('richtext:remove-style'),
			run: run(unsetStyle()),
			bubbled,
		});

		return wrap;
	}

	/** @type {string | null} */
	#currentClass = null;
	/** @type {string | null} */
	#currentStyle = null;

	/**
	 * The formatting at the selection, as the tools show it.
	 *
	 * @param {EditorState} state
	 */
	#state(state) {
		const paragraph = isNodeActive(state, schema.nodes.paragraph);
		const align = getActiveTextAlign(state);
		this.#currentClass = paragraph
			? (getBlockAttributes(state, schema.nodes.paragraph)?.class ?? 'default')
			: null;
		this.#currentStyle = getMarkAttributes(state, schema.marks.style)?.class ?? null;

		return {
			bold: isMarkActive(state, schema.marks.bold),
			heading1: isNodeActive(state, schema.nodes.heading, { level: 1 }),
			heading2: isNodeActive(state, schema.nodes.heading, { level: 2 }),
			heading3: isNodeActive(state, schema.nodes.heading, { level: 3 }),
			paragraphClass: this.#currentClass,
			center: align === 'center',
			right: align === 'right',
			justify: align === 'justify',
			italic: isMarkActive(state, schema.marks.italic),
			strike: isMarkActive(state, schema.marks.strike),
			bulletList: isNodeActive(state, schema.nodes.bulletList),
			orderedList: isNodeActive(state, schema.nodes.orderedList),
			subscript: isMarkActive(state, schema.marks.subscript),
			superscript: isMarkActive(state, schema.marks.superscript),
			blockquote: isNodeActive(state, schema.nodes.blockquote),
			link: isMarkActive(state, schema.marks.link),
			styleClass: this.#currentStyle,
		};
	}
}

if (!customElements.get('cosray-richtext')) {
	customElements.define('cosray-richtext', CosrayRichtext);
}
