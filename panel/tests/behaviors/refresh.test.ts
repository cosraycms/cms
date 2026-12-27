import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { install as installAutosave } from '../../src/behaviors/autosave';
import { install as installDirty } from '../../src/behaviors/dirty';
import { install } from '../../src/behaviors/refresh';

vi.mock('../../src/lib/locale.js', () => ({ __: (id: string) => id }));
vi.mock('../../src/lib/runtime.js', () => ({ assetsBase: () => '/panel/assets/old/' }));

const reload = vi.fn();
let uninstall: (() => void)[] = [];

beforeEach(() => {
	document.body.innerHTML = `
		<a href="/panel/users">Users</a>
		<form action="/panel/users"></form>
		<main id="main"></main>
		<div id="dialog"></div>`;
	vi.stubGlobal('location', { ...window.location, reload });
	uninstall = [install(), installDirty(), installAutosave()];
});

afterEach(() => {
	uninstall.forEach((stop) => stop());
	vi.unstubAllGlobals();
	reload.mockClear();
	document.body.innerHTML = '';
});

interface Swap {
	assets?: string;
	source?: string;
	target?: string;
	push?: string;
}

/** Announces a swap and says whether it goes ahead, and what it swaps in. */
function swap({ assets = 'new', source = 'a', target = '#main', push }: Swap = {}) {
	const template = document.createElement('template');
	template.innerHTML = `<h1>Users</h1><meta name="panel-assets" content="/panel/assets/${assets}/">`;
	const task = {
		type: 'main',
		target: document.querySelector(target),
		fragment: template.content,
	};
	const event = new CustomEvent('htmx:before:swap', {
		cancelable: true,
		detail: { ctx: { sourceElement: document.querySelector(source), push }, tasks: [task] },
	});

	return { swapped: document.dispatchEvent(event), html: template.innerHTML };
}

function edit(autosave: boolean): void {
	document.querySelector('#main')!.innerHTML = `
		${autosave ? '<div id="editor-autosave" data-url="/autosave"></div>' : ''}
		<form id="node-editor-form"><input name="title"></form>`;
	document.querySelector('input')!.dispatchEvent(new Event('input', { bubbles: true }));
}

/** Whether the browser would ask before it leaves the page. */
function asks(): boolean {
	return !window.dispatchEvent(new Event('beforeunload', { cancelable: true }));
}

describe('refresh behavior', () => {
	it('reloads when a link brings a page of other assets', () => {
		expect(swap().swapped).toBe(false);
		expect(reload).toHaveBeenCalledOnce();
	});

	it('swaps a page of the same assets, without the mark', () => {
		expect(swap({ assets: 'old' })).toEqual({ swapped: true, html: '<h1>Users</h1>' });
		expect(reload).not.toHaveBeenCalled();
	});

	it.each([
		['the answer to a form', { source: 'form' }],
		['a page shown in a dialog', { target: '#dialog' }],
		['a link that keeps the address', { push: 'false' }],
	])('swaps %s', (_name, options) => {
		expect(swap(options)).toEqual({ swapped: true, html: '<h1>Users</h1>' });
		expect(reload).not.toHaveBeenCalled();
	});

	it('does not ask again about edits the user already gave up', () => {
		edit(false);
		expect(asks()).toBe(true);

		swap();

		expect(reload).toHaveBeenCalledOnce();
		expect(asks()).toBe(false);
	});

	it('waits for the next link while an autosave is on its way', () => {
		edit(true);

		expect(swap().swapped).toBe(true);
		expect(reload).not.toHaveBeenCalled();
	});
});
