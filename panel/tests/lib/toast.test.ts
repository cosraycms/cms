import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { activate } from '@celema/verba';
import { install, toast } from '../../src/lib/toast';
import { catalog } from '../catalog';

beforeAll(() => activate(catalog()));

let uninstall: (() => void) | null = null;

beforeEach(() => {
	vi.useFakeTimers();
	document.body.innerHTML = '<div id="cms-toasts" class="cms-toasts" aria-live="polite"></div>';
	uninstall = install();
});

afterEach(() => {
	uninstall?.();
	uninstall = null;
	document.body.innerHTML = '';
	vi.useRealTimers();
});

function toasts(): HTMLElement[] {
	return Array.from(document.querySelectorAll<HTMLElement>('#cms-toasts .cms-toasts-item'));
}

describe('toasts', () => {
	it('hides a success after a while but keeps an error until closed', () => {
		toast('success', 'Uploaded');
		toast('error', 'Refused');

		expect(toasts().map((item) => item.className)).toEqual([
			'cms-toasts-item is-success',
			'cms-toasts-item is-error',
		]);
		expect(toasts()[1].getAttribute('role')).toBe('alert');

		vi.advanceTimersByTime(60000);
		expect(toasts().map((item) => item.textContent)).toEqual(['Refused×']);

		toasts()[0].querySelector<HTMLButtonElement>('button.cms-toasts-close')!.click();
		expect(toasts()).toHaveLength(0);
	});

	it('keeps a toast while the pointer rests on it', () => {
		toast('info', 'Read me');
		const item = toasts()[0];

		item.dispatchEvent(new Event('pointerenter'));
		vi.advanceTimersByTime(60000);
		expect(toasts()).toHaveLength(1);

		item.dispatchEvent(new Event('pointerleave'));
		vi.advanceTimersByTime(5000);
		expect(toasts()).toHaveLength(0);
	});

	it('turns a toast a response appended into the region into a closable one', () => {
		document
			.getElementById('cms-toasts')!
			.insertAdjacentHTML('beforeend', '<div data-toast="error">Has children</div>');
		document.dispatchEvent(new Event('htmx:after:swap'));

		const [item] = toasts();
		expect(item.querySelector('.cms-toasts-message')?.textContent).toBe('Has children');
		expect(item.querySelector('button.cms-toasts-close')?.getAttribute('aria-label')).toBe('Close');
		expect(item.hasAttribute('data-toast')).toBe(false);
	});

	it('lingers twice as long with an action and returns focus where it came from once used', () => {
		document.body.insertAdjacentHTML('afterbegin', '<button id="origin">Origin</button>');
		const origin = document.getElementById('origin')!;
		document
			.getElementById('cms-toasts')!
			.insertAdjacentHTML(
				'beforeend',
				'<div data-toast="success">Offline<button type="button" data-open="x">Last online version</button></div>',
			);
		document.dispatchEvent(new Event('htmx:after:swap'));
		const [item] = toasts();
		const action = item.querySelector<HTMLButtonElement>('.cms-toasts-action')!;

		expect(item.querySelector('.cms-toasts-message')?.textContent).toBe('Offline');
		expect(action.textContent).toBe('Last online version');
		expect(item.getAttribute('role')).toBeNull();

		vi.advanceTimersByTime(9000);
		expect(toasts()).toHaveLength(1);

		item.dispatchEvent(new Event('pointerenter'));
		vi.advanceTimersByTime(60000);
		expect(toasts()).toHaveLength(1);
		item.dispatchEvent(new Event('pointerleave'));

		origin.focus();
		action.focus();
		action.click();

		expect(toasts()).toHaveLength(0);
		expect(document.activeElement).toBe(origin);

		document
			.getElementById('cms-toasts')!
			.insertAdjacentHTML(
				'beforeend',
				'<div data-toast="success">Published<button type="button">Previous version</button></div>',
			);
		document.dispatchEvent(new Event('htmx:after:swap'));
		vi.advanceTimersByTime(9999);
		expect(toasts()).toHaveLength(1);
		vi.advanceTimersByTime(1);
		expect(toasts()).toHaveLength(0);
	});

	it('moves the toasts a full page rendered out of band into the region', () => {
		uninstall?.();
		document.body.insertAdjacentHTML(
			'afterbegin',
			'<div hx-swap-oob="beforeend:#cms-toasts" hidden><div data-toast="success">Deleted</div></div>',
		);
		uninstall = install();

		expect(toasts().map((item) => item.querySelector('.cms-toasts-message')?.textContent)).toEqual([
			'Deleted',
		]);
		expect(document.querySelector('[hx-swap-oob]')).toBeNull();
	});

	it('shows the toasts of a response that sends htmx elsewhere, which swaps none of it', () => {
		const text =
			'<div hx-swap-oob="beforeend:#cms-toasts" hidden><div data-toast="success">Loaded</div></div>';

		document.dispatchEvent(
			new CustomEvent('htmx:after:request', { detail: { ctx: { hx: { location: '/x' }, text } } }),
		);
		document.dispatchEvent(
			new CustomEvent('htmx:after:request', { detail: { ctx: { hx: {}, text } } }),
		);

		expect(toasts().map((item) => item.querySelector('.cms-toasts-message')?.textContent)).toEqual([
			'Loaded',
		]);
	});

	it('holds toasts while a modal dialog is open and shows them once it closes', () => {
		document.body.insertAdjacentHTML('beforeend', '<dialog open></dialog>');
		const dialog = document.querySelector('dialog')!;
		toast('error', 'Refused');
		document
			.getElementById('cms-toasts')!
			.insertAdjacentHTML('beforeend', '<div data-toast="warning">Later</div>');
		document.dispatchEvent(new Event('htmx:after:swap'));

		expect(toasts()).toHaveLength(0);
		expect(document.querySelectorAll('#cms-toasts > *')).toHaveLength(0);

		dialog.close();
		dialog.dispatchEvent(new Event('close'));

		expect(toasts().map((item) => item.querySelector('.cms-toasts-message')?.textContent)).toEqual([
			'Refused',
			'Later',
		]);
	});

	it('shows the toasts it held once a modal dialog leaves the document unclosed', async () => {
		document.body.insertAdjacentHTML('beforeend', '<dialog open></dialog>');
		toast('success', 'Loaded');
		expect(toasts()).toHaveLength(0);

		document.querySelector('dialog')!.remove();
		await Promise.resolve();

		expect(toasts().map((item) => item.querySelector('.cms-toasts-message')?.textContent)).toEqual([
			'Loaded',
		]);
	});

	it('moves focus to the next toast, else back where it came from, when one is closed', () => {
		document.body.insertAdjacentHTML('afterbegin', '<button id="origin">Origin</button>');
		const origin = document.getElementById('origin')!;
		toast('error', 'First');
		toast('error', 'Second');
		const [first, second] = toasts().map((item) =>
			item.querySelector<HTMLButtonElement>('button')!,
		);

		origin.focus();
		first.focus();
		first.click();
		expect(document.activeElement).toBe(second);

		second.click();
		expect(document.activeElement).toBe(origin);
	});
});
