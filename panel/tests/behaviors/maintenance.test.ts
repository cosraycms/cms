import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { EVENT as AUTOSAVE_EVENT } from '../../src/behaviors/autosave';
import { install } from '../../src/behaviors/maintenance';
import { noticeRefusal } from '../../src/lib/csrf';

vi.mock('../../src/lib/locale.js', () => ({ __: (id: string) => id }));

let uninstall: () => void;

function notice(): HTMLElement {
	return document.getElementById('cms-maintenance')!;
}

function toasts(): string[] {
	return Array.from(document.querySelectorAll('#cms-toasts > *')).map(
		(toast) => toast.textContent?.trim() ?? '',
	);
}

function refusal(): Response {
	return new Response('', { status: 503, headers: { 'HX-Trigger': 'cosray:maintenance' } });
}

function finish(method: string, status: number): void {
	document.dispatchEvent(
		new CustomEvent('htmx:after:request', {
			detail: { ctx: { request: { method }, response: { status } } },
		}),
	);
}

function autosave(state: string): void {
	document.dispatchEvent(new CustomEvent(AUTOSAVE_EVENT, { detail: { state } }));
}

beforeEach(() => {
	document.body.innerHTML = '<div id="cms-maintenance" hidden></div><form></form>';
	uninstall = install();
});

afterEach(() => {
	uninstall();
	document.body.replaceChildren();
});

describe('maintenance behavior', () => {
	it('shows the notice and says that a refused save changed nothing', () => {
		// htmx raises the event of the response header on the form.
		document
			.querySelector('form')!
			.dispatchEvent(new CustomEvent('cosray:maintenance', { bubbles: true }));

		expect(notice().hidden).toBe(false);
		expect(toasts().join()).toContain('maintenance:refused');
	});

	it('says that a page was not loaded and closes a dialog left empty', () => {
		const refuse = (selector: string) =>
			document
				.querySelector(selector)!
				.dispatchEvent(
					new CustomEvent('cosray:maintenance', { bubbles: true, detail: { reads: true } }),
				);
		document.body.insertAdjacentHTML(
			'beforeend',
			`<a href="/panel/media">Media</a>
			<dialog id="filled" open><div><p>Loaded</p></div></dialog>
			<dialog id="empty" open><div></div></dialog>`,
		);
		const dialog = (id: string) => document.getElementById(id) as HTMLDialogElement;
		dialog('empty').close = vi.fn();
		dialog('filled').close = vi.fn();

		refuse('#filled div');
		expect(dialog('filled').close).not.toHaveBeenCalled();
		refuse('#empty div');
		expect(dialog('empty').close).toHaveBeenCalledOnce();

		document.querySelectorAll('dialog').forEach((element) => element.remove());
		refuse('a');
		expect(notice().hidden).toBe(false);
		expect(toasts().at(-1)).toContain('maintenance:unavailable');
	});

	it('shows only the notice for a request the user did not make', () => {
		expect(noticeRefusal(refusal(), { quiet: true })).toBe(true);

		expect(notice().hidden).toBe(false);
		expect(toasts()).toEqual([]);
	});

	it('takes only the answer of maintenance mode for a refusal', () => {
		expect(noticeRefusal(new Response('', { status: 503 }))).toBe(false);
		expect(notice().hidden).toBe(true);
	});

	it('hides the notice once a write passes', () => {
		notice().hidden = false;

		finish('GET', 200);
		finish('POST', 503);
		expect(notice().hidden).toBe(false);

		finish('POST', 200);
		expect(notice().hidden).toBe(true);
	});

	it('hides the notice once an autosave passes', () => {
		notice().hidden = false;

		autosave('saving');
		autosave('failed');
		expect(notice().hidden).toBe(false);

		autosave('kept');
		expect(notice().hidden).toBe(true);
	});

	it('keeps the notice for a browser that passes during the mode', () => {
		notice().hidden = false;
		notice().toggleAttribute('data-passes', true);

		finish('POST', 200);
		autosave('kept');

		expect(notice().hidden).toBe(false);
	});
});
