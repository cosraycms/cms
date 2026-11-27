import { expect, type Locator, type Page } from '@playwright/test';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const files = fileURLToPath(new URL('../../tests/Browser/.run/files/', import.meta.url));

export const COVER = 0;
export const GALLERY = 1;
export const STRICT = 2;
export const CLIP = 3;

export function file(name: string): string {
	return path.join(files, name);
}

export async function signIn(page: Page): Promise<void> {
	await page.goto('/panel/login');
	await page.getByLabel('Username or email').fill('tester');
	await page.getByLabel('Password').fill('browser-tests-password');
	await page.getByRole('button', { name: 'Sign in' }).click();
	await expect(page).toHaveURL(/\/panel\/?$/);
}

/** The head's save button, which a published node's draft words. */
const SAVE = /^Save( as draft| draft)?$/;

/** The editor's head. */
export function head(page: Page): Locator {
	return page.locator('.cms-node > .cms-page-head');
}

export async function openNode(page: Page, name: string): Promise<void> {
	await signIn(page);
	await page.goto(`/panel/node/browser${name}`);
	await expect(head(page).getByRole('button', { name: SAVE })).toBeVisible();

	// Tests share nodes, and edits a test leaves unsaved come back as an autosave.
	if ((await mine(page).getAttribute('data-state')) !== 'none') {
		await discardMine(page);
	}
}

/** The head's mark of the user's unsaved edits. */
export function mine(page: Page): Locator {
	return page.locator('#editor-status-dots > [data-stage="mine"]');
}

/** Discards the user's unsaved edits from the status tab and waits for the editor again. */
export async function discardMine(page: Page): Promise<void> {
	const reloaded = page.waitForResponse(
		(response) => response.request().method() === 'GET' && response.url().includes('/panel/node/'),
	);
	await page
		.locator('#editor-status-panel')
		.getByRole('button', { name: 'Discard unsaved changes…' })
		.click();
	await page
		.getByRole('dialog', { name: 'Discard unsaved changes?' })
		.getByRole('button', { name: 'Discard', exact: true })
		.click();
	await reloaded;
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
}

export function field(page: Page, index: number): Locator {
	return page.locator('.cms-media-field').nth(index);
}

export async function upload(target: Locator, ...names: string[]): Promise<void> {
	await target.locator('input[type=file]').first().setInputFiles(names.map(file));
}

export async function openDetails(target: Locator, page: Page): Promise<Locator> {
	await target.getByRole('button', { name: 'Edit' }).first().click();
	const dialog = page.locator('dialog[open]').last();
	await expect(dialog.getByRole('heading', { name: 'Image details' })).toBeVisible();

	return dialog;
}

export async function save(page: Page): Promise<void> {
	const saved = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST' &&
			response.url().includes('/panel/node/') &&
			!response.url().endsWith('/autosave'),
	);
	await head(page).getByRole('button', { name: SAVE }).click();
	await saved;
}

/** Publishes the edits, as the shared nodes are online already. */
export async function publish(page: Page): Promise<void> {
	const saved = page.waitForResponse(
		(response) =>
			response.request().method() === 'POST' &&
			response.url().includes('/panel/node/') &&
			!response.url().endsWith('/autosave'),
	);
	await head(page)
		.getByRole('button', { name: /^Publish( changes)?$/ })
		.click();
	await saved;
}

/** The color of a served picture at a place, as fractions of its size. */
export async function colorAt(page: Page, image: Locator, x: number, y: number): Promise<number[]> {
	return image.evaluate(
		async (element: HTMLImageElement, [atX, atY]) => {
			await element.decode();
			const canvas = document.createElement('canvas');
			canvas.width = element.naturalWidth;
			canvas.height = element.naturalHeight;
			const context = canvas.getContext('2d', { willReadFrequently: true });
			context?.drawImage(element, 0, 0);
			const data = context?.getImageData(
				Math.floor(canvas.width * atX),
				Math.floor(canvas.height * atY),
				1,
				1,
			).data;

			return data ? [data[0], data[1], data[2]] : [];
		},
		[x, y],
	);
}
