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

	it('tells the frame to close after a save from the button that closes, and only then', () => {
		render();
		uninstall = install();
		const embed = document.querySelector('[data-embed]')!;
		embed.insertAdjacentHTML(
			'beforeend',
			`<form id="form"></form>
			<button form="form" data-editor-submit>Save</button>
			<button form="form" data-editor-submit data-embed-close>Save and close</button>`,
		);
		const form = document.querySelector('form')!;
		const [save, saveAndClose] = document.querySelectorAll('button[form]');
		const saved = () => {
			const status = document.createElement('output');
			status.id = 'editor-status';
			status.className = 'is-success';
			document.getElementById('editor-status')!.replaceWith(status);
			document.dispatchEvent(new Event('htmx:after:swap'));
		};
		const failed = () => {
			document
				.getElementById('editor-status')!
				.replaceWith(Object.assign(document.createElement('output'), { id: 'editor-status' }));
			document.dispatchEvent(new Event('htmx:after:swap'));
		};
		form.addEventListener('submit', (event) => event.preventDefault());

		form.requestSubmit(saveAndClose as HTMLButtonElement);
		failed();
		form.requestSubmit(save as HTMLButtonElement);
		saved();
		form.requestSubmit(saveAndClose as HTMLButtonElement);
		saved();

		expect(
			posted.filter(([, origin]) => origin === 'https://admin.example').map(([m]) => m),
		).toEqual([
			{ type: 'cms-ok', uid: 'node-1' },
			{ type: 'cms-ok', uid: 'node-1', close: true },
		]);
	});

	it('tells the frame to close once the node it created with the button that closes opens', () => {
		render();
		uninstall = install();
		document
			.querySelector('[data-embed]')!
			.insertAdjacentHTML(
				'beforeend',
				'<form id="form"></form><button form="form" data-embed-close>Save and close</button>',
			);
		const form = document.querySelector('form')!;
		form.addEventListener('submit', (event) => event.preventDefault());

		form.requestSubmit(document.querySelector<HTMLButtonElement>('[data-embed-close]'));
		// htmx swaps in the new node's editor.
		document.querySelector('[data-embed]')!.setAttribute('data-embed-created', '');
		document.dispatchEvent(new Event('htmx:after:swap'));

		expect(posted[0][0]).toEqual({ type: 'cms-ok', uid: 'node-1', created: true, close: true });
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

	describe('the height it needs', () => {
		let frames: FrameRequestCallback[] = [];
		const resizers: Array<() => void> = [];

		beforeEach(() => {
			frames = [];
			resizers.length = 0;
			vi.stubGlobal(
				'ResizeObserver',
				class {
					constructor(callback: () => void) {
						resizers.push(callback);
					}
					observe = vi.fn();
					disconnect = vi.fn();
				},
			);
			vi.stubGlobal('requestAnimationFrame', (callback: FrameRequestCallback) => {
				frames.push(callback);
				return frames.length;
			});
			vi.stubGlobal('cancelAnimationFrame', () => undefined);
		});

		afterEach(() => {
			vi.unstubAllGlobals();
		});

		function flush(): void {
			const pending = frames;
			frames = [];
			pending.forEach((callback) => callback(0));
		}

		// A frame of 800px whose head takes 60px: the pane scrolls the other 740.
		function editor(content: number): HTMLElement {
			document.body.innerHTML = `
				<div data-embed data-embed-uid="node-1" data-embed-origins='["https://admin.example"]'
					class="cms-node">
					<header class="cms-page-head"></header>
					<div class="cms-node-pane-scroll" style="padding-top: 32px; padding-bottom: 48px">
						<div class="cms-node-column"></div>
					</div>
				</div>
			`;
			resize(document.documentElement, 800);
			resize(document.querySelector<HTMLElement>('.cms-node-pane-scroll')!, 740);
			const column = document.querySelector<HTMLElement>('.cms-node-column')!;
			resize(column, content);

			return column;
		}

		function resize(element: Element, height: number): void {
			vi.spyOn(element, 'getBoundingClientRect').mockReturnValue({
				top: 0,
				bottom: height,
				height,
			} as DOMRect);
		}

		function heights(): unknown[] {
			return posted
				.map(([message]) => message as { type: string; height?: number })
				.filter((message) => message.type === 'cms-resize')
				.map((message) => message.height);
		}

		it('reports what the content needs, not what the pane fills', () => {
			editor(200);
			uninstall = install();
			flush();

			// The head's 60px, the pane's padding and the column.
			expect(heights()).toEqual([60 + 32 + 200 + 48]);
			expect(posted[0][0]).toEqual({ type: 'cms-resize', uid: 'node-1', height: 340 });
		});

		it('reports again when the content changes, and only then', () => {
			const column = editor(200);
			uninstall = install();
			flush();

			resizers.forEach((callback) => callback());
			flush();
			resize(column, 1500.4);
			resizers.forEach((callback) => callback());
			flush();

			expect(heights()).toEqual([340, 1641]);
		});

		it('keeps its height where the frame ends between whole pixels', () => {
			// At a device pixel ratio of 1.25, a frame of 1050px ends at 1050.4 and
			// one of 1049px at 1048.8, while their whole-pixel sizes round apart.
			editor(906);
			const scroller = document.querySelector<HTMLElement>('.cms-node-pane-scroll')!;
			resize(document.documentElement, 1050.4);
			resize(scroller, 986.8);
			vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(1050);
			vi.spyOn(scroller, 'clientHeight', 'get').mockReturnValue(987);
			uninstall = install();
			flush();

			resize(document.documentElement, 1048.8);
			resize(scroller, 985.2);
			vi.spyOn(document.documentElement, 'clientHeight', 'get').mockReturnValue(1049);
			vi.spyOn(scroller, 'clientHeight', 'get').mockReturnValue(985);
			resizers.forEach((callback) => callback());
			flush();

			// The head's 63.6px, the pane's padding and the column, rounded up once.
			expect(heights()).toEqual([1050]);
		});

		it('asks for room for an open menu and as much as there is for a dialog', () => {
			editor(200);
			uninstall = install();
			flush();

			const menu = document.createElement('div');
			menu.setAttribute('popover', 'auto');
			document.body.append(menu);
			resize(menu, 500);
			menu.showPopover();
			document.dispatchEvent(new Event('toggle'));
			flush();
			menu.hidePopover();
			vi.spyOn(window.screen, 'availHeight', 'get').mockReturnValue(1200);
			const dialog = document.createElement('dialog');
			document.body.append(dialog);
			dialog.setAttribute('open', '');
			document.dispatchEvent(new Event('toggle'));
			flush();

			expect(heights()).toEqual([340, 516, 1200]);
		});

		it('says nothing where there is no editor to measure', () => {
			render();
			uninstall = install();
			flush();

			expect(posted).toEqual([]);
		});
	});

	it('stays quiet outside an embedded editor', () => {
		document.body.innerHTML =
			'<span id="editor-dirty" hidden></span><output id="editor-status" class="is-success"></output>';
		uninstall = install();

		document.dispatchEvent(new Event('htmx:after:swap'));

		expect(posted).toEqual([]);
	});
});
