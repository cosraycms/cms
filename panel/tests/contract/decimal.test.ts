import { execFileSync } from 'node:child_process';
import { resolve } from 'node:path';
import { expect, it } from 'vitest';
import { nest } from '../../src/lib/form-json';

it('keeps decimal text intact through rendering, editing and submission', () => {
	const form = document.createElement('form');
	const stored = '1' + '0'.repeat(320) + '.0100';
	form.innerHTML = execFileSync('php', [resolve('../tests/Fixtures/Panel/field.php')], {
		encoding: 'utf8',
		input: JSON.stringify({
			field: { name: 'price', label: 'Price', control: { name: 'number', props: { exact: true } } },
			data: { value: { zxx: stored } },
			locales: [{ id: 'en', title: 'English' }],
			defaultLocale: 'en',
		}),
	});

	const input = form.elements.namedItem('content[price][value][zxx]') as HTMLInputElement;
	expect(input.value).toBe(stored);

	// Malformed text must reach server validation rather than clear the field.
	for (const text of [stored, '9007199254740993.0100', '1e999', 'invalid', '']) {
		input.value = text;
		expect(nest(new FormData(form).entries() as Iterable<[string, string]>)).toEqual({
			content: { price: { value: { zxx: text } } },
		});
	}
});
