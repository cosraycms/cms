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
	server = createServer((_request, response) => {
		response.writeHead(200, { 'Content-Type': 'text/html' });
		response.end(`<!doctype html><title>Host</title>
			<ol id="messages"></ol>
			<iframe src="${frameUrl}" style="width: 1200px; height: 800px"></iframe>
			<script>
				addEventListener('message', (event) => {
					const item = document.createElement('li');
					item.textContent = event.origin + ' ' + JSON.stringify(event.data);
					document.getElementById('messages').append(item);
				});
			</script>`);
	});
	await new Promise<void>((resolve) => server.listen(2141, 'localhost', resolve));
});

test.afterAll(async () => {
	await new Promise((resolve) => server.close(resolve));
});

/** Opens a host page that frames `url` and records the frame's messages. */
async function host(page: Page, url: string): Promise<void> {
	frameUrl = url;
	await page.goto(`${HOST}/edit`);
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

test('a frame whose session is unknown tells its host', async ({ page }) => {
	await host(page, `http://127.0.0.1:2140/panel/~${'0'.repeat(64)}/node/browserarticle`);

	await expect(page.locator('#messages')).toContainText('{"type":"cms-unauthorized","uid":null}');
	await expect(page.frameLocator('iframe').getByRole('heading')).toBeVisible();
});
