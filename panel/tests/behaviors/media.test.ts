import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { CosrayBridge, UploadResult } from '../../src/types/bridge';
import { install } from '../../src/behaviors/media.js';

vi.mock('../../src/lib/locale.js', () => ({
	__: (id: string) => id,
	__n: (one: string, many: string, count: number) => (count === 1 ? one : many),
}));

let uninstall: () => void;
const ajax =
	vi.fn<(verb: string, path: string, context?: Record<string, unknown>) => Promise<void>>();
const upload = vi.fn<CosrayBridge['upload']>();
const toastError = vi.fn<(message: string) => void>();

function screen(detail = '', focal?: { x: number; y: number }): HTMLElement {
	document.body.innerHTML = `
		<div data-media>
			<button type="button" data-media-upload><span data-media-upload-label>Upload</span></button>
			<input type="file" multiple hidden data-media-upload-input />
			<form class="cms-page-search" method="get" action="/panel/media" data-media-keep-file>
				<input type="hidden" name="kind" value="image" />
				<input type="hidden" name="file" value="a" />
				<input type="search" name="q" value="" />
			</form>
			<a href="/panel/media?kind=image&amp;file=a" data-media-keep-file>Reset</a>
			<section class="cms-dropzone" data-media-drop>
				<div data-media-grid>
					<a data-media-tile="a" class="cms-asset-grid-tile is-active" href="?file=a"></a>
					<a data-media-tile="b" class="cms-asset-grid-tile" href="?file=b"></a>
				</div>
			</section>
			<div id="media-detail" data-media-detail="${detail}">
				<form>
					<div data-media-stage data-source="/preview.jpg" data-url="/a.jpg" data-width="200" data-height="100">
						<div class="placeholder"></div>
						<input type="hidden" data-media-focal-x value="${focal?.x ?? ''}" />
						<input type="hidden" data-media-focal-y value="${focal?.y ?? ''}" />
					</div>
				</form>
			</div>
		</div>`;

	return document.querySelector('[data-media]')!;
}

function files(...names: string[]): File[] {
	return names.map(
		(name) =>
			new File(['x'], name, { type: name.endsWith('.png') ? 'image/png' : 'application/pdf' }),
	);
}

function drop(zone: Element, type: string, list: File[] = files('a.png')): void {
	const event = new Event(type, { bubbles: true, cancelable: true });
	Object.defineProperty(event, 'dataTransfer', { value: { types: ['Files'], files: list } });
	zone.dispatchEvent(event);
}

beforeEach(() => {
	window.Cosray = {
		upload,
		toast: { success: vi.fn(), error: toastError },
	} as unknown as CosrayBridge;
	vi.stubGlobal('htmx', { ajax });
	ajax.mockResolvedValue();
	history.replaceState(null, '', '/panel/media?kind=image&page=3');
	uninstall = install();
});

afterEach(() => {
	uninstall();
	vi.unstubAllGlobals();
	vi.clearAllMocks();
	delete window.Cosray;
	document.body.innerHTML = '';
});

describe('media tiles', () => {
	it('marks the tile of the detail htmx swapped in', () => {
		screen('b');

		document.dispatchEvent(new Event('htmx:after:swap'));

		expect(document.querySelector('[data-media-tile="a"]')!.classList.contains('is-active')).toBe(
			false,
		);
		expect(document.querySelector('[data-media-tile="b"]')!.classList.contains('is-active')).toBe(
			true,
		);
	});
});

describe('screen requests', () => {
	function configure(source: Element, action: string, body: FormData) {
		const request = { method: 'GET', action, body };
		source.dispatchEvent(
			new CustomEvent('htmx:config:request', { bubbles: true, detail: { ctx: { request } } }),
		);

		return request;
	}

	it('carries the file the URL holds now, not the one the page rendered with', () => {
		screen('b');
		history.replaceState(null, '', '/panel/media?kind=image&file=b');
		const form = document.querySelector<HTMLFormElement>('form.cms-page-search')!;

		const request = configure(form, '/panel/media', new FormData(form));

		expect(request.body.get('file')).toBe('b');
		expect(request.body.get('kind')).toBe('image');
		expect(request.action).toBe('/panel/media');
	});

	it('drops the file from a link once nothing is selected', () => {
		screen();
		history.replaceState(null, '', '/panel/media?kind=image');
		const link = document.querySelector<HTMLAnchorElement>('a[data-media-keep-file]')!;

		const request = configure(link, link.getAttribute('href')!, new FormData());

		expect(request.body.has('file')).toBe(false);
		expect(request.action).toBe('/panel/media?kind=image');
	});

	it('leaves a tile request alone', () => {
		screen('b');
		history.replaceState(null, '', '/panel/media?file=b');
		const tile = document.querySelector<HTMLAnchorElement>('[data-media-tile="a"]')!;

		const request = configure(tile, '/panel/media?file=a', new FormData());

		expect(request.action).toBe('/panel/media?file=a');
		expect(request.body.has('file')).toBe(false);
	});
});

describe('focal point', () => {
	const x = () => document.querySelector<HTMLInputElement>('[data-media-focal-x]')!.value;
	const y = () => document.querySelector<HTMLInputElement>('[data-media-focal-y]')!.value;
	const marker = () => document.querySelector<HTMLElement>('.cms-image-details-marker')!;
	const reset = () => document.querySelector<HTMLButtonElement>('.cms-image-details-reset')!;

	async function stage(focal?: { x: number; y: number }) {
		screen('a', focal);
		document.dispatchEvent(new Event('htmx:after:swap'));
		await vi.waitFor(() => expect(marker()).not.toBeNull());
	}

	it('takes the place of a click and clears again', async () => {
		await stage();
		expect(document.querySelector('.placeholder')).toBeNull();
		const frame = document.querySelector<HTMLElement>('.cms-image-details-frame')!;
		frame.getBoundingClientRect = () => new DOMRect(10, 20, 200, 100);

		frame.dispatchEvent(
			new MouseEvent('pointerdown', { bubbles: true, button: 0, clientX: 60, clientY: 95 }),
		);

		expect([x(), y()]).toEqual(['0.25', '0.75']);

		reset().click();

		expect([x(), y()]).toEqual(['', '']);
	});

	it('starts from the stored point and moves by keys', async () => {
		await stage({ x: 0.3, y: 0.4 });
		expect(marker().style.left).toBe('30%');

		marker().dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowRight', bubbles: true }));

		expect([x(), y()]).toEqual(['0.31', '0.4']);
	});

	it('keeps the stage when another region swaps', async () => {
		await stage({ x: 0.3, y: 0.4 });
		const before = marker();

		document.dispatchEvent(new Event('htmx:after:swap'));
		await new Promise((resolve) => setTimeout(resolve));

		expect(marker()).toBe(before);
	});
});

describe('deleting the selection', () => {
	it('asks first and posts the selected files only when confirmed', async () => {
		const root = screen();
		root.insertAdjacentHTML(
			'beforeend',
			`<input type="checkbox" data-media-select value="a" checked>
			<input type="checkbox" data-media-select value="b" checked>
			<button type="button" data-media-delete-selected data-url="/panel/media/delete-many"
				data-confirm-action="Delete" data-confirm-tone="danger">Delete selected</button>`,
		);
		const post = vi.fn().mockResolvedValue({
			status: 200,
			json: () => Promise.resolve({ ok: true, deleted: 2, kept: 0 }),
		});
		vi.stubGlobal('fetch', post);
		const button = root.querySelector<HTMLElement>('[data-media-delete-selected]')!;

		button.click();
		const question = document.querySelector('dialog[open] .cms-confirm-question');
		expect(question?.textContent).toBe('media:confirm-delete-selected-plural');
		document
			.querySelector<HTMLElement>('dialog[open] .cms-modal-footer .cms-button-secondary')!
			.click();
		await new Promise((resolve) => setTimeout(resolve));
		expect(post).not.toHaveBeenCalled();

		button.click();
		document
			.querySelector<HTMLElement>('dialog[open] .cms-modal-footer .cms-button-danger')!
			.click();

		await vi.waitFor(() => expect(ajax).toHaveBeenCalled());
		expect(post).toHaveBeenCalledOnce();
		const [url, init] = post.mock.calls[0] as [string, RequestInit];
		expect(url).toBe('/panel/media/delete-many');
		expect((init.body as FormData).getAll('uids[]')).toEqual(['a', 'b']);
	});
});

describe('uploads', () => {
	it('uploads one file after another and reloads the listing with the last one selected', async () => {
		const root = screen();
		let resolve!: (result: UploadResult) => void;
		upload
			.mockImplementationOnce(() => new Promise((done) => (resolve = done)))
			.mockResolvedValueOnce({ ok: false, error: 'Too large' })
			.mockResolvedValueOnce({ ok: true, uid: 'third' });
		const input = root.querySelector<HTMLInputElement>('[data-media-upload-input]')!;
		Object.defineProperty(input, 'files', { value: files('one.png', 'two.pdf', 'three.png') });

		input.dispatchEvent(new Event('change', { bubbles: true }));

		expect(upload).toHaveBeenCalledTimes(1);
		expect(upload).toHaveBeenLastCalledWith('image', expect.any(File));
		expect(root.querySelector('[data-media-upload]')!.hasAttribute('disabled')).toBe(true);
		expect(root.querySelector('[data-media-upload-label]')!.textContent).toBe(
			'upload:in-progress 0/3',
		);

		resolve({ ok: true, uid: 'first' });
		await vi.waitFor(() => expect(ajax).toHaveBeenCalled());

		expect(upload).toHaveBeenNthCalledWith(2, 'file', expect.any(File));
		expect(toastError).toHaveBeenCalledWith('two.pdf: Too large');
		expect(ajax).toHaveBeenCalledWith('GET', '/panel/media?kind=image&file=third', {
			target: '#main',
			replace: 'true',
		});
		expect(root.querySelector('[data-media-upload]')!.hasAttribute('disabled')).toBe(false);
		expect(root.querySelector('[data-media-upload-label]')!.textContent).toBe('Upload');
	});

	it('leaves the listing alone when nothing arrived', async () => {
		const root = screen();
		upload.mockResolvedValue({ ok: false });
		const input = root.querySelector<HTMLInputElement>('[data-media-upload-input]')!;
		Object.defineProperty(input, 'files', { value: files('broken.png') });

		input.dispatchEvent(new Event('change', { bubbles: true }));
		await vi.waitFor(() => expect(toastError).toHaveBeenCalledWith('broken.png: upload:failed'));

		expect(ajax).not.toHaveBeenCalled();
	});

	it('shows the drop state while files hover and uploads what drops', async () => {
		screen();
		upload.mockResolvedValue({ ok: true, uid: 'dropped' });
		const zone = document.querySelector('[data-media-drop]')!;
		const grid = document.querySelector('[data-media-grid]')!;

		drop(zone, 'dragenter');
		drop(grid, 'dragenter');
		drop(grid, 'dragleave');
		expect(zone.classList.contains('is-dragging')).toBe(true);
		drop(zone, 'dragleave');
		expect(zone.classList.contains('is-dragging')).toBe(false);

		drop(zone, 'dragenter');
		drop(grid, 'drop', files('dropped.png'));

		expect(zone.classList.contains('is-dragging')).toBe(false);
		await vi.waitFor(() =>
			expect(ajax).toHaveBeenCalledWith(
				'GET',
				'/panel/media?kind=image&file=dropped',
				expect.anything(),
			),
		);
	});
});
