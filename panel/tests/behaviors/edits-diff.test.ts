import { afterEach, beforeAll, beforeEach, expect, it, vi } from 'vitest';
import { activate } from '@celema/verba';
import { flush } from '../../src/behaviors/autosave';
import { install } from '../../src/behaviors/edits-diff';
import { catalog } from '../catalog';

vi.mock('../../src/behaviors/autosave', () => ({ flush: vi.fn() }));

beforeAll(() => activate(catalog()));

const ajax = vi.fn();
let uninstall: () => void;

beforeEach(() => {
	HTMLDialogElement.prototype.showModal ??= function (this: HTMLDialogElement) {
		this.open = true;
	};
	HTMLDialogElement.prototype.close ??= function (this: HTMLDialogElement) {
		this.open = false;
	};
	vi.stubGlobal('htmx', { ajax });
	document.body.innerHTML = `
		<button data-edits-diff="/panel/node/n/autosave/diff" data-edits-diff-title="Changes">Show</button>`;
	uninstall = install();
});

afterEach(() => {
	uninstall();
	ajax.mockReset();
	vi.mocked(flush).mockReset();
	vi.unstubAllGlobals();
	document.body.replaceChildren();
});

it('loads the comparison once the pending edits are kept', async () => {
	let kept = () => {};
	vi.mocked(flush).mockReturnValue(new Promise((resolve) => (kept = resolve)));
	document.querySelector('button')!.click();
	const dialog = document.querySelector('dialog')!;

	expect(dialog.getAttribute('aria-label')).toBe('Changes');
	expect(ajax).not.toHaveBeenCalled();

	kept();
	await vi.waitFor(() => expect(ajax).toHaveBeenCalledOnce());
	const host = dialog.querySelector('.cms-modal-host')!;
	expect(ajax).toHaveBeenCalledWith('GET', '/panel/node/n/autosave/diff', {
		target: host,
		swap: 'innerHTML',
	});

	host.innerHTML = '<div data-edits-diff-body tabindex="-1">Compared</div>';
	document.dispatchEvent(new CustomEvent('htmx:after:swap', { detail: { ctx: { target: host } } }));
	expect(document.activeElement).toBe(host.firstElementChild);
});
