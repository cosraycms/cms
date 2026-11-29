import { expect, type Page, test } from '@playwright/test';
import { head, mine, openNode } from './support';

async function edit(page: Page, title: string): Promise<void> {
	const autosaved = page.waitForResponse(
		(response) => response.url().endsWith('/autosave') && response.ok(),
	);
	await page.getByLabel('Title').fill(title);
	await autosaved;
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
}

test('a published node saves a draft, discards it from the publish menu and publishes edits', async ({
	page,
}) => {
	await openNode(page, 'stages');
	const panel = page.locator('#editor-status-panel');
	const draft = page.locator('#editor-status-dots > [data-stage="draft"]');
	const unsaved = panel.locator('.cms-status-summary-mine');
	const idle = panel.locator('[data-idle-hint]');
	const publish = head(page).getByRole('button', { name: /^Publish( changes)?$/ });

	await expect(panel.locator('.cms-status-summary-item[data-stage="main"]')).toContainText(
		'Online',
	);
	await expect(draft).toBeHidden();
	await expect(unsaved).toBeHidden();
	await expect(idle).toBeVisible();
	await expect(publish).toBeDisabled();

	await edit(page, 'Drafted');
	await expect(unsaved).toBeVisible();
	await expect(unsaved).toContainText('Not saved');
	await expect(idle).toBeHidden();
	await expect(publish).toBeEnabled();

	await head(page).getByRole('button', { name: 'Save as draft' }).click();
	await expect(draft).toHaveAttribute('data-state', 'present');
	await expect(panel.locator('.cms-status-summary-item[data-stage="draft"]')).toContainText(
		'Draft',
	);
	await expect(unsaved).toBeHidden();
	await expect(head(page).getByRole('button', { name: 'Publish changes' })).toBeEnabled();

	// The publish menu asks at its own button, as its item closes with it.
	await edit(page, 'Drafted, then unsaved');
	await head(page).getByRole('button', { name: 'More publishing options' }).click();
	await page.getByRole('menu').getByRole('menuitem', { name: 'Discard draft…' }).click();
	const discard = page.getByRole('dialog', { name: 'Discard draft?' });
	await expect(discard).toContainText('The online version stays as it is.');
	await expect(discard.getByRole('button', { name: 'Cancel' })).toBeFocused();
	await discard.getByLabel('Discard unsaved changes too').uncheck();
	await discard.getByRole('button', { name: 'Discard draft' }).click();

	await expect(page.locator('#cms-toasts')).toContainText('Draft discarded');
	await expect(draft).toHaveAttribute('data-state', 'none');
	await expect(mine(page)).toHaveAttribute('data-state', 'present');
	await expect(page.getByLabel('Title')).toHaveValue('Drafted, then unsaved');

	// Publishing takes the unsaved edits along and asks nothing.
	await head(page).getByRole('button', { name: 'Publish', exact: true }).click();
	await expect(page.locator('#cms-toasts')).toContainText('Changes published');
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
	await expect(publish).toBeDisabled();
	await expect(page.getByLabel('Title')).toHaveValue('Drafted, then unsaved');
});

test('the version visitors saw comes back from the history after going offline with a draft', async ({
	page,
}) => {
	await openNode(page, 'offline');
	const main = page.locator('#editor-status-dots > [data-stage="main"]');

	await edit(page, 'Waiting');
	await head(page).getByRole('button', { name: 'Save as draft' }).click();
	await expect(page.locator('#editor-status-dots > [data-stage="draft"]')).toHaveAttribute(
		'data-state',
		'present',
	);

	// Taking it offline asks nothing: the draft becomes its version.
	await head(page).getByRole('button', { name: 'More actions' }).click();
	await page.getByRole('menu').getByRole('menuitem', { name: 'Take offline' }).click();

	const toast = page.locator('#cms-toasts').getByText('Offline – the draft is now the version');
	await expect(toast).toBeVisible();
	await expect(main).toHaveAttribute('data-state', 'unpublished');
	await expect(page.getByLabel('Title')).toHaveValue('Waiting');

	await page.locator('#cms-toasts').getByRole('button', { name: 'Last online version' }).click();
	const dialog = page.getByRole('dialog', { name: 'History' });
	await expect(dialog.getByRole('tab', { selected: true })).toContainText('Last online');

	const reloaded = page.waitForResponse(
		(response) =>
			response.request().method() === 'GET' &&
			/\/panel\/node\/browseroffline$/.test(response.url()),
	);
	await dialog
		.getByRole('tabpanel')
		.getByRole('button', { name: /^Load the version of .+ into the editor$/ })
		.click();
	await reloaded;

	await expect(page.getByLabel('Title')).toHaveValue('Offline');
	await expect(page.locator('.cms-field[data-field="title"] [data-restored-mark]')).toBeVisible();
	await head(page).getByRole('button', { name: 'Save', exact: true }).click();
	await expect(mine(page)).toHaveAttribute('data-state', 'none');
	await page.reload();
	await expect(page.getByLabel('Title')).toHaveValue('Offline');

	// Back online, as other tests share the node.
	await head(page).getByRole('button', { name: 'Publish', exact: true }).click();
	await expect(main).toHaveAttribute('data-state', 'published');
});

test('a draft without unsaved edits is discarded at once, and its toast leads to it', async ({
	page,
}) => {
	await openNode(page, 'discarded');

	await edit(page, 'Dropped');
	await head(page).getByRole('button', { name: 'Save as draft' }).click();
	await expect(mine(page)).toHaveAttribute('data-state', 'none');

	await page.locator('#editor-status-panel').getByRole('button', { name: 'Discard draft' }).click();

	await expect(page.locator('#cms-toasts')).toContainText('Draft discarded');
	await expect(page.getByLabel('Title')).toHaveValue('Discarded');
	await page.locator('#cms-toasts').getByRole('button', { name: 'Discarded draft' }).click();
	await expect(
		page.getByRole('dialog', { name: 'History' }).getByRole('tab', { selected: true }),
	).toContainText('Draft discarded');
});
