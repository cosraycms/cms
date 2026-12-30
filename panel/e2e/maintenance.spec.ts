import { expect, test } from '@playwright/test';
import { rmSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { discardMine, openNode, save } from './support';

const FILE = fileURLToPath(new URL('../../tests/Browser/.run/maintenance.json', import.meta.url));

function on(message: string | null = null, { full = false, retry = 60 } = {}): void {
	writeFileSync(FILE, JSON.stringify({ full, retry, message }));
}

function off(): void {
	rmSync(FILE, { force: true });
}

test.afterEach(off);

test('an editor opened before maintenance keeps its edits and saves them afterwards', async ({
	page,
}) => {
	await openNode(page, 'article');
	const notice = page.locator('#cms-maintenance');
	const teaser = page.getByLabel('Teaser');
	await expect(notice).toBeHidden();

	on();
	await teaser.fill('Written during maintenance');
	await save(page);

	await expect(notice).toBeVisible();
	await expect(page.locator('#cms-toasts')).toContainText('nothing was changed');
	await expect(teaser).toHaveValue('Written during maintenance');

	off();
	await save(page);
	await expect(notice).toBeHidden();

	await page.reload();
	await expect(teaser).toHaveValue('Written during maintenance');
});

test('a refused autosave shows the notice, and the next one hides it', async ({ page }) => {
	await openNode(page, 'article');
	const notice = page.locator('#cms-maintenance');

	on();
	await page.getByLabel('Teaser').fill('Kept later');
	await expect(notice).toBeVisible();
	await expect(page.locator('.cms-toasts-item')).toHaveCount(0);

	off();
	await page.getByLabel('Teaser').fill('Kept now');
	await expect(notice).toBeHidden();
	await discardMine(page);
});

test('the notice follows the mode from page to page', async ({ page }) => {
	await openNode(page, 'article');
	const notice = page.locator('#cms-maintenance');
	const masthead = page.getByRole('navigation', { name: 'Panel navigation' }).first();

	on('Back at 10 pm');
	await masthead.getByRole('link', { name: 'Media' }).click();
	await expect(page).toHaveURL(/\/panel\/media/);
	await expect(notice).toBeVisible();
	await expect(notice).toContainText('Back at 10 pm');

	off();
	await masthead.getByRole('link', { name: 'Content' }).click();
	await expect(page).toHaveURL(/\/panel\/collection\//);
	await expect(notice).toBeHidden();
});

test('an open panel stays where it is while nothing can be loaded', async ({ page }) => {
	const masthead = page.getByRole('navigation', { name: 'Panel navigation' }).first();
	const toasts = page.locator('#cms-toasts');
	await page.goto('/panel/media');
	await openNode(page, 'article');
	const editor = page.url();

	on(null, { full: true, retry: 2 });
	await page.locator('#editor-status-panel').getByRole('button', { name: 'Full history' }).click();
	await expect(toasts).toContainText('cannot be loaded right now');
	await expect(page.locator('dialog[open]')).toHaveCount(0);
	await expect(page.locator('#cms-maintenance')).toBeVisible();

	await masthead.getByRole('link', { name: 'Media' }).click();
	await expect(page.locator('.cms-toasts-item')).toHaveCount(2);
	await expect(page).toHaveURL(editor);
	await expect(page.getByLabel('Title')).toHaveValue(/./);

	off();
	await masthead.getByRole('link', { name: 'Media' }).click();
	await expect(page).toHaveURL(/\/panel\/media/);
	await expect(page.locator('#cms-maintenance')).toBeHidden();
	await expect(page.getByLabel('Title')).toHaveCount(0);

	on(null, { full: true, retry: 2 });
	await page.goBack();
	await expect(page.getByRole('heading', { name: "We'll be right back" })).toBeVisible();
	await expect(page).toHaveURL(editor);

	off();
	await expect(page.getByLabel('Title')).toHaveValue(/./);
});
