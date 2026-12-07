import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

import type { BridgeSystem, UploadResult } from '../../src/lib/bridge';
import { installBridge } from '../../src/lib/bridge-standalone';
import { browseLibrary, libraryOffered } from '../../src/lib/library-browser.js';

vi.mock('../../src/lib/runtime.js', () => ({ panelBase: () => '/panel/' }));
vi.mock('../../src/lib/locale.js', () => ({ __: (id: string) => id }));

const system: BridgeSystem = {
	locale: 'en',
	defaultLocale: 'en',
	locales: [{ id: 'en', title: 'English' }],
	customLocales: [],
	prefix: '',
	assets: '/assets',
	debug: false,
	allowedFiles: { file: ['pdf'], image: ['png'], video: ['mp4'] },
};

const ajax = vi.fn<(verb: string, path: string, context: { target: Element }) => Promise<void>>();

function tile(uid: string, active = false): string {
	const item = JSON.stringify({
		uid,
		filename: `${uid}.png`,
		url: `/assets/${uid}.png`,
		kind: 'image',
	});

	return `<button type="button" class="cms-asset-grid-tile${active ? ' is-active' : ''}" data-pick='${item}'></button>`;
}

beforeEach(() => {
	ajax.mockImplementation(async (_verb, _path, { target }) => {
		target.innerHTML = `<div data-media-picker>${tile('a', true)}${tile('b')}</div>`;
	});
	vi.stubGlobal('htmx', { ajax });
});

afterEach(() => {
	vi.unstubAllGlobals();
	document.body.replaceChildren();
	delete window.Cosray;
	ajax.mockClear();
});

describe('library browser', () => {
	it('loads the picker narrowed to the kind with the current pick marked', () => {
		const container = document.createElement('div');

		browseLibrary(container, { kind: 'image', selected: 'a', pick: vi.fn() });

		expect(ajax).toHaveBeenCalledWith('GET', '/panel/media/picker?kind=image&file=a', {
			target: container,
			swap: 'innerHTML',
		});
	});

	it('browses the whole pool for files', () => {
		browseLibrary(document.createElement('div'), { kind: 'file', pick: vi.fn() });

		expect(ajax).toHaveBeenLastCalledWith('GET', '/panel/media/picker', expect.anything());
	});

	it('reports the picked asset and moves the mark until stopped', async () => {
		const container = document.createElement('div');
		document.body.append(container);
		const pick = vi.fn();

		const stop = browseLibrary(container, { kind: 'image', selected: 'a', pick });
		await Promise.resolve();
		container.querySelectorAll<HTMLElement>('[data-pick]')[1].click();

		expect(pick).toHaveBeenCalledWith(expect.objectContaining({ uid: 'b', filename: 'b.png' }));
		const marks = [...container.querySelectorAll('[data-pick]')].map((t) =>
			t.classList.contains('is-active'),
		);
		expect(marks).toEqual([false, true]);

		stop();
		container.querySelector<HTMLElement>('[data-pick]')!.click();
		expect(pick).toHaveBeenCalledOnce();
	});
});

describe('library browser where the page may not browse', () => {
	/** Chooses a file in the container's hidden input, as the device's chooser would. */
	async function choose(container: HTMLElement, result: UploadResult) {
		const upload = vi.spyOn(window.Cosray!, 'upload').mockResolvedValue(result);
		const input = container.querySelector<HTMLInputElement>('input[type=file]')!;
		Object.defineProperty(input, 'files', {
			configurable: true,
			value: [new File(['x'], 'terms.pdf')],
		});
		input.dispatchEvent(new Event('change'));
		await vi.waitFor(() => expect(upload).toHaveBeenCalled());
		await Promise.resolve();

		return upload;
	}

	beforeEach(() => {
		installBridge({ ...system, library: false });
	});

	it('says so, and the library is offered unless the page says otherwise', () => {
		expect(libraryOffered()).toBe(false);

		delete window.Cosray;
		installBridge(system);
		expect(libraryOffered()).toBe(true);
	});

	it('takes an upload in place of the library and hands it over like a pick', async () => {
		const container = document.createElement('div');
		const pick = vi.fn();

		browseLibrary(container, { kind: 'file', pick });
		const upload = await choose(container, {
			ok: true,
			uid: 'new',
			filename: 'terms.pdf',
			url: '/assets/new/terms.pdf',
		});

		expect(ajax).not.toHaveBeenCalled();
		expect(container.querySelector('input')!.accept).toBe('.pdf');
		expect(upload).toHaveBeenCalledWith('file', expect.any(File));
		expect(pick).toHaveBeenCalledWith(
			expect.objectContaining({ uid: 'new', filename: 'terms.pdf', kind: 'file' }),
		);
		expect(container.textContent).toContain('terms.pdf');
	});

	it('shows why an upload failed and picks nothing', async () => {
		const container = document.createElement('div');
		const pick = vi.fn();

		browseLibrary(container, { kind: 'image', pick });
		await choose(container, { ok: false, error: 'Too large' });

		expect(pick).not.toHaveBeenCalled();
		expect(container.querySelector('.cms-field-error')!.textContent).toBe('Too large');
		expect(container.querySelector('button')!.disabled).toBe(false);
	});

	it('hands nothing over once stopped', async () => {
		const container = document.createElement('div');
		const pick = vi.fn();

		const stop = browseLibrary(container, { kind: 'image', pick });
		stop();
		await choose(container, { ok: true, uid: 'late', filename: 'late.png' });

		expect(pick).not.toHaveBeenCalled();
	});
});
