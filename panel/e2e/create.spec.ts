import { expect, test } from '@playwright/test';
import { head, signIn } from './support';

test('a new entry starts in a dialog with its required fields and opens unpublished', async ({
	page,
}) => {
	await signIn(page);
	await page.goto('/panel/collection/articles');
	await page.getByRole('link', { name: 'New entry' }).click();

	const dialog = page.getByRole('dialog');
	const title = dialog.getByLabel('Title');
	const create = dialog.getByRole('button', { name: 'Create' });
	await expect(title).toBeFocused();
	await expect(dialog.getByLabel('Teaser')).toHaveCount(0);
	await expect(create).toBeDisabled();

	await title.fill('Made in a dialog');
	await dialog.getByLabel('Date').fill('2026-11-12');
	await expect(create).toBeEnabled();
	await title.press('Enter');

	await expect(page).toHaveURL(/\/panel\/node\//);
	await expect(page.getByRole('dialog')).toHaveCount(0);
	await expect(page.locator('h1')).toHaveText('Made in a dialog');
	const states = await page
		.locator('#editor-status-dots > [data-stage]')
		.evaluateAll((dots) => dots.map((dot) => (dot as HTMLElement).dataset.state));
	expect(states).toEqual(['unpublished', 'none', 'none']);
	const publish = head(page).getByRole('button', { name: 'Publish', exact: true });
	const save = head(page).getByRole('button', { name: 'Save', exact: true });
	await expect(publish).toBeEnabled();
	await expect(save).toBeDisabled();

	// An unpublished entry saves its main version, without a draft.
	await page.getByLabel('Title').fill('Made in a dialog, written on');
	await expect(save).toBeEnabled();
	await save.click();
	await expect(page.locator('#cms-toasts')).toContainText('Saved');
	await expect(page.locator('#editor-status-dots > [data-stage="draft"]')).toHaveAttribute(
		'data-state',
		'none',
	);

	await publish.click();
	await expect(page.locator('#cms-toasts')).toContainText('Published – online now');
	await expect(page.locator('#editor-status-dots > [data-stage="main"]')).toHaveAttribute(
		'data-state',
		'published',
	);
	await expect(head(page).getByRole('button', { name: 'Save as draft' })).toBeDisabled();
	await expect(page.locator('h1')).toHaveText('Made in a dialog');
});

test('cancelling the dialog creates nothing', async ({ page }) => {
	await signIn(page);
	await page.goto('/panel/collection/articles');
	const rows = await page.locator('tr[data-uid]').count();
	await page.getByRole('link', { name: 'New entry' }).click();
	await page.getByRole('dialog').getByRole('button', { name: 'Cancel' }).click();

	await expect(page.getByRole('dialog')).toHaveCount(0);
	await page.reload();
	await expect(page.locator('tr[data-uid]')).toHaveCount(rows);
});

test('an entry created on the create page itself opens its editor', async ({ page }) => {
	await signIn(page);
	await page.goto('/panel/node/create/article');
	await page.getByLabel('Title').fill('Made on the page');
	await page.getByLabel('Date').fill('2026-11-12');
	await head(page).getByRole('button', { name: 'Save', exact: true }).click();

	await expect(page.locator('h1')).toHaveText('Made on the page');
	await expect(page).toHaveURL(/\/panel\/node\/(?!create\/)/);
});
