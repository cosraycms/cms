import { expect, type Page, test } from '@playwright/test';
import { head, mine, openNode, publish } from './support';

async function edit(page: Page, title: string): Promise<void> {
	const autosaved = page.waitForResponse(
		(response) => response.url().endsWith('/autosave') && response.ok(),
	);
	await page.getByLabel('Title').fill(title);
	await autosaved;
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
}

test('the status tab opens the whole history, and Escape returns to it', async ({ page }) => {
	await openNode(page, 'chronicle');
	await edit(page, 'Chronicled');
	await publish(page);

	const opener = page
		.locator('#editor-status-panel')
		.getByRole('button', { name: 'Full history…' });
	await opener.click();
	const dialog = page.getByRole('dialog', { name: 'History' });
	const entries = dialog.getByRole('tablist', { name: 'History' });

	await expect(entries.getByRole('tab', { selected: true })).toBeFocused();
	await expect(entries.getByRole('tab', { selected: true })).toContainText('Changes published');
	await expect(dialog.getByRole('tabpanel')).toContainText('Title');
	await expect(dialog).toContainText('Earlier status changes were not recorded.');

	await page.keyboard.press('ArrowDown');
	await expect(entries.getByRole('tab', { selected: true })).toContainText('Earlier version');
	await expect(dialog.getByRole('tabpanel')).toContainText('Oldest kept version');

	await page.keyboard.press('Escape');
	await expect(dialog).toBeHidden();
	await expect(opener).toBeFocused();
});

test('a version loads from the history the menu opens', async ({ page }) => {
	await openNode(page, 'archive');
	await edit(page, 'Archived');
	await publish(page);

	await head(page).getByRole('button', { name: 'More actions' }).click();
	await page.getByRole('menu').getByRole('menuitem', { name: 'History…' }).click();
	const dialog = page.getByRole('dialog', { name: 'History' });
	await dialog.getByRole('tab', { name: /Earlier version/ }).click();

	const reloaded = page.waitForResponse(
		(response) =>
			response.request().method() === 'GET' &&
			/\/panel\/node\/browserarchive$/.test(response.url()),
	);
	await dialog
		.getByRole('tabpanel')
		.getByRole('button', { name: /^Load the version of .+ into the editor$/ })
		.click();
	await reloaded;

	await expect(dialog).toBeHidden();
	await expect(page.locator('#cms-toasts')).toContainText(/Version of .+ loaded – not saved yet/);
	await expect(page.getByLabel('Title')).toHaveValue('Archive');
	await expect(page.locator('.cms-field[data-field="title"] [data-restored-mark]')).toBeVisible();
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
});
