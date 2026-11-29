import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import { activate } from '@celema/verba';
import { install } from '../../src/behaviors/versions';
import { catalog } from '../catalog';

beforeAll(() => activate(catalog()));

const ajax = vi.fn();
let uninstall: () => void;

const ENTRIES = `
	<div data-tabs data-history>
		<ol role="tablist" aria-orientation="vertical">
			<li role="presentation"><div role="tab" aria-disabled="true">Hidden</div></li>
			<li role="presentation"><button id="saved" role="tab" aria-controls="p-saved" aria-selected="true" tabindex="0">Saved</button></li>
			<li role="presentation"><button id="created" role="tab" aria-controls="p-created" aria-selected="false" tabindex="-1">Created</button></li>
		</ol>
		<section id="p-saved" role="tabpanel"></section>
		<section id="p-created" role="tabpanel" hidden></section>
	</div>`;

beforeEach(() => {
	HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
		this.open = true;
	};
	HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
		this.open = false;
	};
	Element.prototype.scrollIntoView ??= () => {};
	vi.stubGlobal('htmx', { ajax });
	vi.stubGlobal('CSS', { escape: (value: string) => value });
	document.body.innerHTML = `
		<button id="all" data-history-open="/panel/node/n/history" data-history-title="History">Full history…</button>
		<button id="more" popovertarget="menu">More</button>
		<div id="menu" data-action-menu popover>
			<button id="item" data-history-open="/panel/node/n/history" data-history-title="History">History…</button>
		</div>
		<form id="node-editor-history"></form>`;
	uninstall = install();
});

afterEach(() => {
	uninstall();
	ajax.mockReset();
	vi.unstubAllGlobals();
	document.body.innerHTML = '';
});

function open(id: string): HTMLElement {
	const button = document.getElementById(id)!;
	button.focus();
	button.click();

	return document.querySelector<HTMLElement>('dialog.cms-modal .cms-modal-host')!;
}

function loaded(host: HTMLElement): void {
	host.innerHTML = ENTRIES;
	document.dispatchEvent(new CustomEvent('htmx:after:swap', { detail: { ctx: { target: host } } }));
}

it('loads the history into a modal named until its heading arrives and focuses the chosen entry', () => {
	const host = open('all');

	expect(ajax).toHaveBeenCalledWith(
		'GET',
		'/panel/node/n/history',
		expect.objectContaining({ target: host, swap: 'innerHTML' }),
	);
	expect(host.closest('dialog')?.getAttribute('aria-label')).toBe('History');

	loaded(host);

	expect(document.activeElement?.id).toBe('saved');
});

it('moves through the entries with the keys inside the modal', () => {
	const host = open('all');
	loaded(host);

	document
		.getElementById('saved')!
		.dispatchEvent(
			new KeyboardEvent('keydown', { key: 'ArrowDown', bubbles: true, cancelable: true }),
		);

	expect(document.activeElement?.id).toBe('created');
	expect(document.getElementById('p-created')!.hidden).toBe(false);
});

it('returns focus to the menu’s button and closes as a version loads', () => {
	const host = open('item');
	loaded(host);
	const dialog = host.closest('dialog')!;

	document.getElementById('node-editor-history')!.dispatchEvent(
		new CustomEvent('htmx:before:request', {
			bubbles: true,
			detail: { ctx: { sourceElement: document.getElementById('node-editor-history') } },
		}),
	);

	expect(dialog.isConnected).toBe(false);
	expect(document.activeElement?.id).toBe('more');
});

const DETAILS = `
	<div data-tabs data-history data-history-against="online">
		<ol role="tablist" aria-orientation="vertical">
			<li role="presentation"><button id="saved" role="tab" aria-controls="p-saved" aria-selected="true" tabindex="0">Saved</button></li>
			<li role="presentation"><button id="created" role="tab" aria-controls="p-created" aria-selected="false" tabindex="-1">Created</button></li>
		</ol>
		<section id="p-saved" role="tabpanel">
			<div role="group">
				<button data-against="previous" data-revision="1" aria-pressed="false">Version before</button>
				<button data-against="online" data-revision="2" aria-pressed="false">Online version</button>
				<button data-against="current" data-revision="3" aria-pressed="false">Current state</button>
			</div>
			<div data-diff="/panel/node/n/history/2/diff" data-diff-failed="Could not load"><ul><li>Title</li></ul></div>
			<p data-diff-status data-loading="Loading" data-loaded="Loaded"></p>
		</section>
		<section id="p-created" role="tabpanel" hidden>
			<div role="group">
				<button data-against="current" data-revision="3" aria-pressed="false">Current state</button>
			</div>
			<div data-diff="/panel/node/n/history/1/diff" data-diff-failed="Could not load"><ul><li>Title</li></ul></div>
			<p data-diff-status data-loading="Loading" data-loaded="Loaded"></p>
		</section>
	</div>`;

function comparing(host: HTMLElement): void {
	host.innerHTML = DETAILS;
	document.dispatchEvent(new CustomEvent('htmx:after:swap', { detail: { ctx: { target: host } } }));
}

function pressed(panel: string): string[] {
	return Array.from(
		document.querySelectorAll<HTMLElement>(`#${panel} [data-against][aria-pressed="true"]`),
		(option) => option.dataset.against ?? '',
	);
}

async function settled(): Promise<void> {
	await new Promise((resolve) => setTimeout(resolve, 0));
	await new Promise((resolve) => setTimeout(resolve, 0));
}

it('compares the chosen entry with the baseline asked for and keeps it while the dialog is open', async () => {
	const fetched = vi.fn(
		async (url: string | URL) =>
			new Response(`<div class="cms-diff">${new URL(url).searchParams.get('against')}</div>`),
	);
	vi.stubGlobal('fetch', fetched);
	const host = open('all');
	comparing(host);
	await settled();

	expect(pressed('p-saved')).toEqual(['online']);
	expect(String(fetched.mock.calls[0][0])).toContain('/panel/node/n/history/2/diff?against=2');
	expect(document.querySelector('#p-saved [data-diff]')?.textContent).toBe('2');
	expect(document.querySelector('#p-saved [data-diff-status]')?.textContent).toBe('Loaded');

	const before = document.querySelector<HTMLButtonElement>('#p-saved [data-against="previous"]')!;
	before.focus();
	before.click();
	await settled();

	expect(pressed('p-saved')).toEqual(['previous']);
	expect(document.querySelector('#p-saved [data-diff]')?.textContent).toBe('1');
	expect(document.activeElement).toBe(before);

	document.getElementById('p-saved')!.hidden = true;
	document.getElementById('p-created')!.hidden = false;
	await settled();

	expect(pressed('p-created')).toEqual(['current']);
	expect(document.querySelector('#p-created [data-diff]')?.textContent).toBe('3');
});

it('keeps the list of changed fields and says so where the comparison fails', async () => {
	vi.stubGlobal(
		'fetch',
		vi.fn(async () => new Response('', { status: 500 })),
	);
	const host = open('all');
	comparing(host);
	await settled();

	const box = document.querySelector('#p-saved [data-diff]')!;
	expect(box.querySelector('li')?.textContent).toBe('Title');
	expect(box.textContent).toContain('Could not load');
	expect(box.hasAttribute('aria-busy')).toBe(false);
});
