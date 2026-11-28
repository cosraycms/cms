<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Cosray\Block as Builtin;
use Cosray\Field\Control;
use Cosray\Field\Control\Registry as Controls;
use Cosray\Field\File;
use Cosray\Field\Iframe;
use Cosray\Field\Image;
use Cosray\Field\Link;
use Cosray\Field\Option;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Field\Video;
use Cosray\Field\Youtube;
use Cosray\Locales;
use Cosray\Panel\NodeStatus;
use Cosray\Panel\System;
use Cosray\Richtext\Envelope;
use Cosray\Schema\Tool;
use Cosray\User\Avatar;

/**
 * Renders every panel component against the current stylesheets, so rare
 * states (empty, error, disabled, truncating, both themes) can be checked
 * without hunting for content that happens to produce them.
 *
 * Registered only when `app.debug` is on.
 */
final class Styleguide extends Panel
{
	protected const string AREA = 'styleguide';
	private const int GALLERY_SIZE = 14;

	/** @return array<string, mixed> */
	public function index(Controls $controls): array
	{
		$locales = $this->container->instance(Locales::class);

		return $this->context([
			// Addressable state: one section, one theme, one screenshot.
			// `section` matches the data-section key a section carries.
			'section' => (string) $this->request->param('section', ''),
			'theme' => (string) $this->request->param('theme', ''),
			'tokenGroups' => $this->tokenGroups(),
			'locales' => [
				['id' => 'en', 'title' => 'English'],
				['id' => 'de', 'title' => 'Deutsch', 'fallback' => 'en'],
			],
			'defaultLocale' => 'en',
			'fields' => $this->fields(),
			'alignmentFields' => $this->alignmentFields(),
			'fieldset' => $this->fieldset(),
			'content' => $this->content(),
			'rows' => $this->rows(),
			'stageSamples' => $this->stageSamples(),
			'inspector' => $this->inspector(),
			'richtextFields' => $this->richtextFields($controls),
			'richtextContent' => $this->richtextContent(),
			'codeFields' => $this->codeFields($controls),
			'codeContent' => $this->codeContent(),
			'linkFields' => $this->linkFields($controls),
			'linkContent' => $this->linkContent(),
			'mediaFields' => $this->mediaFields($controls),
			'mediaContent' => $this->mediaContent(),
			'mediaAssets' => $this->mediaAssets(),
			'entriesFields' => $this->entriesFields($controls),
			'entriesContent' => $this->entriesContent(),
			'blocksFields' => $this->blocksFields($controls),
			'blocksContent' => $this->blocksContent(),
			// Media controls need the editor bridge for uploads and the
			// library picker; the payload is the one the editor embeds.
			'system' => new System($this->config, $locales, $this->csrfToken())->payload(),
		]);
	}

	/**
	 * Token groups read out of `tokens.css` rather than listed here, so the
	 * page cannot drift from the stylesheet it documents. Only the `:root`
	 * block is read — the rules after it force a theme, they declare no
	 * tokens.
	 *
	 * @return list<array{title: string, open: bool, tokens: list<array{name: string, value: string, swatch: bool}>}>
	 */
	private function tokenGroups(): array
	{
		$path = $this->panelDir . '/styles/tokens.css';

		if (!is_file($path)) {
			return [];
		}

		$groups = [];
		$title = 'Tokens';
		$declaration = '';
		$comment = [];
		$inRoot = false;
		$inComment = false;
		$inNote = false;

		foreach (preg_split('/\R/', (string) file_get_contents($path)) ?: [] as $line) {
			$line = trim($line);

			if (!$inRoot) {
				$inRoot = $line === ':root {';

				continue;
			}

			if ($line === '}') {
				break;
			}

			// A `/**` block names a group; a plain `/*` block is a note about
			// the token below it and carries no heading.
			if ($inNote || str_starts_with($line, '/*') && !str_starts_with($line, '/**')) {
				$inNote = !str_ends_with($line, '*/');

				continue;
			}

			if ($inComment || str_starts_with($line, '/**')) {
				$inComment = !str_ends_with($line, '*/');
				$text = trim(trim($line, '/*'));

				if ($text !== '' && $comment === []) {
					$comment[] = $text;
				}

				if (!$inComment) {
					$title = $comment[0] ?? $title;
					$comment = [];
				}

				continue;
			}

			// A declaration may span several lines (multi-line color-mix()).
			$declaration = trim($declaration . ' ' . $line);

			if (!str_ends_with($declaration, ';') || !str_starts_with($declaration, '--cms-')) {
				if (str_ends_with($declaration, ';')) {
					$declaration = '';
				}

				continue;
			}

			[$name, $value] = explode(':', $declaration, 2);
			$name = trim($name);
			$declaration = '';

			$groups[$title][] = [
				'name' => $name,
				'value' => trim(rtrim(trim($value), ';')),
				'swatch' => str_contains($name, 'color'),
			];
		}

		// Primitives are the longest and least consulted group — 55 spacing
		// steps ahead of everything worth looking up — so they start collapsed.
		return array_map(
			static fn(string $title, array $tokens): array => [
				'title' => $title,
				'open' => !str_starts_with($title, 'Primitives'),
				'tokens' => $tokens,
			],
			array_keys($groups),
			array_values($groups),
		);
	}

	/**
	 * Field descriptors in the shape the editor passes to `field/item`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function fields(): array
	{
		return [
			[
				'name' => 'title',
				'label' => 'Title',
				'control' => ['name' => 'text', 'props' => ['placeholder' => 'Untitled']],
				'required' => true,
				'description' => 'Shown in listings, search results and when the page is shared.',
			],
			[
				'name' => 'teaser',
				'label' => 'Teaser',
				'control' => ['name' => 'textarea', 'props' => []],
				'translate' => true,
			],
			[
				'name' => 'category',
				'label' => 'Category',
				'control' => ['name' => 'option', 'props' => []],
				'options' => ['news', 'event', 'press'],
			],
			[
				'name' => 'weight',
				'label' => 'Weight',
				'control' => ['name' => 'number', 'props' => []],
				'width' => 50,
			],
			[
				'name' => 'featured',
				'label' => 'Featured',
				'control' => ['name' => 'checkbox', 'props' => []],
				'width' => 50,
			],
			[
				'name' => 'accent',
				'label' => 'Accent color',
				'control' => ['name' => 'color', 'props' => []],
				'options' => [
					['value' => '#e54231', 'label' => 'Signal red'],
					['value' => '#2f6fdb', 'label' => 'Ocean blue'],
					['value' => '#2e9e5b', 'label' => 'Meadow green'],
					'#1d1d1b',
				],
				'width' => 50,
			],
			[
				'name' => 'background',
				'label' => 'Background color',
				'control' => ['name' => 'color', 'props' => []],
				'width' => 50,
			],
			[
				'name' => 'locked',
				'label' => 'Locked',
				'control' => ['name' => 'text', 'props' => []],
				'immutable' => true,
				'description' => 'Immutable fields render read-only.',
			],
			[
				'name' => 'invalid',
				'label' => 'Invalid',
				'control' => ['name' => 'text', 'props' => []],
				'required' => true,
				'description' => 'Marked invalid the way the save path marks a field that failed.',
			],
			[
				'name' => 'overflow',
				'label' => 'A label long enough to find out what happens when it does not fit',
				'control' => ['name' => 'text', 'props' => []],
			],
		];
	}

	/** @return list<array<string, mixed>> */
	private function alignmentFields(): array
	{
		return [
			[
				'name' => 'alignmentShort',
				'label' => 'Short label',
				'control' => Control::text()->array(),
				'width' => 25,
				'required' => true,
				'description' => 'Help stays next to this input, even beside a taller control.',
			],
			[
				'name' => 'alignmentLong',
				'label' => 'A longer label that wraps across multiple lines',
				'control' => Control::text()->array(),
				'width' => 25,
			],
			[
				'name' => 'alignmentDate',
				'label' => 'Date',
				'control' => Control::date()->array(),
				'width' => 25,
			],
			[
				'name' => 'alignmentTall',
				'label' => 'Taller control',
				'control' => Control::textarea()->array(),
				'width' => 25,
			],
			[
				'name' => 'alignmentSpan',
				'label' => 'Spans two rows',
				'control' => Control::textarea()->array(),
				'width' => 50,
				'rowspan' => 2,
				'description' => 'The control keeps its own height; the next two fields sit beside it.',
			],
			[
				'name' => 'alignmentNext',
				'label' => 'Beside the spanning field',
				'control' => Control::text()->array(),
				'width' => 50,
			],
			[
				'name' => 'alignmentLast',
				'label' => 'Second row beside the spanning field',
				'control' => Control::text()->array(),
				'width' => 50,
			],
			[
				'name' => 'alignmentToggle',
				'label' => 'Show conditional field',
				'control' => Control::checkbox()->array(),
				'width' => 25,
			],
			[
				'name' => 'alignmentConditional',
				'label' => 'A conditional field with a longer label',
				'control' => Control::text()->array(),
				'width' => 25,
				'required' => true,
				'when' => ['field' => 'alignmentToggle', 'op' => 'truthy', 'value' => null],
			],
			[
				'name' => 'alignmentAlways',
				'label' => 'Always visible',
				'control' => Control::text()->array(),
				'width' => 50,
			],
		];
	}

	/**
	 * A fieldset descriptor in the shape the editor passes to `field/fieldset`;
	 * its members come out of `fields()`, the rest render as a loose run below
	 * it — the two section forms the editor sheet knows.
	 *
	 * @return array<string, mixed>
	 */
	private function fieldset(): array
	{
		return [
			'name' => 'basics',
			'label' => 'Basics',
			'description' => 'Title and teaser are shown in listings, search results and when the page is shared.',
			'fields' => ['title', 'teaser'],
		];
	}

	/**
	 * Richtext descriptors: the built-in default toolbar, a field trimmed
	 * the way `#[Tools]` would, one of marks only, which gets a bubble, and
	 * a `RichLine`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function richtextFields(Controls $controls): array
	{
		$control = Control::richtext()->resolve($controls)->array();

		return [
			[
				'name' => 'rtDefault',
				'label' => 'Richtext — default tools',
				'control' => $control,
				'tools' => array_map(static fn(Tool $tool): string => $tool->value, Tool::DEFAULT),
				'richtextClasses' => (object) [],
				'richtextStyles' => (object) [],
			],
			[
				'name' => 'rtTrimmed',
				'label' => 'Richtext — #[Tools(Bold, Italic, Link, Source)]',
				'control' => $control,
				'tools' => ['bold', 'italic', 'link', 'source'],
				'richtextClasses' => (object) [],
				'richtextStyles' => (object) [],
			],
			[
				'name' => 'rtMarks',
				'label' => 'Richtext — #[Tools(Tool::MINIMAL)], a bubble on the selection',
				'control' => $control,
				'tools' => array_map(static fn(Tool $tool): string => $tool->value, Tool::MINIMAL),
				'richtextClasses' => (object) [],
				'richtextStyles' => (object) [],
			],
			[
				'name' => 'rtLine',
				'label' => 'RichLine — one line of formatted text',
				'control' => $control,
				'line' => true,
				'tools' => array_map(static fn(Tool $tool): string => $tool->value, Tool::MINIMAL),
				'richtextClasses' => (object) [],
				'richtextStyles' => (object) [],
			],
			// The state an element control cannot be checked in anywhere else:
			// the document without its toolbar, refusing input.
			[
				'name' => 'rtReadonly',
				'label' => 'Richtext — read-only',
				'control' => $control,
				'immutable' => true,
				'tools' => array_map(static fn(Tool $tool): string => $tool->value, Tool::DEFAULT),
				'richtextClasses' => (object) [],
				'richtextStyles' => (object) [],
			],
		];
	}

	/**
	 * Media descriptors in every shape the controls take: a single image
	 * and a gallery, a single file and a list, a video — filled, empty
	 * and read-only.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function mediaFields(Controls $controls): array
	{
		$control = Control::image()->resolve($controls)->array();
		$file = Control::file()->resolve($controls)->array();
		$video = Control::video()->resolve($controls)->array();
		$single = ['min' => 0, 'max' => 1];
		$many = ['min' => 0, 'max' => -1];

		return [
			[
				'name' => 'cover',
				'label' => 'Cover image',
				'type' => Image::class,
				'control' => $control,
				'limit' => $single,
				'translate' => true,
				'caption' => true,
				'attribution' => true,
				'link' => true,
				'cropping' => true,
				'description' => 'The edit button and the thumbnail open the details; this field offers a caption, an attribution and a link.',
			],
			[
				'name' => 'coverPlain',
				'label' => 'Cover image — alt text only',
				'type' => Image::class,
				'control' => $control,
				'limit' => $single,
				'cropping' => true,
				'description' => 'A plain image field offers no caption or attribution. Its focal point comes from the media screen.',
			],
			[
				'name' => 'coverEmpty',
				'label' => 'Cover image — empty, required',
				'type' => Image::class,
				'control' => $control,
				'limit' => $single,
				'required' => true,
			],
			[
				'name' => 'gallery',
				'label' => 'Gallery',
				'type' => Image::class,
				'control' => $control,
				'limit' => $many,
				'caption' => true,
				'cropping' => true,
				'requiredItems' => ['alt'],
				'description' => 'A tile shows its edit and remove buttons on hover and opens the same details; tiles reorder by drag. This field requires an alt text, so a tile without one is marked.',
			],
			[
				'name' => 'galleryEmpty',
				'label' => 'Gallery — empty',
				'type' => Image::class,
				'control' => $control,
				'limit' => $many,
			],
			// The read-only state: the picture and its per-use texts stay,
			// everything that would replace or drop the file is gone.
			[
				'name' => 'coverReadonly',
				'label' => 'Cover image — read-only',
				'type' => Image::class,
				'control' => $control,
				'limit' => $single,
				'caption' => true,
				'immutable' => true,
			],
			[
				'name' => 'downloads',
				'label' => 'Downloads',
				'type' => File::class,
				'control' => $file,
				'limit' => ['min' => 0, 'max' => 5],
				'description' => 'Rows reorder by drag; the pencil edits the title.',
			],
			[
				'name' => 'brochure',
				'label' => 'Brochure',
				'type' => File::class,
				'control' => $file,
				'limit' => $single,
			],
			[
				'name' => 'brochureEmpty',
				'label' => 'Brochure — empty',
				'type' => File::class,
				'control' => $file,
				'limit' => $single,
			],
			[
				'name' => 'downloadsReadonly',
				'label' => 'Downloads — read-only',
				'type' => File::class,
				'control' => $file,
				'limit' => $many,
				'immutable' => true,
			],
			[
				'name' => 'clip',
				'label' => 'Clip',
				'type' => Video::class,
				'control' => $video,
				'limit' => $single,
			],
			[
				'name' => 'clipEmpty',
				'label' => 'Clip — empty',
				'type' => Video::class,
				'control' => $video,
				'limit' => $single,
			],
		];
	}

	/**
	 * Entries descriptors: a field allowing two entry types — one with an
	 * image, so rows carry a thumb — and a single-type field with no rows.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function entriesFields(Controls $controls): array
	{
		$image = Control::image()->resolve($controls)->array();
		$text = static fn(string $name, string $label, int $width = 100): array => [
			'name' => $name,
			'label' => $label,
			'type' => Text::class,
			'control' => ['name' => 'text', 'props' => []],
			'width' => $width,
		];
		$person = [
			'type' => 'App\\Styleguide\\Person',
			'label' => 'Person',
			'fields' => [
				[
					'name' => 'photo',
					'label' => 'Photo',
					'type' => Image::class,
					'control' => $image,
					'limit' => ['min' => 0, 'max' => 1],
					'width' => 34,
				],
				$text('name', 'Name', 66) + ['required' => true],
				$text('role', 'Role', 66),
			],
			'fieldsets' => [],
		];
		$quote = [
			'type' => 'App\\Styleguide\\Quote',
			'label' => 'Quote',
			'fields' => [
				[
					'name' => 'text',
					'label' => 'Quote',
					'type' => Textarea::class,
					'control' => ['name' => 'textarea', 'props' => []],
				],
				$text('author', 'Author'),
			],
			'fieldsets' => [],
		];

		return [
			[
				'name' => 'team',
				'label' => 'Team',
				'control' => [
					'name' => 'entries',
					'props' => ['entryTypes' => [$person, $quote], 'min' => 0],
				],
				'description' => 'Rows collapse to a summary; the summary follows the form while typing.',
			],
			[
				'name' => 'teamEmpty',
				'label' => 'Team — empty, one type',
				'control' => [
					'name' => 'entries',
					'props' => ['entryTypes' => [$person], 'min' => 0, 'max' => 3],
				],
			],
			// A read-only repeater: rows readable, nothing that restructures
			// them — no adders, grip, row menu or sub-field input.
			[
				'name' => 'teamReadonly',
				'label' => 'Team — read-only',
				'control' => [
					'name' => 'entries',
					'props' => ['entryTypes' => [$person], 'min' => 0],
				],
				'immutable' => true,
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function entriesContent(): array
	{
		$person = static fn(string $uid, ?string $photo, string $name, string $role): array => [
			'uid' => $uid,
			'type' => 'App\\Styleguide\\Person',
			'fields' => [
				'photo' => ['value' => ['zxx' => $photo === null ? [] : [['uid' => $photo]]]],
				'name' => ['value' => ['zxx' => $name]],
				'role' => ['value' => ['zxx' => $role]],
			],
		];

		return [
			'team' => [
				'value' => [
					'zxx' => [
						$person('sg-person-1', 'sg-cover', 'Anja Reinhardt', 'Head brewer'),
						$person('sg-person-2', null, 'Sofia Mendes', ''),
						[
							'uid' => 'sg-quote-1',
							'type' => 'App\\Styleguide\\Quote',
							'fields' => [
								'text' => ['value' => ['zxx' => str_repeat(
									'A quote long enough to be cut short in the summary line. ',
									3,
								)]],
								'author' => ['value' => ['zxx' => 'Anonymous']],
							],
						],
					],
				],
			],
			'teamEmpty' => ['value' => ['zxx' => []]],
			'teamReadonly' => [
				'value' => [
					'zxx' => [$person('sg-person-3', 'sg-cover', 'Imported person', 'From the supplier feed')],
				],
			],
		];
	}

	/**
	 * Blocks descriptors: a one-column symmetric field (a quiet list whose
	 * richtext and heading translate inside the row) and a twelve-column
	 * asymmetric field (bordered cells, one list per locale) in the shape
	 * `Field\Blocks::control()` emits.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function blocksFields(Controls $controls): array
	{
		$richtext = Control::richtext()->resolve($controls)->array();
		$image = Control::image()->resolve($controls)->array();
		$video = Control::video()->resolve($controls)->array();
		$meta = Control::group([
			['key' => 'class', 'label' => 'CSS class', 'control' => Control::text()],
			['key' => 'id', 'label' => 'Element ID', 'control' => Control::text()],
		])->array();
		$aspect = Control::group([
			[
				'key' => 'aspectRatioX',
				'label' => 'Aspect ratio width',
				'control' => Control::number(step: 1, min: 1),
				'width' => 50,
			],
			[
				'key' => 'aspectRatioY',
				'label' => 'Aspect ratio height',
				'control' => Control::number(step: 1, min: 1),
				'width' => 50,
			],
		])->array();
		$build = static fn(bool $translate): array => [
			[
				'type' => Builtin\RichText::class,
				'handle' => 'richtext',
				'label' => 'Text',
				// Mirrors Blocks::blockTypeProperties(): one visible field, no label.
				'labels' => false,
				'fields' => [
					[
						'name' => 'text',
						'label' => 'Text',
						'type' => RichText::class,
						'control' => $richtext,
						'translate' => $translate,
						'tools' => array_map(static fn(Tool $tool): string => $tool->value, Tool::DEFAULT),
						'richtextClasses' => (object) [],
						'richtextStyles' => (object) [],
					],
				],
				'fieldsets' => [],
			],
			[
				'type' => Builtin\Heading::class,
				'handle' => 'heading',
				'label' => 'Heading',
				'editor' => 'field/blocks/types/heading',
				// Two visible fields, so the labels stay.
				'labels' => true,
				'fields' => [
					[
						'name' => 'text',
						'label' => 'Heading text',
						'type' => Text::class,
						'control' => ['name' => 'text', 'props' => []],
						'translate' => $translate,
						'width' => 75,
					],
					[
						'name' => 'level',
						'label' => 'Level',
						'type' => Option::class,
						'control' => ['name' => 'option', 'props' => []],
						'options' => ['1', '2', '3', '4', '5', '6'],
						'width' => 25,
					],
				],
				'fieldsets' => [],
			],
			[
				'type' => Builtin\Youtube::class,
				'handle' => 'youtube',
				'label' => 'YouTube video',
				'labels' => false,
				'fields' => [
					[
						'name' => 'video',
						'label' => 'YouTube video',
						'type' => Youtube::class,
						'control' => ['name' => 'youtube', 'props' => []],
						'placeholder' => 'Paste a YouTube URL or video ID…',
						'metaControl' => $aspect,
					],
				],
				'fieldsets' => [],
			],
			[
				'type' => Builtin\Iframe::class,
				'handle' => 'iframe',
				'label' => 'Iframe',
				'labels' => false,
				'fields' => [
					[
						'name' => 'code',
						'label' => 'Iframe',
						'type' => Iframe::class,
						'control' => ['name' => 'iframe', 'props' => []],
						'placeholder' => 'Paste the embed code',
					],
				],
				'fieldsets' => [],
			],
			[
				'type' => Builtin\Images::class,
				'handle' => 'images',
				'label' => __('block:images'),
				'labels' => false,
				'fields' => [[
					'name' => 'images',
					'label' => __('block:images'),
					'control' => $image,
					'translate' => $translate,
				]],
			],
			[
				'type' => Builtin\Video::class,
				'handle' => 'video',
				'label' => __('block:video'),
				'labels' => false,
				'fields' => [[
					'name' => 'video',
					'label' => __('block:video'),
					'control' => $video,
					'translate' => $translate,
				]],
			],
			[
				'type' => Builtin\Image::class,
				'handle' => 'image',
				'label' => 'Image',
				// Mirrors Blocks::blockTypeProperties(): one visible field, no label.
				'labels' => false,
				'fields' => [
					[
						'name' => 'image',
						'label' => 'Image',
						'type' => Image::class,
						'control' => $image,
						'limit' => ['min' => 0, 'max' => 1],
						'translate' => $translate,
					],
				],
				'fieldsets' => [],
			],
		];
		// Mirrors Blocks::blockTypeProperties(): every sub-field renders inside a block.
		$types = static fn(bool $translate): array => array_map(
			static fn(array $type): array => [
				...$type,
				'fields' => array_map(
					static fn(array $field): array => [...$field, 'presentation' => 'block'],
					$type['fields'],
				),
			],
			$build($translate),
		);

		return [
			[
				'name' => 'story',
				'label' => 'Story — one column, translated in the row',
				'control' => [
					'name' => 'blocks',
					'props' => [
						'blockTypes' => $types(true),
						'commonTypes' => [Builtin\RichText::class, Builtin\Image::class],
						'columns' => 1,
						'min' => 1,
						'responsive' => 'stack',
						'meta' => $meta,
					],
				],
				'translate' => true,
				'translateMode' => 'symmetric',
				'description' => 'Explicit common choices: Text and Image. More blocks opens the complete searchable catalog.',
			],
			[
				'name' => 'grid',
				'label' => 'Grid — twelve columns, one list per locale',
				'control' => [
					'name' => 'blocks',
					'props' => [
						'blockTypes' => $types(false),
						'columns' => 12,
						'min' => 2,
						'responsive' => 'stack',
						'meta' => $meta,
					],
				],
				'translate' => true,
				'translateMode' => 'asymmetric',
				'description' => 'Default first-five menu and all seven types in the catalog. Drag an edge to resize; the gear holds layout settings.',
			],
			[
				'name' => 'singleBlock',
				'label' => 'One type — direct insertion',
				'control' => Control::blocks()
					->prop('blockTypes', [$types(false)[1]])
					->array(),
			],
			[
				'name' => 'fewBlocks',
				'label' => 'Small catalog — no redundant More action',
				'control' => Control::blocks()
					->prop('blockTypes', array_slice($types(false), 0, 3))
					->array(),
			],
			[
				'name' => 'settingsBlocks',
				'label' => 'Settings fields — details in the block dialog',
				'description' => 'The button keeps its label on the canvas and its target and style in the dialog; the spacer has nothing else to show.',
				'control' => Control::blocks()
					->prop('blockTypes', [
						[
							'type' => 'Styleguide\\Button',
							'handle' => 'button',
							'label' => 'Button',
							// Mirrors Blocks::blockTypeProperties(): one field on the canvas, no label.
							'labels' => false,
							'fields' => [
								[
									'name' => 'label',
									'label' => 'Label',
									'type' => Text::class,
									'control' => ['name' => 'text', 'props' => []],
									'presentation' => 'block',
								],
								[
									'name' => 'target',
									'label' => 'Target',
									'type' => Link::class,
									'control' => Control::link()->resolve($controls)->array(),
									'required' => true,
									'settings' => true,
								],
								[
									'name' => 'style',
									'label' => 'Style',
									'type' => Option::class,
									'control' => ['name' => 'option', 'props' => []],
									'options' => ['filled', 'outlined'],
									'settings' => true,
									'width' => 50,
								],
							],
							'fieldsets' => [],
						],
						[
							'type' => 'Styleguide\\Spacer',
							'handle' => 'spacer',
							'label' => 'Spacer',
							'labels' => true,
							'fields' => [[
								'name' => 'height',
								'label' => 'Height',
								'type' => Option::class,
								'control' => ['name' => 'option', 'props' => []],
								'options' => ['s', 'm', 'l'],
								'settings' => true,
							]],
							'fieldsets' => [],
						],
					])
					->array(),
			],
			[
				'name' => 'noBlocks',
				'label' => 'No allowed types — insertion unavailable',
				'control' => Control::blocks()->prop('blockTypes', [])->array(),
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function blocksContent(): array
	{
		$doc = static fn(string $text): array => [
			'type' => 'doc',
			'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
		];
		$layout = static fn(int $colspan, int $rowspan = 1, int $col = 0, int $row = 0): array => [
			'colspan' => $colspan,
			'rowspan' => $rowspan,
			...($col > 0 ? ['col' => $col, 'row' => $row] : []),
		];
		$richtext = static fn(string $uid, array $layout, array $value): array => [
			'uid' => $uid,
			'type' => Builtin\RichText::class,
			'layout' => $layout,
			'fields' => [
				'text' => [
					'type' => RichText::class,
					'format' => Envelope::FORMAT,
					'version' => Envelope::VERSION,
					'value' => $value,
				],
			],
		];
		$heading = static fn(string $uid, array $layout, array $text, string $level): array => [
			'uid' => $uid,
			'type' => Builtin\Heading::class,
			'layout' => $layout,
			'fields' => [
				'text' => ['type' => Text::class, 'value' => $text],
				'level' => ['type' => Option::class, 'value' => ['zxx' => $level]],
			],
		];
		$image = static fn(string $uid, array $layout, string $asset): array => [
			'uid' => $uid,
			'type' => Builtin\Image::class,
			'layout' => $layout,
			'fields' => ['image' => ['type' => Image::class, 'value' => ['zxx' => [['uid' => $asset]]]]],
		];
		$youtube = static fn(string $uid, array $layout, string $id): array => [
			'uid' => $uid,
			'type' => Builtin\Youtube::class,
			'layout' => $layout,
			'fields' => [
				'video' => [
					'type' => Youtube::class,
					'value' => ['zxx' => $id],
					'meta' => ['aspectRatioX' => ['zxx' => 16], 'aspectRatioY' => ['zxx' => 9]],
				],
			],
		];
		$iframe = static fn(string $uid, array $layout, string $code): array => [
			'uid' => $uid,
			'type' => Builtin\Iframe::class,
			'layout' => $layout,
			'fields' => ['code' => ['type' => Iframe::class, 'value' => ['zxx' => $code]]],
		];
		$video = static fn(string $uid, array $layout, string $asset): array => [
			'uid' => $uid,
			'type' => Builtin\Video::class,
			'layout' => $layout,
			'fields' => ['video' => ['type' => Video::class, 'value' => ['zxx' => [['uid' => $asset]]]]],
		];
		$split = static fn(string $uid, array $layout, array ...$blocks): array => [
			'uid' => $uid,
			'layout' => $layout,
			'blocks' => $blocks,
		];
		$images = static fn(string $uid, array $layout, array $assets, array $meta): array => [
			'uid' => $uid,
			'type' => Builtin\Images::class,
			'layout' => $layout,
			'fields' => [
				'images' => [
					'type' => Image::class,
					'value' => ['zxx' => array_map(static fn(string $asset): array => ['uid' => $asset], $assets)],
					'meta' => $meta,
				],
			],
		];

		return [
			'story' => [
				'value' => [
					'zxx' => [
						$heading('sg-story-1', $layout(1), ['en' => 'The brewhouse', 'de' => 'Das Sudhaus'], '2'),
						$richtext('sg-story-2', $layout(1), [
							'en' => $doc('The new mash tun arrives in autumn.'),
							'de' => $doc('Die neue Maischepfanne wird im Herbst eingebaut.'),
						]),
						$richtext('sg-story-3', $layout(1), [
							'en' => $doc('Opening hours: Tuesday to Saturday, 10 to 18.'),
							'de' => $doc('Öffnungszeiten: Dienstag bis Samstag, 10 bis 18 Uhr.'),
						]),
						$image('sg-story-4', $layout(1), 'sg-cover'),
						$images('sg-story-5', $layout(1), array_map(self::galleryUid(...), range(1, 6)), ['ratio' => [
							'zxx' => '3/2',
						]]),
					],
				],
			],
			'settingsBlocks' => [
				'value' => [
					'zxx' => [
						[
							'uid' => 'sg-settings-1',
							'type' => 'Styleguide\\Button',
							'fields' => [
								'label' => ['type' => Text::class, 'value' => ['zxx' => 'Download the plan']],
								'target' => [
									'type' => Link::class,
									'value' => ['zxx' => ['href' => 'https://example.org/plan.pdf']],
								],
								'style' => ['type' => Option::class, 'value' => ['zxx' => 'outlined']],
							],
						],
						[
							'uid' => 'sg-settings-2',
							'type' => 'Styleguide\\Spacer',
							'fields' => ['height' => ['type' => Option::class, 'value' => ['zxx' => 'm']]],
						],
					],
				],
			],
			'grid' => [
				'value' => [
					'en' => [
						$image('sg-grid-1', $layout(4, 2, 1, 1), self::galleryUid(1)),
						$richtext('sg-grid-2', $layout(8, 1, 5, 1), [
							'zxx' => $doc('Eight columns beside a two-row image.'),
						]),
						$richtext('sg-grid-3', $layout(8, 1, 5, 2), [
							'zxx' => $doc('The second row of the same pair.'),
						]),
						$heading('sg-grid-4', $layout(6, 1, 4, 3), ['zxx' => 'Centered on the grid'], '3'),
						$richtext('sg-grid-5', $layout(4, 1, 1, 4), ['zxx' => $doc('A third.')]),
						$richtext('sg-grid-6', $layout(4, 1, 5, 4), ['zxx' => $doc('Another third.')]),
						$richtext('sg-grid-7', $layout(4, 1, 9, 4), ['zxx' => $doc('And the last third.')]),
						$youtube('sg-grid-8', $layout(6, 1, 1, 5), 'dQw4w9WgXcQ'),
						$video('sg-grid-10', $layout(6, 1, 7, 5), 'sg-clip'),
						$iframe(
							'sg-grid-9',
							$layout(6, 1, 1, 6),
							'<iframe src="https://example.org/embed" title="Map"></iframe>',
						),
						$split(
							'sg-grid-11',
							$layout(6, 2, 7, 6),
							$image('sg-grid-12', $layout(3, 2), self::galleryUid(2)),
							$richtext('sg-grid-13', $layout(3, 2), [
								'zxx' => $doc('Split into columns beside its image.'),
							]),
						),
						$split(
							'sg-grid-14',
							$layout(6, 2, 1, 7),
							$richtext('sg-grid-15', $layout(6), ['zxx' => $doc('Split into rows: the upper one.')]),
							$richtext('sg-grid-16', $layout(6), ['zxx' => $doc('And the lower one.')]),
						),
					],
					'de' => [
						$heading('sg-grid-8', $layout(12, 1, 1, 1), ['zxx' => 'Die deutsche Liste'], '2'),
						$richtext('sg-grid-9', $layout(6, 1, 1, 2), ['zxx' => $doc('Eine eigene Liste je Sprache.')]),
					],
				],
				'meta' => [],
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function mediaContent(): array
	{
		$gallery = [];

		for ($i = 1; $i <= self::GALLERY_SIZE; $i++) {
			$gallery[] = ['uid' => self::galleryUid($i)];
		}

		$gallery[2]['meta'] = ['alt' => ['zxx' => 'Bottling line at full speed']];
		$gallery[3]['meta'] = ['focal' => ['x' => 0.75, 'y' => 0.25]];
		$gallery[4]['meta'] = ['crop' => ['x' => 0.25, 'y' => 0.25, 'w' => 0.5, 'h' => 0.5]];

		return [
			'cover' => [
				'value' => [
					'zxx' => [[
						'uid' => 'sg-cover',
						'meta' => ['alt' => [
							'en' => 'Copper kettles in the brewhouse',
							'de' => 'Kupferkessel im Sudhaus',
						]],
					]],
				],
			],
			'coverPlain' => ['value' => ['zxx' => [['uid' => 'sg-cover']]]],
			'coverEmpty' => ['value' => ['zxx' => []]],
			'coverReadonly' => [
				'value' => [
					'zxx' => [[
						'uid' => 'sg-cover',
						'meta' => ['caption' => ['zxx' => 'Provided by the image supplier']],
					]],
				],
			],
			'gallery' => ['value' => ['zxx' => $gallery]],
			'galleryEmpty' => ['value' => ['zxx' => []]],
			'downloads' => [
				'value' => [
					'zxx' => [
						['uid' => 'sg-brochure', 'meta' => ['title' => ['zxx' => 'Brewery brochure']]],
						['uid' => 'sg-terms'],
						['uid' => 'sg-cover'],
					],
				],
			],
			'brochure' => ['value' => ['zxx' => [['uid' => 'sg-brochure']]]],
			'brochureEmpty' => ['value' => ['zxx' => []]],
			'downloadsReadonly' => [
				'value' => ['zxx' => [['uid' => 'sg-brochure'], ['uid' => 'sg-terms']]],
			],
			'clip' => ['value' => ['zxx' => [['uid' => 'sg-clip']]]],
			'clipEmpty' => ['value' => ['zxx' => []]],
		];
	}

	private static function galleryUid(int $i): string
	{
		return sprintf('sg-gallery-%02d', $i);
	}

	/**
	 * Catalog rows for the fixture uids. The thumbnails are inline SVG
	 * plates in shifting hues, so the samples need no files on disk.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function mediaAssets(): array
	{
		$plate = static function (int $hue, string $filename, int $width, int $height, int $bytes): array {
			$svg = sprintf(
				'<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 4 3">'
					. '<rect width="4" height="3" fill="hsl(%d, 35%%, 62%%)"/></svg>',
				$hue,
			);
			$url = 'data:image/svg+xml,' . rawurlencode($svg);

			return [
				'filename' => $filename,
				'url' => $url,
				'thumbUrl' => $url,
				'kind' => 'image',
				'mime' => 'image/jpeg',
				'width' => $width,
				'height' => $height,
				'bytes' => $bytes,
			];
		};

		$assets = ['sg-cover' => $plate(28, 'sudhaus-kupferkessel.jpg', 2400, 1600, 862208)];
		$assets['sg-cover']['meta'] = [
			'caption' => ['en' => 'Copper kettles in the brewhouse', 'de' => 'Kupferkessel im Sudhaus'],
			'attribution' => '© Jane Doe',
			'focal' => ['x' => 0.3, 'y' => 0.4],
		];
		$assets['sg-clip'] = [
			'filename' => 'brauerei-rundgang.mp4',
			'url' => 'data:video/mp4,',
			'kind' => 'video',
			'mime' => 'video/mp4',
			'bytes' => 18_874_368,
		];
		$assets['sg-brochure'] = [
			'filename' => 'brauerei-prospekt-2026.pdf',
			'url' => 'data:application/pdf,',
			'kind' => 'file',
			'mime' => 'application/pdf',
			'bytes' => 939_305,
		];
		$assets['sg-terms'] = [
			'filename' => 'agb-gastronomie-lieferung.docx',
			'url' => 'data:application/octet-stream,',
			'kind' => 'file',
			'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			'bytes' => 46_490,
		];

		for ($i = 1; $i <= self::GALLERY_SIZE; $i++) {
			$assets[self::galleryUid($i)] = $plate(
				($i * 47) % 360,
				sprintf('brauerei-rundgang-%02d.jpg', $i),
				1800,
				1200,
				300000 + ($i * 41213),
			);
		}

		// Catalog text a neutral image block shows in the site's default locale.
		$assets[self::galleryUid(1)]['meta'] = ['caption' => ['en' => 'First stop of the brewery tour']];

		return $assets;
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function richtextContent(): array
	{
		$doc = static fn(string $heading, string $text): array => [
			'type' => 'doc',
			'content' => [
				[
					'type' => 'heading',
					'attrs' => ['level' => 2],
					'content' => [['type' => 'text', 'text' => $heading]],
				],
				['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
			],
		];

		return [
			'rtDefault' => [
				'value' => ['zxx' => $doc('Sudhaus', 'Die neue Maischepfanne wird im Herbst eingebaut.')],
				'format' => Envelope::FORMAT,
				'version' => Envelope::VERSION,
			],
			'rtTrimmed' => [
				'value' => ['zxx' => $doc('Presse', 'Nur Fett, Kursiv, Link und die Quelltextansicht.')],
				'format' => Envelope::FORMAT,
				'version' => Envelope::VERSION,
			],
			'rtLine' => [
				'value' => [
					'zxx' => [
						'type' => 'doc',
						'content' => [[
							'type' => 'paragraph',
							'content' => [
								['type' => 'text', 'text' => 'Frisch gebraut', 'marks' => [['type' => 'bold']]],
								['type' => 'text', 'text' => ' im Sudhaus'],
							],
						]],
					],
				],
				'format' => Envelope::FORMAT,
				'version' => Envelope::VERSION,
			],
			'rtMarks' => [
				'value' => [
					'zxx' => [
						'type' => 'doc',
						'content' => [[
							'type' => 'paragraph',
							'content' => [['type' => 'text', 'text' => 'Text markieren, um ihn auszuzeichnen.']],
						]],
					],
				],
				'format' => Envelope::FORMAT,
				'version' => Envelope::VERSION,
			],
		];
	}

	/**
	 * Code descriptors: a field offering several syntaxes, a translated one
	 * whose empty German value shows the English fallback, and the
	 * read-only state.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function codeFields(Controls $controls): array
	{
		$control = Control::code()->resolve($controls)->array();

		return [
			[
				'name' => 'codeEmbed',
				'label' => 'Code — html, css, javascript',
				'control' => $control,
				'syntaxes' => ['html', 'css', 'javascript'],
			],
			[
				'name' => 'codeConfig',
				'label' => 'Code — translated yaml',
				'control' => $control,
				'translate' => true,
				'syntaxes' => ['yaml'],
			],
			[
				'name' => 'codeReadonly',
				'label' => 'Code — read-only',
				'control' => $control,
				'immutable' => true,
				'syntaxes' => ['json', 'php'],
			],
		];
	}

	/**
	 * @return array<string, array<string, mixed>>
	 */
	private function codeContent(): array
	{
		$embed = <<<'HTML'
			<style>
				.map { aspect-ratio: 16 / 9; }
			</style>
			<div class="map" data-zoom="12"></div>
			<script>
				// Loads the map once the frame is visible.
				const map = document.querySelector('.map');
				map.dataset.ready = 'true';
			</script>
			HTML;
		$config = <<<'YAML'
			# Opening hours shown in the footer
			days:
			  - Mon–Fri
			  - Sat
			hours: "11:00–22:00"
			closed: false
			YAML;
		$json = <<<'JSON'
			{
				"brew": "Lager",
				"gravity": 12.5,
				"hops": ["Hallertauer", "Tettnanger"],
				"filtered": true
			}
			JSON;

		return [
			'codeEmbed' => ['value' => ['zxx' => $embed], 'meta' => ['syntax' => ['zxx' => 'html']]],
			'codeConfig' => ['value' => ['en' => $config, 'de' => ''], 'meta' => ['syntax' => ['zxx' => 'yaml']]],
			'codeReadonly' => ['value' => ['zxx' => $json], 'meta' => ['syntax' => ['zxx' => 'json']]],
		];
	}

	/** @return list<array<string, mixed>> */
	private function linkFields(Controls $controls): array
	{
		$control = Control::link()->resolve($controls)->array();
		$type = Link::class;

		return [
			[
				'name' => 'linkEmpty',
				'label' => 'Link — empty',
				'type' => $type,
				'control' => $control,
				'required' => true,
			],
			['name' => 'linkFile', 'label' => 'Link — a file', 'type' => $type, 'control' => $control],
			[
				'name' => 'linkTranslated',
				'label' => 'Link — translated',
				'type' => $type,
				'control' => $control,
				'translate' => true,
				'description' => 'The German link is empty and shows the English one it falls back to.',
			],
			[
				'name' => 'linkReadonly',
				'label' => 'Link — read-only',
				'type' => $type,
				'control' => $control,
				'immutable' => true,
			],
		];
	}

	/** @return array<string, array<string, mixed>> */
	private function linkContent(): array
	{
		return [
			'linkEmpty' => ['value' => ['zxx' => null]],
			'linkFile' => ['value' => ['zxx' => ['asset' => 'sg-brochure', 'target' => '_blank']]],
			'linkTranslated' => ['value' => ['en' => ['href' => 'https://example.com/en/'], 'de' => null]],
			'linkReadonly' => ['value' => ['zxx' => ['href' => 'https://example.com/opening-hours']]],
		];
	}

	/**
	 * Everything `node/inspector` needs, in the shape the editor passes it:
	 * toggles, route paths per locale, the handle and the fact rows of an
	 * existing node.
	 *
	 * @return array<string, mixed>
	 */
	private function inspector(): array
	{
		return [
			'node' => [
				'uid' => 'node-4f21c8',
				'handle' => 'sudhaus',
				'published' => true,
				'hidden' => false,
				'paths' => ['en' => '/en/brewery/brewhouse', 'de' => '/brauerei/sudhaus'],
				'type' => ['label' => 'Page'],
			],
			'locales' => [
				['id' => 'en', 'title' => 'English', 'fallback' => null],
				['id' => 'de', 'title' => 'Deutsch', 'fallback' => 'en'],
				['id' => 'it', 'title' => 'Italiano', 'fallback' => 'en'],
			],
			'defaultLocale' => 'en',
			'routable' => true,
			'renderable' => true,
			'pathsUrl' => null,
			'generatedPaths' => [],
			'meta' => ['created' => 'Aug 11, 2026', 'editor' => 'M. Keller'],
			'collapsed' => false,
		];
	}

	/**
	 * A node's marks in the states the looks of a status column must tell
	 * apart: online alone, offline, unsaved edits without a draft, a draft
	 * with unsaved edits, and a conflict.
	 *
	 * @return list<list<array{key: string, state: string, name: string, text: string}>>
	 */
	private function stageSamples(): array
	{
		$dates = NodeStatus::dates($this->formatLocale(), $this->timezone());
		// Revision 1 is the main version, 2 and 3 are drafts saved at these times.
		$saved = [2 => '2026-08-11 22:30:00+00', 3 => '2026-08-11 22:40:00+00'];
		$sample = static fn(bool $published, ?int $draft, ?int $base): array => NodeStatus::of(
			drafts: true,
			publication: true,
			published: $published,
			edited: '2026-08-11 22:25:00+00',
			editor: 'Ada',
			draft: $draft === null ? null : ['changed' => $saved[$draft], 'editorName' => 'Ada', 'revision' => $draft],
			autosave: $base === null ? null : ['changed' => '2026-08-11 22:45:00+00', 'base' => $base],
			revision: 1,
		)->stages($dates);

		return [
			$sample(true, null, null),
			$sample(false, null, null),
			$sample(true, null, 1),
			$sample(true, 2, 2),
			$sample(true, 3, 2),
		];
	}

	/**
	 * Listing rows in the shape `collection/row` expects, covering the states a
	 * real collection rarely shows all at once: tree depth, a collapsed branch,
	 * the last child of a branch, each status, and a manually ordered group
	 * whose last row was just moved.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function rows(): array
	{
		$dates = NodeStatus::dates($this->formatLocale(), $this->timezone());
		// Lists show the user's unsaved edits as a badge holding their mark, not a slot.
		$dots = static function (bool $published, ?string $draft) use ($dates): array {
			$stages = NodeStatus::of(
				drafts: true,
				publication: true,
				published: $published,
				edited: '2026-08-11 22:25:00+00',
				editor: 'Ada',
				draft: $draft === null ? null : ['changed' => $draft, 'editorName' => 'Ada', 'revision' => 2],
				autosave: null,
				revision: 1,
			)->stages($dates);
			$stages = NodeStatus::chain(array_values(array_filter(
				$stages,
				static fn(array $stage): bool => $stage['key'] !== 'mine',
			)));

			return ['stages' => $stages, 'sentence' => NodeStatus::sentence($stages)];
		};
		$row = static fn(array $overrides): array => array_merge([
			'uid' => 'styleguide',
			'depth' => 0,
			'last' => false,
			'guides' => [],
			'expanded' => false,
			'published' => true,
			'hasChildren' => false,
			'childrenUrl' => null,
			'focusedChildrenUrl' => null,
			'childCreateLinks' => [],
			'cells' => [],
			'group' => null,
			'moveUp' => false,
			'moveDown' => false,
			'moved' => false,
		], $overrides);

		$cells = static fn(
			string $title,
			array $dots,
			array $badges = [],
			Avatar $editor = new Avatar(1, 'Ada Lovelace', 'ada', 'ada@example.com'),
		): array => [
			[
				'class' => 'is-bold',
				'label' => 'Title',
				'value' => $title,
				'editUrl' => '#',
				'lead' => true,
				'status' => null,
			],
			[
				'class' => 'cms-list-col-status',
				'label' => 'Status',
				'value' => '',
				'editUrl' => null,
				'lead' => false,
				'status' => [...$dots, 'look' => 'icons', 'fixed' => false, 'badges' => $badges],
			],
			['class' => '', 'label' => 'Type', 'value' => 'Page', 'editUrl' => null, 'lead' => false, 'status' => null],
			[
				'class' => '',
				'label' => 'Modified',
				'value' => 'Aug 11, 2026, 10:25 PM',
				'editUrl' => null,
				'lead' => false,
				'status' => null,
			],
			[
				'class' => '',
				'label' => 'Editor',
				'value' => $editor->label,
				'editUrl' => null,
				'lead' => false,
				'avatar' => $editor->array(),
				'avatarOnly' => false,
				'marks' => null,
				'status' => null,
			],
		];

		return [
			$row([
				'expanded' => true,
				'hasChildren' => true,
				'childrenUrl' => '#',
				'focusedChildrenUrl' => '#',
				'childCreateLinks' => [['url' => '#', 'name' => 'Page']],
				'cells' => $cells('Brauerei', $dots(true, null)),
			]),
			$row([
				'depth' => 1,
				'childrenUrl' => '#',
				'published' => false,
				'cells' => $cells(
					'Sudhaus',
					$dots(false, null),
					editor: new Avatar(2, null, 'm.keller', 'keller@example.com'),
				),
				'group' => 'brauerei',
				'moveDown' => true,
			]),
			$row([
				'depth' => 2,
				'last' => true,
				'guides' => [1],
				'published' => true,
				'cells' => $cells(
					'A title long enough that it has to be cut off somewhere',
					$dots(true, '2026-08-11 22:25:00+00'),
					[['kind' => 'hidden', 'label' => 'Hidden']],
					new Avatar(3, 'Grace Hopper', 'grace', 'grace@example.com'),
				),
			]),
			$row([
				'depth' => 1,
				'last' => true,
				'cells' => $cells(
					'Presse',
					$dots(true, '2026-08-11 22:25:00+00'),
					[['kind' => 'unsaved', 'label' => 'Not saved'], ['kind' => 'locked', 'label' => 'Locked']],
				),
				'group' => 'brauerei',
				'moveUp' => true,
				'moved' => true,
			]),
		];
	}

	/**
	 * @return array<string, array{value: array<string, mixed>}>
	 */
	private function content(): array
	{
		return [
			'title' => ['value' => ['zxx' => 'Sudhaus wird modernisiert']],
			'teaser' => ['value' => [
				'en' => 'The brewhouse gets a new mash tun.',
				'de' => 'Das Sudhaus bekommt eine neue Maischepfanne.',
			]],
			'category' => ['value' => ['zxx' => 'news']],
			'weight' => ['value' => ['zxx' => 20]],
			'featured' => ['value' => ['zxx' => true]],
			'accent' => ['value' => ['zxx' => '#e54231']],
			'background' => ['value' => ['zxx' => '']],
			'locked' => ['value' => ['zxx' => 'node-4f21c8']],
			'invalid' => ['value' => ['zxx' => '']],
			'overflow' => ['value' => ['zxx' => '']],
		];
	}
}
