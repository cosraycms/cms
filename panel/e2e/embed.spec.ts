import { expect, test, type Page } from '@playwright/test';
import { createServer, type Server } from 'node:http';

// The host runs on another site than the panel, as an embedding application
// usually does: localhost and 127.0.0.1 are different sites to the browser.
const HOST = 'http://localhost:2141';
const TOKEN = 'browser-tests-api-token';

async function handoff(page: Page, body: object): Promise<string> {
	const response = await page.request.post('/api/handoff', {
		headers: { Authorization: `Bearer ${TOKEN}` },
		data: body,
	});
	expect(response.status()).toBe(201);

	return ((await response.json()) as { url: string }).url;
}

let frameUrl = '';
let server: Server;

// A real server rather than a routed page: Chrome blocks a page without a
// local address from framing a local one.
test.beforeAll(async () => {
	server = createServer((request, response) => {
		// `/fit` sizes the frame to the height its editor reports, `/short` makes it 300px tall.
		const fit = request.url === '/fit';
		const height = request.url === '/short' ? 300 : 800;
		response.writeHead(200, { 'Content-Type': 'text/html' });
		response.end(`<!doctype html><title>Host</title>
			<ol id="messages"></ol>
			<iframe src="${frameUrl}" style="width: 1200px; height: ${height}px"></iframe>
			<script>
				addEventListener('message', (event) => {
					const item = document.createElement('li');
					item.textContent = event.origin + ' ' + JSON.stringify(event.data);
					document.getElementById('messages').append(item);
					if (${fit} && event.data?.type === 'cms-resize') {
						document.querySelector('iframe').style.height = event.data.height + 'px';
					}
				});
			</script>`);
	});
	await new Promise<void>((resolve) => server.listen(2141, 'localhost', resolve));
});

test.afterAll(async () => {
	await new Promise((resolve) => server.close(resolve));
});

/** Opens a host page that frames `url` and records the frame's messages. */
async function host(page: Page, url: string, path = '/edit'): Promise<void> {
	frameUrl = url;
	await page.goto(HOST + path);
}

/** The heights the frame reported, in order. */
async function heights(page: Page): Promise<number[]> {
	const items = await page.locator('#messages li', { hasText: 'cms-resize' }).allTextContents();

	return items.map((item) => JSON.parse(item.slice(item.indexOf(' ') + 1)).height as number);
}

test('an editor framed on another site saves without cookies and reports to its host', async ({
	page,
	context,
}) => {
	const url = await handoff(page, { edit: 'browserarticle', fields: ['teaser'] });
	await host(page, url);
	const frame = page.frameLocator('iframe');
	const teaser = frame.getByLabel('Teaser');
	const messages = page.locator('#messages');

	await expect(teaser).toBeVisible();
	await expect(frame.getByLabel('Title')).toHaveCount(0);
	await expect(frame.getByRole('button', { name: 'Save and close' })).toHaveCount(0);

	await teaser.fill('Written in a frame');
	await expect(messages).toContainText('{"type":"cms-dirty","uid":"browserarticle"}');
	await frame.getByRole('button', { name: /^(Save|Publish)$/ }).click();
	await expect(messages).toContainText('{"type":"cms-ok","uid":"browserarticle"}');
	await expect(messages.locator('li').first()).toContainText('http://127.0.0.1:2140 ');

	expect(await context.cookies('http://127.0.0.1:2140')).toEqual([]);

	await page.goto(`${HOST}/edit`);
	await expect(page.frameLocator('iframe').getByLabel('Teaser')).toHaveValue('Written in a frame');
});

test('an editor whose session ended tells its host and keeps what was typed', async ({ page }) => {
	const url = await handoff(page, { edit: 'browserarticle', fields: ['teaser'] });
	await host(page, url);
	const frame = page.frameLocator('iframe');
	const teaser = frame.getByLabel('Teaser');
	await teaser.fill('Typed before the end');

	// A key that arrives as the panel's session cookie ends its session.
	const key = /~([a-f0-9]{64})/.exec(url)?.[1] ?? '';
	await page.request.get('/panel', { headers: { Cookie: `cosray=${key}` }, maxRedirects: 0 });
	await frame.getByRole('button', { name: /^(Save|Publish)$/ }).click();

	await expect(page.locator('#messages')).toContainText(
		'{"type":"cms-unauthorized","uid":"browserarticle"}',
	);
	await expect(frame.getByRole('dialog')).toContainText('This editing session has ended');
	await expect(teaser).toHaveValue('Typed before the end');
});

test('an entry created in a frame opens its editor, which saves on', async ({ page }) => {
	const url = await handoff(page, { create: 'article', fields: ['title', 'date', 'teaser'] });
	await host(page, url);
	const frame = page.frameLocator('iframe');
	const messages = page.locator('#messages');
	const save = frame.getByRole('button', { name: /^(Save|Publish)$/ });

	await frame.getByLabel('Title').fill('Created in a frame');
	await frame.getByLabel('Date').fill('2026-11-12');
	await save.click();
	await expect(frame.getByRole('heading', { level: 1 })).toHaveText('Created in a frame');
	await expect(messages).toContainText('"created":true');
	// The host has to learn that nothing is unsaved any more.
	const states = messages.locator('li', { hasText: /cms-(dirty|pristine)/ });
	await expect(states.last()).toContainText('cms-pristine');

	const before = await messages.locator('li', { hasText: 'cms-ok' }).count();
	await frame.getByLabel('Teaser').fill('Written after creating');
	await save.click();
	await expect(messages.locator('li', { hasText: 'cms-ok' })).toHaveCount(before + 1);
});

test('what an embed refuses shows its own page, which lets the host close it', async ({ page }) => {
	const url = await handoff(page, { edit: 'browserarticle' });
	const base = url.slice(0, url.indexOf('/node/'));

	// Creating is outside this embed's scope; the address after it is none of the editor's.
	for (const path of ['/node/create/browserarticle', '/users']) {
		await host(page, base + path);
		const frame = page.frameLocator('iframe');

		await expect(frame.getByRole('heading')).toHaveText('Not available in this editor');
		await frame.getByRole('button', { name: 'Close' }).click();
		await expect(page.locator('#messages')).toContainText(
			'{"type":"cms-cancel","uid":"browserarticle"}',
		);
	}
});

test('an editor opened without the library uploads and offers no browsing', async ({ page }) => {
	await host(page, await handoff(page, { edit: 'browserarticle', fields: ['cover'] }));
	const browsing = page.frameLocator('iframe');

	await expect(browsing.getByRole('button', { name: 'Choose from media' })).toBeVisible();

	await host(
		page,
		await handoff(page, { edit: 'browserarticle', fields: ['cover'], library: false }),
	);
	const uploading = page.frameLocator('iframe');

	await expect(
		uploading.getByRole('button', { name: 'upload a file from your device' }),
	).toBeVisible();
	await expect(uploading.getByRole('button', { name: 'Choose from media' })).toHaveCount(0);
});

test('an editor opened in the order of its host starts and falls back in that order', async ({
	page,
}) => {
	await host(
		page,
		await handoff(page, { edit: 'browserspoken', locales: ['de', 'en'], locale: 'de' }),
	);
	const frame = page.frameLocator('iframe');
	const languages = frame.getByRole('radiogroup', { name: 'Content language' }).first();
	const directions = frame.getByLabel('Directions');

	await expect(languages.getByRole('radio')).toHaveText(['Deutsch', 'English']);
	await expect(languages.getByRole('radio', { name: 'Deutsch' })).toBeChecked();
	await expect(directions).toHaveValue('');
	await expect(directions).toHaveAttribute('placeholder', 'Next to the market');
	await expect(frame.getByText('Fallback from English').first()).toBeVisible();

	// The first language is the one a required text is needed in.
	await directions.fill('Neben dem Markt');
	await frame.getByRole('button', { name: 'Save', exact: true }).click();
	await expect(frame.locator('.cms-field[data-field="name"] .cms-field-error')).toBeVisible();

	await frame.getByLabel('Name').fill('Rathaus');
	await frame.getByRole('button', { name: 'Save', exact: true }).click();
	await expect(page.locator('#messages')).toContainText('{"type":"cms-ok","uid":"browserspoken"}');

	await languages.getByRole('radio', { name: 'English' }).click();
	await expect(frame.getByLabel('Name')).toHaveValue('Town hall');
	await expect(directions).toHaveValue('Next to the market');
});

test('an editor opened in one language shows no other and leaves it as it is', async ({ page }) => {
	await host(page, await handoff(page, { edit: 'browsergerman', locales: ['de'] }));
	const frame = page.frameLocator('iframe');

	await expect(frame.getByLabel('Name')).toHaveValue('');
	await expect(frame.getByRole('radiogroup', { name: 'Content language' })).toHaveCount(0);
	await expect(frame.getByText('Town hall')).toHaveCount(0);

	await frame.getByLabel('Name').fill('Rathaus');
	await frame.getByRole('button', { name: 'Save', exact: true }).click();
	await expect(page.locator('#messages')).toContainText('{"type":"cms-ok","uid":"browsergerman"}');

	const stored = await page.request.get('/api/nodes/browsergerman?view=source', {
		headers: { Authorization: `Bearer ${TOKEN}` },
	});
	expect((await stored.json()).content.name.value).toEqual({ en: 'Town hall', de: 'Rathaus' });
});

test('a frame whose session is unknown tells its host', async ({ page }) => {
	await host(page, `http://127.0.0.1:2140/panel/~${'0'.repeat(64)}/node/browserarticle`);

	await expect(page.locator('#messages')).toContainText('{"type":"cms-unauthorized","uid":null}');
	await expect(page.frameLocator('iframe').getByRole('heading')).toBeVisible();
});

test('a frame sized to the height its editor reports shows all of it without scrolling', async ({
	page,
}) => {
	const scrolls = () =>
		page
			.frameLocator('iframe')
			.locator('.cms-node-pane-scroll')
			.evaluate((element) => element.scrollHeight - element.clientHeight);

	// One field fits the compact layout of a frame below 30rem, all of them the full one.
	await host(page, await handoff(page, { edit: 'browserarticle', fields: ['teaser'] }), '/fit');
	await expect(page.frameLocator('iframe').getByLabel('Teaser')).toBeVisible();
	await expect.poll(scrolls).toBe(0);
	const short = (await heights(page)).at(-1) ?? 0;

	expect(short).toBeLessThan(480);
	await expect(page.locator('iframe')).toHaveCSS('height', `${short}px`);

	await host(page, await handoff(page, { edit: 'browserarticle' }), '/fit');
	await expect(page.frameLocator('iframe').getByLabel('Teaser')).toBeVisible();
	await expect.poll(async () => (await heights(page)).at(-1) ?? 0).toBeGreaterThan(480);
	await expect.poll(scrolls).toBe(0);
	await expect(page.locator('iframe')).toHaveCSS('height', `${(await heights(page)).at(-1)}px`);
});

test('a frame too short for the full layout scrolls the compact one', async ({ page }) => {
	await host(page, await handoff(page, { edit: 'browserarticle' }), '/short');
	await expect(page.frameLocator('iframe').getByLabel('Teaser')).toBeAttached();

	// A wheel, as a user scrolls: a script could scroll even what hides its overflow.
	await page.locator('iframe').hover();
	await page.mouse.wheel(0, 600);
	const embed = page.frameLocator('iframe').locator('.cms-embed');
	await expect.poll(() => embed.evaluate((element) => element.scrollTop)).toBeGreaterThan(0);
});

test('an editor opened to close tells its host to close after saving or creating', async ({
	page,
}) => {
	await host(
		page,
		await handoff(page, { edit: 'browserarticle', fields: ['teaser'], close: true }),
	);
	const frame = page.frameLocator('iframe');
	const messages = page.locator('#messages');

	await frame.getByLabel('Teaser').fill('Saved to close');
	await frame.getByRole('button', { name: 'Save and close' }).click();
	await expect(messages).toContainText('{"type":"cms-ok","uid":"browserarticle","close":true}');

	await host(
		page,
		await handoff(page, { create: 'article', fields: ['title', 'date'], close: true }),
	);
	const creating = page.frameLocator('iframe');
	await creating.getByLabel('Title').fill('Created to close');
	await creating.getByLabel('Date').fill('2026-12-16');
	await creating.getByRole('button', { name: 'Save and close' }).click();
	await expect(page.locator('#messages')).toContainText('"created":true,"close":true');
});
