import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { activate } from '@celema/verba';
import { EVENT } from '../../src/behaviors/autosave';
import { install } from '../../src/behaviors/status';
import { install as installToasts } from '../../src/lib/toast';
import { catalog } from '../catalog';

beforeAll(() => activate(catalog()));

let uninstall: Array<() => void> = [];

function head(mine: string, draft = false, published = true): string {
	return `
		<button id="editor-status-dots" data-draft="${draft}" data-mine="${mine}">
			<span class="cms-stage-mark" data-stage="main" data-state="${published ? 'published' : 'unpublished'}"></span>
			<span class="cms-stage-mark" data-stage="mine" data-state="${mine}"></span>
			<span class="cms-status-dots-tooltip">
				<span class="cms-status-dots-row" data-stage="mine"><strong>Mine</strong> · <span class="cms-status-dots-text"></span></span>
			</span>
		</button>
		<div id="editor-actions" data-published="${published}" data-draft="${draft}">
			<button id="save" data-needs="mine"><span data-save-label data-normal="Save draft" data-conflict="Save anyway">Save draft</span></button>
			<button id="publish" data-publish>Publish</button>
		</div>`;
}

function summary(): string {
	return `
		<div id="editor-status-panel">
			<div id="mine-line" class="cms-status-summary-mine" data-stage="mine" data-state="none">
				<span data-stage-text></span>
			</div>
			<p id="idle" data-idle-hint></p>
		</div>
		<form id="node-editor-discard" data-autosave-drop></form>
		<label id="mine-too" data-discard-mine><input type="checkbox" checked /></label>`;
}

function autosave(state: string): void {
	document.dispatchEvent(new CustomEvent(EVENT, { detail: { state } }));
}

function mine(): string | undefined {
	return document.querySelector<HTMLElement>('#editor-status-dots > [data-stage="mine"]')?.dataset
		.state;
}

function disabled(id: string): boolean {
	return document.querySelector<HTMLButtonElement>(`#${id}`)!.disabled;
}

beforeEach(() => {
	document.body.innerHTML = '<div id="cms-toasts"></div>';
});

afterEach(() => {
	uninstall.forEach((off) => off());
	uninstall = [];
	document.body.innerHTML = '';
});

function hidden(id: string): boolean {
	return document.getElementById(id)!.hidden;
}

describe('status', () => {
	it('hides the head’s tooltip on Escape until focus leaves', () => {
		document.body.insertAdjacentHTML('beforeend', head('none'));
		uninstall.push(install());
		const dots = document.getElementById('editor-status-dots')!;
		dots.focus();

		document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
		expect(dots.hasAttribute('data-dismissed')).toBe(true);

		dots.blur();
		expect(dots.hasAttribute('data-dismissed')).toBe(false);
	});

	it('moves the user’s mark with the autosave and offers to save and publish', () => {
		document.body.insertAdjacentHTML('beforeend', head('none'));
		uninstall.push(install());

		expect(disabled('save')).toBe(true);
		expect(disabled('publish')).toBe(true);

		autosave('pending');
		expect(mine()).toBe('saving');
		expect(disabled('save')).toBe(false);
		expect(disabled('publish')).toBe(false);

		autosave('kept');
		expect(mine()).toBe('present');

		autosave('failed');
		expect(mine()).toBe('error');

		autosave('dropped');
		expect(mine()).toBe('none');
		expect(disabled('save')).toBe(true);
		expect(disabled('publish')).toBe(true);
	});

	it('words the time the edits were kept as the server words a time of today', () => {
		vi.useFakeTimers({ toFake: ['Date'] });
		vi.setSystemTime(new Date('2026-11-29T12:35:00Z'));
		document.documentElement.lang = 'de';
		document.documentElement.dataset.timezone = 'Europe/Berlin';
		document.body.insertAdjacentHTML('beforeend', head('none') + summary());
		uninstall.push(install());

		autosave('kept');

		expect(document.querySelector('#mine-line [data-stage-text]')?.textContent).toContain(
			'heute, 29.11., 13:35',
		);
		vi.useRealTimers();
		document.documentElement.lang = '';
		delete document.documentElement.dataset.timezone;
	});

	it('lets an unpublished node be published without edits', () => {
		document.body.insertAdjacentHTML('beforeend', head('none', false, false));
		uninstall.push(install());

		expect(disabled('save')).toBe(true);
		expect(disabled('publish')).toBe(false);
	});

	it('shows the unsaved line in the status tab only while there are edits', () => {
		document.body.insertAdjacentHTML('beforeend', head('none', true) + summary());
		uninstall.push(install());

		expect(hidden('mine-line')).toBe(true);
		expect(hidden('idle')).toBe(false);
		expect(hidden('mine-too')).toBe(true);

		autosave('pending');
		expect(hidden('mine-line')).toBe(false);
		expect(document.getElementById('mine-line')?.dataset.state).toBe('saving');
		expect(hidden('idle')).toBe(true);
		expect(hidden('mine-too')).toBe(false);
	});

	it('keeps the user’s edits with the discarded draft when asked to', () => {
		document.body.insertAdjacentHTML('beforeend', head('present', true) + summary());
		uninstall.push(install());
		const form = document.getElementById('node-editor-discard')!;
		const box = document.querySelector<HTMLInputElement>('#mine-too input')!;

		expect(form.hasAttribute('data-autosave-drop')).toBe(true);

		box.click();
		expect(form.hasAttribute('data-autosave-drop')).toBe(false);

		box.click();
		expect(form.hasAttribute('data-autosave-drop')).toBe(true);
	});

	it('asks before loading a version or discarding the draft only while there are edits', () => {
		document.body.insertAdjacentHTML('beforeend', head('none', true) + summary());
		document.getElementById('editor-status-panel')!.insertAdjacentHTML(
			'beforeend',
			`<button id="load" type="button" form="history" popovertarget="ask" data-asks-mine>Load</button>
			<button id="discard" type="button" form="node-editor-discard" popovertarget="ask" data-asks-mine
				data-name-asks="Discard draft…" data-name-now="Discard draft"
				data-label-asks="Discard…" data-label-now="Discard"><span data-label>Discard…</span></button>`,
		);
		uninstall.push(install());
		const load = document.querySelector<HTMLButtonElement>('#load')!;
		const discard = document.querySelector<HTMLButtonElement>('#discard')!;

		expect(load.type).toBe('submit');
		expect(discard.type).toBe('submit');
		expect(discard.textContent).toBe('Discard');
		expect(discard.getAttribute('aria-label')).toBe('Discard draft');

		autosave('pending');
		expect(load.type).toBe('button');
		expect(discard.type).toBe('button');
		expect(discard.textContent).toBe('Discard…');
		expect(discard.getAttribute('aria-label')).toBe('Discard draft…');

		autosave('dropped');
		expect(load.type).toBe('submit');
		expect(discard.textContent).toBe('Discard');
	});

	it('keeps a conflict, saves only anyway and never publishes', () => {
		document.body.insertAdjacentHTML('beforeend', head('conflict', true));
		uninstall.push(install());

		expect(document.querySelector('#save')?.textContent).toBe('Save anyway');
		expect(document.querySelector<HTMLButtonElement>('#save')?.name).toBe('force');
		autosave('kept');
		expect(mine()).toBe('conflict');
		expect(disabled('publish')).toBe(true);
	});

	it('lets a draft be published without edits', () => {
		document.body.insertAdjacentHTML('beforeend', head('none', true));
		uninstall.push(install());

		expect(disabled('save')).toBe(true);
		expect(disabled('publish')).toBe(false);
	});

	it('says a form succeeded once, for its own request', () => {
		document.body.insertAdjacentHTML(
			'beforeend',
			'<form id="discard" data-done-toast="Discarded"></form>',
		);
		uninstall.push(install(), installToasts());
		const form = document.getElementById('discard')!;
		const request = (method: string, status: number) =>
			form.dispatchEvent(
				new CustomEvent('htmx:after:request', {
					bubbles: true,
					detail: { ctx: { sourceElement: form, request: { method }, response: { status } } },
				}),
			);

		request('POST', 200);
		request('GET', 200);
		request('POST', 409);

		expect(
			Array.from(
				document.querySelectorAll('#cms-toasts .cms-toasts-message'),
				(t) => t.textContent,
			),
		).toEqual(['Discarded']);
	});
});
