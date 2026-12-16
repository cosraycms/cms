// Contract-level tests against hand-built DOM mirroring what
// panel/views/field/repeater.php renders — deliberately not snapshots of
// that view, so the entries refactor can generalize the behavior
// without rewriting these.

import { Translator, activate, deactivate } from '@celema/verba';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { install } from '../../src/behaviors/repeater';
import { install as installMenus } from '../../src/lib/action-menu';
import { install as installContentLocales } from '../../src/behaviors/content-locales';
import { catalog } from '../catalog';

const sortable = vi.hoisted(() => vi.fn());

vi.mock('sortablejs', () => ({ default: sortable }));

const NAME = 'content[tags][value][zxx]';
const ID = 'field-tags';

let uninstall: (() => void) | null = null;

/** Stands in for the element host, which mounts its control once its module has loaded. */
class Host extends HTMLElement {
	ready: Promise<void> = Promise.resolve();

	connectedCallback(): void {
		this.ready = new Promise((resolve) => {
			setTimeout(() => {
				const editable = document.createElement('div');
				editable.setAttribute('contenteditable', 'true');
				editable.tabIndex = 0;
				this.append(editable);
				resolve();
			});
		});
	}

	get payload(): unknown {
		return { value: 'edited', assets: {} };
	}

	override focus(): void {
		this.querySelector<HTMLElement>('[contenteditable]')?.focus();
	}
}

customElements.define('cosray-host', Host);

beforeEach(() => {
	const stopRepeater = install();
	const stopMenus = installMenus();
	uninstall = () => {
		stopMenus();
		stopRepeater();
	};
});

afterEach(() => {
	uninstall?.();
	uninstall = null;
	document.body.innerHTML = '';
	sortable.mockClear();
	localStorage.clear();
	deactivate();
});

function row(index: string, value = '', extra = ''): string {
	const label = /^\d+$/.test(index) ? `${Number(index) + 1}.` : '';

	return `<div data-repeater-row>
		<label for="${ID}-${index}" data-repeater-label>${label}</label>
		<input id="${ID}-${index}" name="${NAME}[${index}]" value="${value}">
		${extra}
		<button type="button" data-repeater-remove>Remove</button>
	</div>`;
}

function repeater(rows: string[], options: { max?: number; template?: string } = {}): HTMLElement {
	document.body.innerHTML = `<div
		data-repeater
		data-name="${NAME}"
		data-id="${ID}"
		${options.max === undefined ? '' : `data-max="${options.max}"`}>
		${rows.join('')}
		${options.template ?? `<template data-repeater-template>${row('__i__')}</template>`}
		<div data-repeater-footer>
			<button type="button" data-repeater-add>Add</button>
		</div>
	</div>`;

	const container = document.querySelector<HTMLElement>('[data-repeater]');

	if (!container) {
		throw new Error('container missing');
	}

	return container;
}

function nestedRow(outerIndex: string, value: string): string {
	const base = `${NAME}[${outerIndex}][items]`;
	const id = `${ID}-${outerIndex}-items`;

	return `<div data-repeater-row>
		<input id="${ID}-${outerIndex}" name="${NAME}[${outerIndex}]" value="${value}">
		<div data-repeater data-name="${base}" data-id="${id}">
			<div data-repeater-row>
				<input id="${id}-0" name="${base}[0]" value="x">
			</div>
			<template data-repeater-template>
				<div data-repeater-row>
					<input id="${id}-__i__" name="${base}[__i__]" value="">
				</div>
			</template>
			<div data-repeater-footer>
				<button type="button" data-repeater-add>Add nested</button>
			</div>
		</div>
		<button type="button" data-repeater-remove>Remove</button>
	</div>`;
}

function names(container: HTMLElement): string[] {
	return Array.from(container.querySelectorAll('input'), (input) => input.name);
}

function click(container: HTMLElement, selector: string): void {
	container.querySelector<HTMLElement>(selector)?.click();
}

describe('repeater behavior', () => {
	it('adds a row from the template with a dense index', () => {
		const container = repeater([row('0', 'a'), row('1', 'b')]);

		click(container, '[data-repeater-add]');

		const rows = container.querySelectorAll('[data-repeater-row]');
		const added = rows[2];

		expect(rows).toHaveLength(3);
		expect(added?.querySelector('input')?.name).toBe(`${NAME}[2]`);
		expect(added?.querySelector('input')?.id).toBe(`${ID}-2`);
		expect(added?.querySelector('label')?.getAttribute('for')).toBe(`${ID}-2`);
		expect(added?.querySelector('[data-repeater-label]')?.textContent).toBe('3.');
	});

	it('renumbers densely after removing a middle row', () => {
		const container = repeater([row('0', 'a'), row('1', 'b'), row('2', 'c')]);

		container.querySelectorAll<HTMLElement>('[data-repeater-remove]')[1]?.click();

		expect(names(container)).toEqual([`${NAME}[0]`, `${NAME}[1]`]);
		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'a',
			'c',
		]);
		expect(
			Array.from(container.querySelectorAll('[data-repeater-label]'), (label) => label.textContent),
		).toEqual(['1.', '2.']);
	});

	it('keeps accessible descriptions attached to their own row after removal', () => {
		const container = repeater([
			row('0', 'first', `<span id="${ID}-0-status">First status</span>`),
			row('1', 'second', `<span id="${ID}-1-status">Second status</span>`),
		]);
		container.querySelectorAll<HTMLInputElement>('input').forEach((input) => {
			input.setAttribute('aria-describedby', `${input.id}-status`);
		});
		click(container, '[data-repeater-remove]');

		const remaining = container.querySelector<HTMLInputElement>('input')!;
		expect(remaining.value).toBe('second');
		expect(document.getElementById(remaining.getAttribute('aria-describedby')!)?.textContent).toBe(
			'Second status',
		);
	});

	it('dispatches a bubbling change event on structural edits', () => {
		const container = repeater([row('0', 'a')]);
		let changes = 0;
		const count = (): void => {
			changes += 1;
		};

		document.addEventListener('change', count);
		click(container, '[data-repeater-add]');
		click(container, '[data-repeater-remove]');
		document.removeEventListener('change', count);

		expect(changes).toBe(2);
	});

	it('hides the add button at max rows and reveals it after a remove', () => {
		const container = repeater([row('0', 'a')], { max: 2 });
		const add = container.querySelector<HTMLElement>('[data-repeater-add]');

		click(container, '[data-repeater-add]');

		expect(container.querySelectorAll('[data-repeater-row]')).toHaveLength(2);
		expect(add?.hidden).toBe(true);

		click(container, '[data-repeater-remove]');

		expect(add?.hidden).toBe(false);
	});

	it('moves a row up and renumbers', () => {
		const container = repeater([row('0', 'a'), row('1', 'b'), row('2', 'c')]);
		const second = container.querySelectorAll<HTMLElement>('[data-repeater-row]')[1];

		second?.insertAdjacentHTML(
			'beforeend',
			'<button type="button" data-repeater-move="up">Up</button>',
		);
		click(container, '[data-repeater-move="up"]');

		expect(names(container)).toEqual([`${NAME}[0]`, `${NAME}[1]`, `${NAME}[2]`]);
		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'b',
			'a',
			'c',
		]);
	});

	it('keeps focus on the control that moved its row', () => {
		const container = repeater([
			row('0', 'a'),
			row('1', 'b', '<button type="button" data-repeater-move="up">Up</button>'),
		]);
		const up = container.querySelector<HTMLElement>('[data-repeater-move="up"]')!;
		up.focus();
		up.click();

		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'b',
			'a',
		]);
		expect(document.activeElement).toBe(up);
	});

	it('hands focus to the next row, else the previous one, else the add button on removal', () => {
		const container = repeater([row('0', 'a'), row('1', 'b')]);
		const removes = () => container.querySelectorAll<HTMLElement>('[data-repeater-remove]');

		removes()[0]!.focus();
		removes()[0]!.click();
		expect(document.activeElement).toBe(container.querySelector('input'));

		removes()[0]!.focus();
		removes()[0]!.click();
		expect(document.activeElement).toBe(container.querySelector('[data-repeater-add]'));
	});

	it('moves a row down and renumbers', () => {
		const container = repeater([row('0', 'a'), row('1', 'b')]);
		const first = container.querySelectorAll<HTMLElement>('[data-repeater-row]')[0];

		first?.insertAdjacentHTML(
			'beforeend',
			'<button type="button" data-repeater-move="down">Down</button>',
		);
		click(container, '[data-repeater-move="down"]');

		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'b',
			'a',
		]);
	});

	it('ignores a move past the edge and stays silent', () => {
		const container = repeater([row('0', 'a'), row('1', 'b')]);
		const first = container.querySelectorAll<HTMLElement>('[data-repeater-row]')[0];

		first?.insertAdjacentHTML(
			'beforeend',
			'<button type="button" data-repeater-move="up">Up</button>',
		);

		let changes = 0;
		const count = (): void => {
			changes += 1;
		};

		document.addEventListener('change', count);
		click(container, '[data-repeater-move="up"]');
		document.removeEventListener('change', count);

		expect(changes).toBe(0);
		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'a',
			'b',
		]);
	});

	it('stamps the template matching a typed add button', () => {
		const template = `
			<template data-repeater-template="App\\Node\\Quote">
				${row('__i__', 'quote')}
			</template>
			<template data-repeater-template="App\\Node\\Person">
				${row('__i__', 'person')}
			</template>`;

		document.body.innerHTML = `<div data-repeater data-name="${NAME}" data-id="${ID}">
			${template}
			<div data-repeater-footer>
				<button type="button" data-repeater-add="App\\Node\\Person">Add person</button>
			</div>
		</div>`;

		const container = document.querySelector<HTMLElement>('[data-repeater]');

		if (!container) {
			throw new Error('container missing');
		}

		click(container, '[data-repeater-add]');

		const stamped = container.querySelector('[data-repeater-row] input');

		expect(stamped?.getAttribute('value')).toBe('person');
		expect(stamped?.getAttribute('name')).toBe(`${NAME}[0]`);
	});

	it('fills a fresh uid into stamped rows', () => {
		const template = `<template data-repeater-template>
			<div data-repeater-row>
				<input type="hidden" data-repeater-uid name="${NAME}[__i__][uid]" value="">
				<input id="${ID}-__i__" name="${NAME}[__i__][title]" value="">
			</div>
		</template>`;
		const container = repeater([], { template });

		click(container, '[data-repeater-add]');
		click(container, '[data-repeater-add]');

		const uids = Array.from(
			container.querySelectorAll<HTMLInputElement>('[data-repeater-uid]'),
			(input) => input.value,
		);

		expect(uids).toHaveLength(2);
		expect(uids[0]).toMatch(/^[123456789bcdfghklmnpqrstvwxyz]{13}$/);
		expect(uids[0]).not.toBe(uids[1]);
		expect(
			container
				.querySelector('template')
				?.content.querySelector('[data-repeater-uid]')
				?.getAttribute('value'),
		).toBe('');
	});

	describe('translated row labels', () => {
		let uninstallContentLocales: () => void;

		beforeEach(() => {
			uninstallContentLocales = installContentLocales();
		});

		afterEach(() => {
			uninstallContentLocales();
		});

		function translated(index: string): string {
			const id = `${ID}-${index}-title`;

			return `<div data-repeater-row>
				<label for="${id}-en" data-locale-label-for="${id}">Title</label>
				<div class="cms-locale-variant" data-locale="en">
					<input id="${id}-en" name="${NAME}[${index}][fields][title][value][en]">
				</div>
				<div class="cms-locale-variant" data-locale="de" hidden>
					<input id="${id}-de" name="${NAME}[${index}][fields][title][value][de]">
				</div>
				<button type="button" data-repeater-remove>Remove</button>
				<button type="button" data-repeater-move="down">Down</button>
				<button type="button" data-repeater-duplicate>Duplicate</button>
			</div>`;
		}

		it.each([
			['adding a row', '[data-repeater-add]'],
			['removing a row', '[data-repeater-remove]'],
			['moving a row', '[data-repeater-move]'],
			['duplicating a row', '[data-repeater-duplicate]'],
		])('keeps labels on the selected translation after %s', (_operation, selector) => {
			const container = repeater([translated('0'), translated('1')], {
				template: `<template data-repeater-template>${translated('__i__')}</template>`,
			});
			const form = document.createElement('form');
			form.setAttribute('data-content-locale-scope', '');
			form.setAttribute('data-content-locale', 'en');
			form.innerHTML = `<select data-content-locale-control>
				<option value="en">English</option><option value="de">Deutsch</option>
			</select>`;
			document.body.append(form);
			form.append(container);
			const select = form.querySelector('select')!;
			select.value = 'de';
			select.dispatchEvent(new Event('change', { bubbles: true }));

			click(container, selector);

			for (const locale of ['en', 'de']) {
				select.value = locale;
				select.dispatchEvent(new Event('change', { bubbles: true }));

				for (const row of container.querySelectorAll('[data-repeater-row]')) {
					const input = row.querySelector<HTMLInputElement>(`[data-locale="${locale}"] input`)!;
					expect(row.querySelector('label')!.control).toBe(input);
					expect(input.closest<HTMLElement>('.cms-locale-variant')!.hidden).toBe(false);
				}
			}
		});
	});

	it('renumbers the data-name and data-id of nested containers', () => {
		const container = repeater([row('0', 'a'), nestedRow('1', 'b')]);

		container.querySelectorAll<HTMLElement>('[data-repeater-remove]')[0]?.click();

		const nested = container.querySelector<HTMLElement>('[data-repeater] [data-repeater]');

		expect(nested?.dataset.name).toBe(`${NAME}[0][items]`);
		expect(nested?.dataset.id).toBe(`${ID}-0-items`);
	});

	it('renumbers nested template content along with the row', () => {
		const container = repeater([row('0', 'a'), nestedRow('1', 'b')]);

		container.querySelectorAll<HTMLElement>('[data-repeater-remove]')[0]?.click();

		const nested = container.querySelector<HTMLElement>('[data-repeater] [data-repeater]');
		const templateInput = nested?.querySelector('template')?.content.querySelector('input');

		expect(templateInput?.name).toBe(`${NAME}[0][items][__i__]`);

		// End to end: the nested repeater must stamp correct names after
		// its row moved to a new index.
		nested?.querySelector<HTMLElement>('[data-repeater-add]')?.click();

		expect(names(nested as HTMLElement)).toEqual([`${NAME}[0][items][0]`, `${NAME}[0][items][1]`]);
	});

	it('collapses and expands a row body', () => {
		const container = repeater([
			`<div data-repeater-row>
				<button type="button" data-repeater-collapse aria-expanded="true">Title</button>
				<div data-repeater-body><input name="${NAME}[0]" value="a"></div>
			</div>`,
		]);
		const toggle = container.querySelector<HTMLElement>('[data-repeater-collapse]');
		const body = container.querySelector<HTMLElement>('[data-repeater-body]');

		toggle?.click();

		expect(body?.hidden).toBe(true);
		expect(toggle?.getAttribute('aria-expanded')).toBe('false');

		toggle?.click();

		expect(body?.hidden).toBe(false);
		expect(toggle?.getAttribute('aria-expanded')).toBe('true');
	});

	it('stamps into the row list and keeps the count line in step', () => {
		activate(catalog());
		document.body.innerHTML = `<div data-repeater data-name="${NAME}" data-id="${ID}">
			<div data-repeater-count>1 item</div>
			<div data-repeater-list>${row('0', 'a')}</div>
			<template data-repeater-template>${row('__i__')}</template>
			<div data-repeater-footer>
				<button type="button" data-repeater-add>Add</button>
			</div>
		</div>`;

		const container = document.querySelector<HTMLElement>('[data-repeater]');
		const list = container?.querySelector('[data-repeater-list]');
		const count = container?.querySelector('[data-repeater-count]');

		if (!container) {
			throw new Error('container missing');
		}

		click(container, '[data-repeater-add]');

		expect(list?.querySelectorAll(':scope > [data-repeater-row]')).toHaveLength(2);
		expect(list?.lastElementChild?.querySelector('input')?.name).toBe(`${NAME}[1]`);
		expect(count?.textContent).toBe('2 items');

		click(container, '[data-repeater-remove]');
		click(container, '[data-repeater-remove]');

		expect(count?.textContent).toBe('0 items');

		click(container, '[data-repeater-add]');

		expect(count?.textContent).toBe('1 item');
		expect(names(container)).toEqual([`${NAME}[0]`]);
	});

	it('counts rows in the plural forms of the panel language', () => {
		activate(
			new Translator({
				locale: 'pl',
				domains: [
					{
						domain: 'panel',
						plural: 'pl',
						messages: { 'field:item-count': [':count wpis', ':count wpisy', ':count wpisów'] },
					},
				],
			}),
		);
		document.body.innerHTML = `<div data-repeater data-name="${NAME}" data-id="${ID}">
			<div data-repeater-count>1 wpis</div>
			<div data-repeater-list>${row('0', 'a')}</div>
			<template data-repeater-template>${row('__i__')}</template>
			<div data-repeater-footer>
				<button type="button" data-repeater-add>Add</button>
			</div>
		</div>`;

		const container = document.querySelector<HTMLElement>('[data-repeater]');
		const count = container?.querySelector('[data-repeater-count]');

		if (!container) {
			throw new Error('container missing');
		}

		click(container, '[data-repeater-add]');

		expect(count?.textContent).toBe('2 wpisy');

		click(container, '[data-repeater-add]');
		click(container, '[data-repeater-add]');
		click(container, '[data-repeater-add]');

		expect(count?.textContent).toBe('5 wpisów');
	});

	function summaryRow(title: string, subtitle: string): string {
		return `<div data-repeater-row>
			<button type="button" data-repeater-collapse aria-expanded="true">
				<span data-repeater-title="${title}" data-fallback="Person">Person</span>
				<span data-repeater-subtitle="${subtitle}"></span>
			</button>
			<div data-repeater-body>
				<input type="hidden" name="${NAME}[0][uid]" value="u">
				<input type="text" value="alt text of an element control">
				<input type="text" name="${NAME}[0][fields][name][value][de]" value="">
				<input type="text" name="${NAME}[0][fields][name][value][en]" value="" hidden>
				<textarea name="${NAME}[0][fields][role][value][zxx]"></textarea>
				<dialog><input type="text" name="${NAME}[0][meta][x][zxx]" value="meta"></dialog>
				<div data-repeater data-name="${NAME}[0][tags]" data-id="${ID}-0-tags">
					<div data-repeater-row><input type="text" name="${NAME}[0][tags][0][fields][tag][value][zxx]" value="tag"></div>
				</div>
			</div>
		</div>`;
	}

	function type(input: Element | null, text: string): void {
		if (input instanceof HTMLInputElement || input instanceof HTMLTextAreaElement) {
			input.value = text;
			input.dispatchEvent(new Event('input', { bubbles: true }));
		}
	}

	it('refreshes only the summary line drawn from the changed sub-field', () => {
		const container = repeater([summaryRow('role', 'description')]);
		const title = container.querySelector<HTMLElement>('[data-repeater-title]');
		const subtitle = container.querySelector<HTMLElement>('[data-repeater-subtitle]');

		if (title && subtitle) {
			title.textContent = 'Erzieherin';
			subtitle.textContent = 'Rendered from richtext';
		}

		type(container.querySelector('textarea'), 'Leitung');

		expect(title?.textContent).toBe('Leitung');
		expect(subtitle?.textContent).toBe('Rendered from richtext');

		type(container.querySelector('input[name$="[name][value][de]"]'), 'Sofia');

		expect(title?.textContent).toBe('Leitung');
		expect(subtitle?.textContent).toBe('Rendered from richtext');

		type(container.querySelector('textarea'), '  ');

		expect(title?.textContent).toBe('Person');
	});

	it('lets a stamped row claim its lines from the first fields typed into', () => {
		const container = repeater([summaryRow('', '')]);
		const title = container.querySelector<HTMLElement>('[data-repeater-title]');
		const subtitle = container.querySelector<HTMLElement>('[data-repeater-subtitle]');

		type(container.querySelector('input[name$="[name][value][en]"]'), 'Only in English');

		expect(title?.textContent).toBe('Only in English');
		expect(title?.getAttribute('data-repeater-title')).toBe('name');
		expect(subtitle?.textContent).toBe('');

		type(container.querySelector('textarea'), 'Erzieherin');

		expect(subtitle?.textContent).toBe('Erzieherin');
		expect(subtitle?.getAttribute('data-repeater-subtitle')).toBe('role');

		type(container.querySelector('input[name$="[name][value][en]"]'), '');

		expect(title?.textContent).toBe('Person');
		expect(subtitle?.textContent).toBe('Erzieherin');

		// Unnamed, nested and meta inputs never feed a line.
		type(container.querySelector('input[name$="[tag][value][zxx]"]'), 'changed');
		type(container.querySelector('dialog input'), 'changed');

		expect(title?.textContent).toBe('Person');
		expect(subtitle?.textContent).toBe('Erzieherin');
	});

	it('closes a row action menu before moving its row', () => {
		const menu = `<button type="button" popovertarget="${ID}-0-actions">Actions</button>
			<div id="${ID}-0-actions" popover="auto" data-action-menu>
				<button type="button" data-repeater-move="down">Down</button>
			</div>`;
		const container = repeater([row('0', 'a', menu), row('1', 'b')]);
		click(container, '[popovertarget]');
		click(container, '[data-repeater-move="down"]');
		expect(container.querySelector('[data-action-menu]')?.matches(':popover-open')).toBe(false);
		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'b',
			'a',
		]);
	});

	it('reorders a row list by drag and enhances each list once', async () => {
		document.body.innerHTML = `<div data-repeater data-name="${NAME}" data-id="${ID}">
			<div data-repeater-list>${row('0', 'a')}${row('1', 'b')}</div>
			<div data-repeater-footer></div>
		</div>`;

		const container = document.querySelector<HTMLElement>('[data-repeater]');
		const list = container?.querySelector<HTMLElement>('[data-repeater-list]');

		if (!container || !list) {
			throw new Error('container missing');
		}

		document.dispatchEvent(new Event('htmx:after:swap'));
		await vi.waitFor(() => expect(sortable).toHaveBeenCalledTimes(1));
		document.dispatchEvent(new Event('htmx:after:swap'));
		await new Promise((resolve) => setTimeout(resolve, 0));

		expect(sortable).toHaveBeenCalledTimes(1);

		const [target, options] = sortable.mock.calls[0] as [
			HTMLElement,
			{
				handle: string;
				draggable: string;
				onEnd: (event: { oldIndex?: number; newIndex?: number }) => void;
			},
		];

		expect(target).toBe(list);
		expect(options.handle).toBe('[data-repeater-grip]');
		expect(options.draggable).toBe('[data-repeater-row]');

		let changes = 0;
		const count = (): void => {
			changes += 1;
		};

		document.addEventListener('change', count);

		// Sortable has already moved the node when onEnd fires.
		const rows = list.querySelectorAll<HTMLElement>('[data-repeater-row]');
		rows[1]?.after(rows[0] as HTMLElement);
		options.onEnd({ oldIndex: 0, newIndex: 1 });
		options.onEnd({ oldIndex: 1, newIndex: 1 });
		document.removeEventListener('change', count);

		expect(changes).toBe(1);
		expect(names(container)).toEqual([`${NAME}[0]`, `${NAME}[1]`]);
		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'b',
			'a',
		]);
	});

	it('stamps before or after the row an anchored add button sits in', () => {
		const anchored = (where: string): string =>
			`<button type="button" data-repeater-add data-repeater-insert="${where}">Insert</button>`;
		const container = repeater([
			row('0', 'a', anchored('before')),
			row('1', 'b', anchored('after')),
		]);

		container.querySelectorAll<HTMLElement>('[data-repeater-insert="before"]')[0]?.click();

		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'',
			'a',
			'b',
		]);
		expect(names(container)).toEqual([`${NAME}[0]`, `${NAME}[1]`, `${NAME}[2]`]);

		container.querySelector<HTMLElement>('[data-repeater-insert="after"]')?.click();

		expect(Array.from(container.querySelectorAll('input'), (input) => input.value)).toEqual([
			'',
			'a',
			'b',
			'',
		]);
		expect(names(container)).toEqual([`${NAME}[0]`, `${NAME}[1]`, `${NAME}[2]`, `${NAME}[3]`]);
	});

	it("appends when the anchored button belongs to another repeater's row", () => {
		const nestedTemplate = `<template data-repeater-template>${nestedRow('__i__', '')}</template>`;
		const container = repeater([nestedRow('0', 'a')], { template: nestedTemplate });
		const nested = container.querySelector<HTMLElement>('[data-repeater] [data-repeater]');
		const nestedFooter = nested?.querySelector('[data-repeater-footer]');

		// An anchored adder in the nested footer: its closest row is the
		// OUTER row, which is not a row of the nested container.
		nestedFooter?.insertAdjacentHTML(
			'beforeend',
			'<button type="button" data-repeater-add data-repeater-insert="before">Anchored</button>',
		);
		nested?.querySelector<HTMLElement>('[data-repeater-insert="before"]')?.click();

		expect(names(nested as HTMLElement)).toEqual([`${NAME}[0][items][0]`, `${NAME}[0][items][1]`]);
		expect(container.querySelectorAll(':scope > [data-repeater-row]')).toHaveLength(1);
	});

	it('focuses the first input of a stamped row and closes the menu it came from', () => {
		const menu = `<button type="button" popovertarget="${ID}-0-insert">Insert above</button>
			<div id="${ID}-0-insert" popover="auto" data-action-menu>
				<button type="button" data-repeater-add data-repeater-insert="before">Row</button>
			</div>`;
		const container = repeater([row('0', 'a', menu)]);
		click(container, '[popovertarget]');
		container.querySelector<HTMLElement>('[data-repeater-insert="before"]')?.click();

		const stamped = container.querySelector<HTMLElement>('[data-repeater-row]');

		expect(document.activeElement).toBe(stamped?.querySelector('input'));
		expect(container.querySelector('[data-action-menu]')?.matches(':popover-open')).toBe(false);
	});

	it('hands focus to the hosted control of a stamped row once it has mounted', async () => {
		const template = `<template data-repeater-template><div data-repeater-row>
			<input type="hidden" data-repeater-uid name="${NAME}[__i__][uid]">
			<cosray-host name="${NAME}[__i__][fields][body][json]"></cosray-host>
		</div></template>`;
		const container = repeater([], { template });
		click(container, '[data-repeater-add]');
		const stamped = container.querySelector<HTMLElement>('[data-repeater-row]')!;
		const host = stamped.querySelector<Host>('cosray-host')!;

		expect(document.activeElement).toBe(stamped);

		await host.ready;

		expect(document.activeElement).toBe(host.querySelector('[contenteditable]'));
	});

	it('leaves focus where the user moved it while a stamped control mounts', async () => {
		const template = `<template data-repeater-template><div data-repeater-row>
			<cosray-host name="${NAME}[__i__][fields][body][json]"></cosray-host>
		</div></template>`;
		const container = repeater([], { template });
		click(container, '[data-repeater-add]');
		const add = container.querySelector<HTMLElement>('[data-repeater-add]')!;
		add.focus();

		await container.querySelector<Host>('cosray-host')!.ready;

		expect(document.activeElement).toBe(add);
	});

	it('keeps a stamped row without inputs focusable only until focus moves on', () => {
		const template = `<template data-repeater-template><div data-repeater-row>
			<input type="hidden" data-repeater-uid name="${NAME}[__i__][uid]">
		</div></template>`;
		const container = repeater([], { template });
		click(container, '[data-repeater-add]');
		const stamped = container.querySelector<HTMLElement>('[data-repeater-row]')!;

		expect(document.activeElement).toBe(stamped);
		expect(stamped.getAttribute('tabindex')).toBe('-1');
		container.querySelector<HTMLElement>('[data-repeater-add]')?.focus();
		expect(stamped.hasAttribute('tabindex')).toBe(false);
	});

	it('duplicates a row after itself with its live values under a fresh uid', () => {
		const typed = (index: string, uid: string, text: string, tone: string): string =>
			`<div data-repeater-row>
				<input type="hidden" data-repeater-uid name="${NAME}[${index}][uid]" value="${uid}">
				<input type="hidden" name="${NAME}[${index}][type]" value="Note">
				<input name="${NAME}[${index}][fields][text]" value="${text}">
				<select name="${NAME}[${index}][fields][tone]">
					<option value="calm"${tone === 'calm' ? ' selected' : ''}>Calm</option>
					<option value="loud"${tone === 'loud' ? ' selected' : ''}>Loud</option>
				</select>
				<input type="checkbox" name="${NAME}[${index}][fields][on]">
				<input type="number" value="1">
				<button type="button" data-repeater-duplicate>Duplicate</button>
			</div>`;
		const container = repeater([typed('0', 'u-a', 'a', 'calm'), typed('1', 'u-b', 'b', 'loud')], {
			template: `<template data-repeater-template="Note">${typed('__i__', '', '', 'calm')}</template>`,
		});
		const text = (row: Element | undefined): HTMLInputElement | null | undefined =>
			row?.querySelector<HTMLInputElement>('input[name$="[fields][text]"]');
		const first = container.querySelector<HTMLElement>('[data-repeater-row]');

		// Edits live on the DOM, not in the attributes the server rendered.
		text(first ?? undefined)!.value = 'edited';
		first!.querySelector<HTMLSelectElement>('select')!.value = 'loud';
		first!.querySelector<HTMLInputElement>('input[type="checkbox"]')!.checked = true;
		// Unnamed controls mirror state and are not copied; the wrong one
		// would otherwise land in every one of them.
		first!.insertAdjacentHTML('beforeend', '<input type="number" value="9">');

		let stamped: EventTarget | null = null;

		document.addEventListener('repeater:stamp', (event) => {
			stamped = event.target;
		});
		click(container, '[data-repeater-duplicate]');

		const rows = container.querySelectorAll<HTMLElement>('[data-repeater-row]');
		const copy = rows[1];
		const uids = Array.from(
			container.querySelectorAll<HTMLInputElement>('[data-repeater-uid]'),
			(input) => input.value,
		);

		expect(rows).toHaveLength(3);
		expect(stamped).toBe(copy);
		expect(text(copy)?.value).toBe('edited');
		expect(text(copy)?.name).toBe(`${NAME}[1][fields][text]`);
		expect(copy?.querySelector<HTMLSelectElement>('select')?.value).toBe('loud');
		expect(copy?.querySelector<HTMLInputElement>('input[type="checkbox"]')?.checked).toBe(true);
		expect(copy?.querySelector<HTMLInputElement>('input[type="number"]')?.value).toBe('1');
		expect(uids[1]).not.toBe('');
		expect(uids[1]).not.toBe('u-a');
		expect(uids[2]).toBe('u-b');
		expect(text(rows[2])?.value).toBe('b');
		expect(text(rows[2])?.name).toBe(`${NAME}[2][fields][text]`);
	});

	it.each(['', '1', '0', null])(
		'preserves nullable checkbox choices when duplicating and moving rows (%s)',
		(selected) => {
			const choiceRow = (index: string, value: string | null): string => `<div data-repeater-row>
			${['', '1', '0'].map((choice) => `<input type="radio" name="${NAME}[${index}][flag]" value="${choice}" ${choice === value ? 'checked' : ''}>`).join('')}
			<button type="button" data-repeater-duplicate>Duplicate</button>
			<button type="button" data-repeater-move="down">Down</button>
		</div>`;
			const container = repeater([choiceRow('0', ''), choiceRow('1', '1')], {
				template: `<template data-repeater-template>${choiceRow('__i__', '')}</template>`,
			});
			container
				.querySelector('[data-repeater-row]')!
				.querySelectorAll<HTMLInputElement>('input')
				.forEach((input) => {
					input.checked = input.value === selected;
				});
			const values = () =>
				Array.from(
					container.querySelectorAll('[data-repeater-row]'),
					(row) => row.querySelector<HTMLInputElement>('input:checked')?.value ?? null,
				);

			click(container, '[data-repeater-duplicate]');
			expect(values()).toEqual([selected, selected, '1']);
			container.querySelectorAll<HTMLElement>('[data-repeater-move]')[1]!.click();
			expect(values()).toEqual([selected, '1', selected]);
		},
	);

	it('seeds a duplicated element host with the payload as edited on the source', () => {
		const hosted = (index: string, value: string): string =>
			`<div data-repeater-row>
				<input type="hidden" data-repeater-uid name="${NAME}[${index}][uid]" value="">
				<cosray-host name="${NAME}[${index}][fields][body][json]">
					<script type="application/json">{"value":"${value}"}</script>
				</cosray-host>
				<button type="button" data-repeater-duplicate>Duplicate</button>
			</div>`;
		const container = repeater([hosted('0', 'saved')], {
			template: `<template data-repeater-template>${hosted('__i__', '')}</template>`,
		});

		click(container, '[data-repeater-duplicate]');

		const scripts = container.querySelectorAll('cosray-host > script');

		expect(scripts).toHaveLength(2);
		expect(JSON.parse(scripts[1]?.textContent ?? '')).toEqual({ value: 'edited', assets: {} });
		expect(container.querySelectorAll('cosray-host')[1]?.getAttribute('name')).toBe(
			`${NAME}[1][fields][body][json]`,
		);
	});

	it('leaves nested add buttons alone when the outer repeater is full', () => {
		const template = `<template data-repeater-template>${nestedRow('__i__', '')}</template>`;
		const container = repeater([], { max: 1, template });

		click(container, ':scope > [data-repeater-footer] [data-repeater-add]');

		const outerAdd = container.querySelector<HTMLElement>(
			':scope > [data-repeater-footer] [data-repeater-add]',
		);
		const nestedAdd = container.querySelector<HTMLElement>(
			'[data-repeater] [data-repeater] [data-repeater-add]',
		);

		expect(outerAdd?.hidden).toBe(true);
		expect(nestedAdd?.hidden).toBe(false);
	});
});
