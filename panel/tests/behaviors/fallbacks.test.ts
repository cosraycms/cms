import { execFileSync } from 'node:child_process';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { install } from '../../src/behaviors/fallbacks';
import { install as installRepeater } from '../../src/behaviors/repeater';

vi.mock('sortablejs', () => ({ default: vi.fn() }));

let teardown: () => void;

function render(values: { en?: string; de?: string; zxx?: string }, control = 'text'): void {
	const locales = [
		{ id: 'en', title: 'English' },
		{ id: 'de', title: 'Deutsch', fallback: 'en' },
	];
	const html = execFileSync(
		'php',
		[resolve(dirname(fileURLToPath(import.meta.url)), '../../../tests/Fixtures/Panel/field.php')],
		{
			encoding: 'utf8',
			input: JSON.stringify({
				field: {
					name: 'title',
					translate: true,
					placeholder: 'Title',
					control: { name: control, props: { placeholder: 'Title' } },
				},
				data: { value: values },
				locales,
				defaultLocale: 'de',
				globalLocales: true,
			}),
		},
	);
	const form = document.createElement('form');
	form.setAttribute('data-content-locale-scope', '');
	form.dataset.contentLocales = JSON.stringify(locales);
	form.innerHTML = html;
	document.body.replaceChildren(form);
}

function renderBlocks(): void {
	document.body.innerHTML = `
		<form data-content-locale-scope data-content-locale="de" data-content-locales='[
			{"id":"en","title":"English"},
			{"id":"de","title":"Deutsch","fallback":"en"}
		]'>
			<select data-content-locale-control data-content-locale-select><option value="en">English</option><option value="de" selected>Deutsch</option></select>
			<div class="cms-field">
				<div class="cms-field-body"><div class="cms-field-control">
					<div class="cms-locale-variant" data-locale="en" data-blocks-locale hidden>
						<div class="cms-blocks-editor"><div data-repeater-list>
							<div data-repeater-row><div class="cms-locale-variant" data-locale="en">English block</div><div class="cms-locale-variant" data-locale="de">German block</div></div>
						</div></div>
						<span data-blocks-fallback-source data-template="Fallback from {language}" hidden></span>
					</div>
					<div class="cms-locale-variant" data-locale="de" data-blocks-locale>
						<div class="cms-blocks-editor"><div data-repeater-list></div><button type="button">Add block</button></div>
						<span data-blocks-fallback-source data-template="Fallback from {language}" hidden></span>
					</div>
				</div></div>
			</div>
		</form>`;
}

function input(locale: string): HTMLInputElement | HTMLTextAreaElement {
	return document.querySelector(
		`.cms-locale-variant[data-locale="${locale}"] [data-fallback-input]`,
	)!;
}

function source(locale: string): HTMLElement {
	return document.querySelector(
		`.cms-locale-variant[data-locale="${locale}"] [data-fallback-source]`,
	)!;
}

describe('native fallback previews', () => {
	beforeEach(() => {
		render({ en: 'Hello' });
		teardown = install();
	});

	afterEach(() => {
		teardown();
		document.body.innerHTML = '';
	});

	it('shows fallback text as a placeholder without changing the target value', () => {
		expect(input('de').value).toBe('');
		expect(input('de').placeholder).toBe('Hello');
		expect(source('de').hidden).toBe(false);
		expect(source('de').textContent).toBe('Fallback from English');
	});

	it('keeps the schema placeholder when the target already has content', () => {
		teardown();
		render({ en: 'Hello', de: 'Hallo' });
		teardown = install();

		expect(input('de').placeholder).toBe('Title');
		expect(source('de').hidden).toBe(true);
	});

	it('hides the preview while the empty target is focused and restores it on blur', () => {
		input('de').focus();

		expect(input('de').placeholder).toBe('Title');
		expect(source('de').hidden).toBe(true);
		expect(input('de').value).toBe('');

		input('de').blur();

		expect(input('de').placeholder).toBe('Hello');
		expect(source('de').hidden).toBe(false);
	});

	it('updates previews when the supplying input changes', () => {
		input('en').value = 'Updated';
		input('en').dispatchEvent(new InputEvent('input', { bubbles: true }));

		expect(input('de').placeholder).toBe('Updated');
		expect(input('de').value).toBe('');
	});

	it.each([
		['text', 'Shared "title" & note'],
		['textarea', 'Shared "text" & note\nSecond line'],
		['iframe', '<iframe title="Shared & safe">\n</iframe>'],
	])('previews shared %s content without submitting it as a translation', (control, shared) => {
		teardown();
		const edited = 'Edited English';
		render({ en: '', de: '', zxx: shared }, control);
		teardown = install();

		expect(input('de').placeholder).toBe(shared);
		expect(source('de').textContent).toBe('Fallback from shared content');
		expect(input('de').value).toBe('');
		input('de').focus();
		expect(input('de').placeholder).toBe('Title');
		input('de').blur();
		expect(input('de').placeholder).toBe(shared);

		input('en').value = edited;
		input('en').dispatchEvent(new InputEvent('input', { bubbles: true }));
		expect(input('de').placeholder).toBe(edited);
		expect(Object.fromEntries(new FormData(document.querySelector('form')!))).toEqual({
			'content[title][value][en]': edited,
			'content[title][value][de]': '',
		});

		input('en').value = '';
		input('en').dispatchEvent(new InputEvent('input', { bubbles: true }));
		expect(input('de').placeholder).toBe(shared);
	});

	it.each([0, 1])(
		'keeps a single-language block editor usable with %i existing rows',
		async (count) => {
			teardown();
			const type = 'Cosray\\Block\\Text';
			const html = execFileSync(
				'php',
				[
					resolve(
						dirname(fileURLToPath(import.meta.url)),
						'../../../tests/Fixtures/Panel/field.php',
					),
				],
				{
					encoding: 'utf8',
					input: JSON.stringify({
						field: {
							name: 'content',
							translate: true,
							translateMode: 'asymmetric',
							control: {
								name: 'blocks',
								props: {
									blockTypes: [
										{ type, label: 'Text', fields: [{ name: 'text', control: { name: 'text' } }] },
									],
								},
							},
						},
						data: {
							value: {
								de: Array.from({ length: count }, () => ({
									type,
									fields: { text: { value: { zxx: 'Existing content' } } },
								})),
							},
						},
						locales: [{ id: 'de', title: 'Deutsch' }],
						defaultLocale: 'de',
					}),
				},
			);
			const form = document.createElement('form');
			form.innerHTML = html;
			document.body.replaceChildren(form);
			const stopFallbacks = install();
			const stopRepeater = installRepeater();
			teardown = () => {
				stopRepeater();
				stopFallbacks();
			};

			const add = form.querySelector<HTMLButtonElement>('[data-repeater-footer] button')!;
			expect(add.checkVisibility()).toBe(true);
			add.focus();
			await Promise.resolve();
			expect(add.checkVisibility()).toBe(true);
			add.click();
			await Promise.resolve();

			const inputs = Array.from(form.querySelectorAll<HTMLInputElement>('input[type="text"]'));
			expect(inputs).toHaveLength(count + 1);
			const added = inputs[count];
			expect(added.checkVisibility()).toBe(true);
			expect(document.activeElement).toBe(added);
			added.value = 'New content';
			added.dispatchEvent(new Event('change', { bubbles: true }));
			document.dispatchEvent(new Event('htmx:after:swap'));
			await Promise.resolve();

			expect(inputs.every((input) => input.checkVisibility())).toBe(true);
			const submitted = new FormData(form);
			expect(inputs.map((input) => submitted.get(input.name))).toEqual([
				...Array(count).fill('Existing content'),
				'New content',
			]);
		},
	);

	it('shows an inert source block list without adding rows to the target locale', async () => {
		teardown();
		renderBlocks();
		teardown = install();
		const english = document.querySelector<HTMLElement>('[data-blocks-locale][data-locale="en"]')!;
		const german = document.querySelector<HTMLElement>('[data-blocks-locale][data-locale="de"]')!;

		expect(english.hidden).toBe(false);
		expect(english.inert).toBe(true);
		expect(english.classList.contains('is-fallback-preview')).toBe(true);
		expect(
			english.querySelector<HTMLElement>('.cms-locale-variant[data-locale="en"]')!.hidden,
		).toBe(false);
		expect(
			english.querySelector<HTMLElement>('.cms-locale-variant[data-locale="de"]')!.hidden,
		).toBe(true);
		expect(english.querySelector('[data-blocks-fallback-source]')?.textContent).toBe(
			'Fallback from English',
		);
		expect(german.querySelector('[data-repeater-list]')?.children).toHaveLength(0);

		const add = german.querySelector<HTMLButtonElement>('button')!;
		add.focus();
		await Promise.resolve();
		expect(english.hidden).toBe(true);
		add.blur();
		await Promise.resolve();
		expect(english.hidden).toBe(false);

		const row = document.createElement('div');
		row.setAttribute('data-repeater-row', '');
		german.querySelector('[data-repeater-list]')?.append(row);
		row.dispatchEvent(new CustomEvent('repeater:stamp', { bubbles: true }));

		expect(english.hidden).toBe(true);
		expect(english.inert).toBe(false);
		expect(german.hidden).toBe(false);
		expect(german.querySelector('[data-repeater-list]')?.children).toHaveLength(1);
	});

	it('drops the note of a source block list once its own locale is edited', () => {
		teardown();
		renderBlocks();
		teardown = install();
		const scope = document.querySelector<HTMLElement>('[data-content-locale-scope]')!;
		const control = document.querySelector<HTMLSelectElement>('[data-content-locale-control]')!;
		const english = document.querySelector<HTMLElement>('[data-blocks-locale][data-locale="en"]')!;
		const note = english.querySelector<HTMLElement>('[data-blocks-fallback-source]')!;

		expect(note.textContent).toBe('Fallback from English');

		scope.dataset.contentLocale = 'en';
		control.dispatchEvent(new CustomEvent('content-locale:change', { bubbles: true }));

		expect(english.inert).toBe(false);
		expect(note.hidden).toBe(true);
		expect(note.textContent).toBe('');
	});
});
