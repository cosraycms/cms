import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { install } from '../../src/behaviors/embed';
import { closeDialog } from '../../src/lib/dialogs';

let uninstall: (() => void) | null = null;
let posted: Array<[unknown, string]> = [];
const parent = {
	postMessage: (message: unknown, origin: string) => posted.push([message, origin]),
};

function render(created = false): void {
	document.body.innerHTML = `
		<div data-embed data-embed-uid="node-1"
			data-embed-origins='["https://admin.example", "https://other.example"]'
			${created ? 'data-embed-created' : ''}>
			<span id="editor-dirty" hidden></span>
			<output id="editor-status"></output>
			<button type="button" data-embed-cancel>Cancel</button>
		</div>
		<dialog data-dialog="embed-expired"><p>Over</p></dialog>
	`;
}

function expiredDialog(): HTMLDialogElement {
	return document.querySelector<HTMLDialogElement>('dialog[data-dialog="embed-expired"]')!;
}

beforeEach(() => {
	posted = [];
	vi.spyOn(window, 'parent', 'get').mockReturnValue(parent as unknown as Window);
});

afterEach(() => {
	uninstall?.();
	uninstall = null;
	document.body.innerHTML = '';
	vi.restoreAllMocks();
});

function types(): unknown[] {
	return posted
		.filter(([, origin]) => origin === 'https://admin.example')
		.map(([message]) => (message as { type: string }).type);
}

describe('embedded editor', () => {
	it('reports the unsaved-changes state to every allowed origin', async () => {
		render();
		uninstall = install();
		const indicator = document.getElementById('editor-dirty')!;

		indicator.hidden = false;
		await Promise.resolve();
		indicator.hidden = true;
		await Promise.resolve();

		expect(types()).toEqual(['cms-dirty', 'cms-pristine']);
		expect(posted.map(([, origin]) => origin)).toContain('https://other.example');
		expect(posted[0][0]).toEqual({ type: 'cms-dirty', uid: 'node-1' });
	});

	it('reports a successful save once and a cancel', () => {
		render();
		uninstall = install();
		document.getElementById('editor-status')!.classList.add('is-success');

		document.dispatchEvent(new Event('htmx:after:swap'));
		document.dispatchEvent(new Event('htmx:after:swap'));
		document.querySelector<HTMLButtonElement>('[data-embed-cancel]')!.click();

		expect(types()).toEqual(['cms-ok', 'cms-cancel']);
	});

	it('cancels on Escape', () => {
		render();
		uninstall = install();
		document.querySelector('[data-embed]')!.insertAdjacentHTML('beforeend', '<input name="title">');

		document
			.querySelector('input')!
			.dispatchEvent(
				new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
			);

		expect(types()).toEqual(['cms-cancel']);
	});

	it('leaves Escape to the overlay that closes on it', () => {
		render();
		uninstall = install();
		const escape = () =>
			document.body.dispatchEvent(
				new KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }),
			);
		const claim = (event: Event) => event.preventDefault();

		document.addEventListener('keydown', claim);
		escape();
		document.removeEventListener('keydown', claim);
		document.body.insertAdjacentHTML('beforeend', '<dialog open></dialog>');
		escape();
		document.querySelector('dialog')!.remove();
		document.body.insertAdjacentHTML('beforeend', '<div popover="auto"></div>');
		document.querySelector<HTMLElement>('[popover]')!.showPopover();
		escape();

		expect(posted).toEqual([]);
	});

	it('announces a node the embedded editor created', () => {
		render(true);
		uninstall = install();

		expect(posted[0][0]).toEqual({ type: 'cms-ok', uid: 'node-1', created: true });
	});

	it('tells the frame once its session is over', () => {
		document.body.innerHTML = `<section data-embed data-embed-expired
			data-embed-origins='["https://admin.example"]'></section>`;
		uninstall = install();

		expect(posted).toEqual([[{ type: 'cms-unauthorized', uid: null }, 'https://admin.example']]);
	});

	it('keeps the session alive while the editor is open', async () => {
		vi.useFakeTimers();
		const fetchMock = vi.fn().mockImplementation(async () => new Response(null, { status: 204 }));
		vi.stubGlobal('fetch', fetchMock);
		render();
		uninstall = install();

		await vi.advanceTimersByTimeAsync(5 * 60 * 1000);

		expect(fetchMock).toHaveBeenCalledWith('/panel/alive', {
			credentials: 'same-origin',
			headers: { 'X-Requested-With': 'xmlhttprequest' },
		});
		expect(posted).toEqual([]);
		expect(expiredDialog().open).toBe(false);

		vi.useRealTimers();
		vi.unstubAllGlobals();
	});

	it('tells the frame once its session is over and leaves the editor in place', async () => {
		vi.useFakeTimers();
		const reload = vi.fn();
		vi.spyOn(window, 'location', 'get').mockReturnValue({ ...window.location, reload } as Location);
		const fetchMock = vi
			.fn()
			.mockImplementation(
				async () =>
					new Response(null, { status: 401, headers: { 'HX-Trigger': 'cosray:embed-expired' } }),
			);
		vi.stubGlobal('fetch', fetchMock);
		render();
		uninstall = install();

		await vi.advanceTimersByTimeAsync(5 * 60 * 1000);

		expect(posted[0]).toEqual([
			{ type: 'cms-unauthorized', uid: 'node-1' },
			'https://admin.example',
		]);
		expect(expiredDialog().open).toBe(true);
		expect(reload).not.toHaveBeenCalled();
		expect(document.querySelector('[data-embed]')).not.toBeNull();

		// A save the server refuses afterwards says it again in the editor, not to the frame.
		closeDialog(expiredDialog());
		document.body.dispatchEvent(new CustomEvent('cosray:embed-expired', { bubbles: true }));
		await vi.advanceTimersByTimeAsync(5 * 60 * 1000);

		expect(expiredDialog().open).toBe(true);
		expect(types()).toEqual(['cms-unauthorized']);
		expect(fetchMock).toHaveBeenCalledOnce();

		closeDialog(expiredDialog());
		vi.useRealTimers();
		vi.unstubAllGlobals();
	});

	it('stays quiet outside an embedded editor', () => {
		document.body.innerHTML =
			'<span id="editor-dirty" hidden></span><output id="editor-status" class="is-success"></output>';
		uninstall = install();

		document.dispatchEvent(new Event('htmx:after:swap'));

		expect(posted).toEqual([]);
	});
});
