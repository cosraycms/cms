import { expect, test } from '@playwright/test';
import { openNode } from './support';

test('a click anywhere on a fallback text starts the translation', async ({ page }) => {
	await openNode(page, 'article');
	// The test app has one locale, so the field is put on the page by hand.
	await page.evaluate(async () => {
		await customElements.whenDefined('cosray-richtext');
		const paragraph = (text: string) => ({
			type: 'paragraph',
			attrs: { class: 'default' },
			content: [{ type: 'text', text }],
		});
		const element = Object.assign(document.createElement('cosray-richtext'), {
			id: 'translated',
			value: {
				en: { type: 'doc', content: ['One', 'Two', 'Three', 'Four', 'Five'].map(paragraph) },
				de: null,
			},
			format: 'cosray-richtext',
			field: { name: 'body', label: 'Body', translate: true },
			locale: 'de',
			locales: {
				default: 'en',
				all: [
					{ id: 'en', title: 'English' },
					{ id: 'de', title: 'Deutsch', fallback: 'en' },
				],
			},
		});
		document.getElementById('main')!.replaceChildren(element);
	});

	const field = page.locator('#translated');
	const fallback = field.locator('.cms-richtext-fallback');
	await expect(fallback).toContainText('Five');
	const box = (await fallback.boundingBox())!;
	await page.mouse.click(box.x + box.width / 2, box.y + box.height * 0.7);
	await page.keyboard.type('Hallo');

	await expect(fallback).toHaveCount(0);
	await expect(field.locator('[contenteditable="true"]')).toHaveText('Hallo');
});
