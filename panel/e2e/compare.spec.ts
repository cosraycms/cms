import { expect, type Page, test } from '@playwright/test';
import { head, mine, signIn } from './support';

function dialog(page: Page) {
	return page.getByRole('dialog', { name: 'History' });
}

test('the history compares a version with the baseline chosen', async ({ page }) => {
	await signIn(page);
	await page.goto('/panel/node/browsercompared');
	await page.locator('#editor-status-panel').getByRole('button', { name: 'Full history…' }).click();
	const detail = dialog(page).getByRole('tabpanel');
	const switcher = detail.getByRole('group', { name: 'Compared with' });

	await expect(switcher.getByRole('button', { name: 'Version before' })).toHaveAttribute(
		'aria-pressed',
		'true',
	);
	await expect(detail.locator('section', { hasText: 'Title' }).locator('del')).toContainText(
		'2025',
	);
	await expect(detail.locator('section', { hasText: 'Title' }).locator('ins')).toContainText(
		'2026',
	);
	await expect(detail.locator('section', { hasText: 'Category' })).toContainText('Event');
	await expect(detail).toContainText('2 unchanged paragraphs');

	const current = switcher.getByRole('button', { name: 'Current state' });
	await current.click();
	await expect(current).toHaveAttribute('aria-pressed', 'true');
	await expect(current).toBeFocused();
	await expect(detail).toContainText('No differences');

	// The baseline holds for the next entry that offers it.
	await dialog(page)
		.getByRole('tab', { name: /Created and published/ })
		.click();
	const created = dialog(page).getByRole('tabpanel');
	await expect(
		created
			.getByRole('group', { name: 'Compared with' })
			.getByRole('button', { name: 'Current state' }),
	).toHaveAttribute('aria-pressed', 'true');
	await expect(created.locator('section', { hasText: 'Title' }).locator('ins')).toContainText(
		'2025',
	);
});

test('the status tab compares the draft with the online version', async ({ page }) => {
	await signIn(page);
	await page.goto('/panel/node/browsercompared');
	const autosaved = page.waitForResponse(
		(response) => response.url().endsWith('/autosave') && response.ok(),
	);
	await page.getByLabel('Title').fill('Summer fest 2026 at the lake');
	await autosaved;
	await head(page).getByRole('button', { name: 'Save as draft' }).click();
	await expect(mine(page)).toHaveAttribute('data-state', 'none');

	await page
		.locator('#editor-status-panel')
		.getByRole('button', { name: 'Compare the draft with the online version' })
		.click();
	const detail = dialog(page).getByRole('tabpanel');

	await expect(dialog(page).getByRole('tab', { selected: true })).toContainText('Draft saved');
	await expect(
		detail
			.getByRole('group', { name: 'Compared with' })
			.getByRole('button', { name: 'Online version' }),
	).toHaveAttribute('aria-pressed', 'true');
	const title = detail.locator('section', { hasText: 'Title' });
	await expect(title.locator('del', { hasText: 'park' })).toBeVisible();
	await expect(title.locator('ins', { hasText: 'lake' })).toBeVisible();
});
