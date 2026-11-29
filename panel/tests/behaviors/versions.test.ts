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
