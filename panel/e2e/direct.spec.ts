import { expect, test } from '@playwright/test';
import { head, mine, openNode } from './support';

test('a save of an online node without drafts goes live and keeps no draft', async ({ page }) => {
	await openNode(page, 'direct');
	const save = head(page).getByRole('button', { name: 'Save', exact: true });
	const publish = head(page).getByRole('button', { name: /^Publish/ });
	const main = page.locator('#editor-status-dots > [data-stage="main"]');
	const live = async () => {
		const response = await page.request.get('/api/nodes/browserdirect?view=source', {
			headers: { Authorization: 'Bearer browser-tests-api-token' },
		});

		return (await response.json()).content.directions.value.en;
	};
	await expect(main).toHaveAttribute('data-state', 'published');
	await expect(page.locator('#editor-status-dots > [data-stage="draft"]')).toHaveCount(0);
	await expect(publish).toHaveCount(0);
	await expect(save).toBeDisabled();

	// Until the save, the edits are the user's alone.
	const autosaved = page.waitForResponse(
		(response) => response.url().endsWith('/autosave') && response.ok(),
	);
	await page.getByLabel('Directions').fill('Behind the church');
	await autosaved;
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
	expect(await live()).toBe('Next to the market');

	await save.click();
	await expect(page.locator('#cms-toasts')).toContainText('Saved – online now');
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
	await expect(save).toBeDisabled();
	expect(await live()).toBe('Behind the church');

	// Offline, it has a way back online, which takes the edits along.
	await page
		.locator('#editor-status-panel')
		.getByRole('button', { name: 'Take offline', exact: true })
		.click();
	await expect(main).toHaveAttribute('data-state', 'unpublished');
	await expect(publish).toBeEnabled();

	await page.getByLabel('Directions').fill('Opposite the school');
	await publish.click();
	await expect(page.locator('#cms-toasts')).toContainText('Published – online now');
	await expect(main).toHaveAttribute('data-state', 'published');
	await expect(publish).toHaveCount(0);
	expect(await live()).toBe('Opposite the school');
});
