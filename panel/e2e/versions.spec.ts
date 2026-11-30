import { expect, type Page, test } from '@playwright/test';
import { head, mine, openNode, publish } from './support';

const COMPARE = /^Compare the version of .+ with the current state$/;
const LOAD = /^Load the version of .+ into the editor$/;

/** The detail of the version the history dialog opened at. */
function detail(page: Page) {
	return page.getByRole('dialog', { name: 'History' }).getByRole('tabpanel');
}

async function edit(page: Page, title: string): Promise<void> {
	const autosaved = page.waitForResponse(
		(response) => response.url().endsWith('/autosave') && response.ok(),
	);
	await page.getByLabel('Title').fill(title);
	await autosaved;
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
}

/** The editor the load opens again. */
function reloaded(page: Page): Promise<unknown> {
	return page.waitForResponse(
		(response) =>
			response.request().method() === 'GET' && /\/panel\/node\/browser\w+$/.test(response.url()),
	);
}

test('a version compared from the status tab loads as unsaved changes until it is published', async ({
	page,
}) => {
	await openNode(page, 'loaded');
	const history = page.locator('#editor-status-panel').getByRole('region', { name: 'History' });

	await edit(page, 'Rewritten');
	await publish(page);
	const versions = history.getByRole('listitem').filter({
		has: page.getByRole('button', { name: COMPARE }),
	});
	await expect(versions).toHaveCount(1);
	await expect(history.getByRole('listitem').last()).toContainText('2 entries in total');

	await history.getByRole('button', { name: COMPARE }).click();
	await expect(
		detail(page)
			.getByRole('group', { name: 'Compared with' })
			.getByRole('button', { name: 'Current state' }),
	).toHaveAttribute('aria-pressed', 'true');
	const title = detail(page).locator('section', { hasText: 'Title' });
	await expect(title.locator('del')).toContainText('Rewritten');
	await expect(title.locator('ins')).toContainText('Loaded');

	const opened = reloaded(page);
	await detail(page).getByRole('button', { name: LOAD }).click();
	await opened;

	await expect(page.locator('#cms-toasts')).toContainText(/Version of .+ loaded – not saved yet/);
	await expect(page.getByLabel('Title')).toHaveValue('Loaded');
	await expect(page.locator('.cms-field[data-field="title"] [data-restored-mark]')).toBeVisible();
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
	await expect(head(page).getByRole('button', { name: /^Publish( changes)?$/ })).toBeEnabled();

	await publish(page);
	await expect(page.locator('#cms-toasts')).toContainText('Changes published');
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
	await page.reload();
	await expect(page.getByLabel('Title')).toHaveValue('Loaded');
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
	await expect(versions).toHaveCount(2);
	await expect(versions.first()).toContainText('Title');
});

test('loading asks first while there are unsaved changes', async ({ page }) => {
	await openNode(page, 'asked');
	const history = page.locator('#editor-status-panel').getByRole('region', { name: 'History' });

	await edit(page, 'Published later');
	await publish(page);
	await edit(page, 'Unsaved');

	await history.getByRole('button', { name: COMPARE }).click();
	const load = detail(page).getByRole('button', { name: LOAD });
	await load.click();
	const question = page.getByRole('dialog', { name: 'Replace unsaved changes?' });
	await expect(question).toContainText('takes their place');
	await expect(question.getByRole('button', { name: 'Cancel' })).toBeFocused();
	await question.getByRole('button', { name: 'Cancel' }).click();
	await expect(question).toBeHidden();
	await expect(load).toBeFocused();
	await expect(page.getByLabel('Title')).toHaveValue('Unsaved');

	const opened = reloaded(page);
	await load.click();
	await question.getByRole('button', { name: 'Load version' }).click();
	await opened;

	await expect(page.locator('#cms-toasts')).toContainText(/Version of .+ loaded – not saved yet/);
	await expect(page.getByLabel('Title')).toHaveValue('Asked');
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
});
