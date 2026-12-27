import { expect, test, type Page } from '@playwright/test';
import { signIn } from './support';

/** Answers links as a panel updated since the document loaded would. */
async function deploy(page: Page): Promise<void> {
	await page.route('**/panel/**', async (route) => {
		if (!route.request().headers()['hx-boosted']) {
			return route.fallback();
		}

		const response = await route.fetch();
		const body = await response.text();

		return route.fulfill({
			response,
			body: body.replace(/(name="panel-assets" content="[^"]*\/assets\/)[^/"]+/, '$1updated'),
		});
	});
}

/** Whether the document is still the one the test marked. */
function marked(page: Page): Promise<boolean> {
	return page.evaluate(() => 'marked' in window);
}

test('a link loads the page whole once the panel was updated', async ({ page }) => {
	await signIn(page);
	await page.evaluate(() => Object.assign(window, { marked: true }));

	await page.locator('#area-nav a[href="/panel/media"]').click();
	await expect(page).toHaveURL(/\/panel\/media$/);
	await expect(page.locator('#media-rail')).toBeVisible();
	expect(await marked(page)).toBe(true);

	await deploy(page);
	const loaded = page.waitForEvent('load');
	await page.locator('.cms-masthead a[href^="/panel/collection/"]').first().click();
	await loaded;
	await expect(page).toHaveURL(/\/panel\/collection\//);
	await expect(page.locator('.cms-collection')).toBeVisible();
	expect(await marked(page)).toBe(false);

	await page.goBack();
	await expect(page).toHaveURL(/\/panel\/media$/);
	await expect(page.locator('#media-rail')).toBeVisible();
});
