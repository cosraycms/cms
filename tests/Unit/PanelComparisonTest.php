<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Celema\Verba\Translator;
use Celema\Verba\Verba;
use Cosray\Field;
use Cosray\Node\Diff;
use Cosray\Panel\Comparison;
use Cosray\Tests\Fixtures\Field\TestGrade;
use Cosray\Tests\TestCase;

/**
 * The history dialog's comparison worded as the editor shows its fields,
 * from what the engine compares.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelComparisonTest extends TestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		Verba::activate(new Translator('en', ['cosray' => self::root() . '/lang']));
	}

	public function testValuesReadAsTheEditorWordsThem(): void
	{
		$fields = $this->compare(
			[
				'done' => $this->field(Field\Checkbox::class, false),
				'state' => $this->field(Field\Checkbox::class, false),
				'size' => $this->field(Field\Option::class, 'small'),
				'tint' => $this->field(Field\Color::class, '#ff0000'),
				'day' => $this->field(Field\Date::class, '2026-06-14'),
				'start' => $this->field(Field\DateTime::class, '2026-06-14T18:00:00+02:00'),
				'link' => $this->field(Field\Link::class, ['href' => 'https://example.com']),
				'page' => $this->field(Field\Link::class, ['node' => 'page-one']),
				'map' => $this->field(Field\Number::class, ['a' => [1]]),
			],
			[
				'done' => $this->field(Field\Checkbox::class, true),
				'state' => $this->field(Field\Checkbox::class, true),
				'size' => $this->field(Field\Option::class, 'large'),
				'tint' => $this->field(Field\Color::class, '#00ff00'),
				'day' => $this->field(Field\Date::class, '2026-06-21'),
				'start' => $this->field(Field\DateTime::class, '2026-06-21T18:00:00+02:00'),
				'link' => $this->field(Field\Link::class, ['asset' => 'file-one']),
				'page' => $this->field(Field\Link::class, ['node' => 'page-gone']),
				'map' => $this->field(Field\Number::class, null),
			],
			props: [
				'state' => ['control' => ['props' => ['labels' => ['true' => 'Open', 'false' => 'Closed']]]],
				'size' => [
					'options' => [['value' => 'small', 'label' => 'Small'], ['value' => 'large', 'label' => 'Large']],
				],
				'tint' => ['options' => [['value' => '#00ff00', 'label' => 'Green']]],
			],
		);
		$pairs = array_combine(
			array_column($fields, 'label'),
			array_map(static fn(array $field): array => $field['locales'][0]['detail'], $fields),
		);

		$this->assertSame(['No', 'Yes'], $this->texts($pairs['done']));
		$this->assertSame(['Closed', 'Open'], $this->texts($pairs['state']));
		$this->assertSame(['Small', 'Large'], $this->texts($pairs['size']));
		$this->assertSame(['#ff0000', 'Green'], $this->texts($pairs['tint']));
		$this->assertSame('#00ff00', $pairs['tint']['after']['color']);
		$this->assertSame(['day 2026-06-14', 'day 2026-06-21'], $this->texts($pairs['day']));
		$this->assertSame(
			['at 2026-06-14T18:00:00+02:00', 'at 2026-06-21T18:00:00+02:00'],
			$this->texts($pairs['start']),
		);
		$this->assertSame(['https://example.com', 'One file.pdf'], $this->texts($pairs['link']));
		$this->assertSame(['Page one', 'page-gone'], $this->texts($pairs['page']));
		$this->assertSame('{"a":[1]}', $pairs['map']['before']['text']);
		$this->assertTrue($pairs['map']['before']['code']);
		$this->assertNull($pairs['map']['after'], 'an empty side');
	}

	public function testRichTextIsReadByParagraphWithWhatEachPartIs(): void
	{
		$doc = static fn(array $content): array => [
			'type' => Field\RichText::class,
			'format' => 'cosray-richtext',
			'version' => 1,
			'value' => ['zxx' => ['type' => 'doc', 'content' => $content]],
		];
		$paragraph = static fn(string $text): array => [
			'type' => 'paragraph',
			'content' => [['type' => 'text', 'text' => $text]],
		];
		$item = static fn(string $text): array => ['type' => 'listItem', 'content' => [$paragraph($text)]];

		[$body] = $this->compare(
			['body' => $doc([
				$paragraph('One.'),
				$paragraph('Two.'),
				['type' => 'orderedList', 'content' => [$item('First'), $item('Second')]],
				['type' => 'blockquote', 'content' => [$paragraph('Said once.')]],
			])],
			['body' => $doc([
				$paragraph('One.'),
				$paragraph('Two.'),
				['type' => 'orderedList', 'content' => [$item('First'), $item('Second'), $item('Third')]],
				['type' => 'blockquote', 'content' => [$paragraph('Said twice.')]],
				['type' => 'horizontalRule'],
				['type' => 'paragraph', 'content' => [['type' => 'image', 'attrs' => ['uid' => 'picture']]]],
			])],
		);
		$blocks = $body['locales'][0]['detail']['blocks'];

		$this->assertSame(['run' => 4], $blocks[0], 'two paragraphs and two list items unchanged');
		$this->assertSame(['ordered', 3], [$blocks[1]['list'], $blocks[1]['number']]);
		$this->assertTrue($blocks[2]['quote']);
		$this->assertSame('horizontalRule', $blocks[3]['type']);
		$this->assertSame('/thumb/picture.jpg', array_column($blocks[4]['segments'], 'thumb')[0]);
	}

	public function testItemsAndRowsNameWhatTheyHold(): void
	{
		$rows = static fn(array $rows): array => ['type' => Field\Blocks::class, 'value' => ['zxx' => $rows]];
		$row = static fn(string $uid, string $type, string $text, int $at): array => [
			'uid' => $uid,
			'type' => $type,
			'fields' => ['text' => ['type' => Field\Text::class, 'value' => ['zxx' => $text]]],
			'layout' => ['col' => 1, 'row' => $at, 'colspan' => 1, 'rowspan' => 1],
		];

		$fields = $this->compare(
			[
				'gallery' => [
					'type' => Field\Image::class,
					'value' => [
						'zxx' => [
							['uid' => 'picture', 'meta' => ['alt' => ['en' => 'Old']]],
							['uid' => 'other'],
						],
					],
				],
				'rows' => $rows([
					$row('kept', 'App\\Quote', 'Kept', 1),
					$row('moved', 'App\\Quote', 'Moved', 2),
					$row('typed', 'App\\Quote', 'Typed', 3),
				]),
			],
			[
				'gallery' => [
					'type' => Field\Image::class,
					'value' => [
						'zxx' => [
							['uid' => 'other'],
							['uid' => 'picture', 'meta' => ['alt' => ['en' => 'New']]],
							['uid' => 'gone'],
						],
					],
				],
				'rows' => $rows([
					$row('kept', 'App\\Quote', 'Kept', 1),
					$row('typed', 'App\\Note', 'Typed', 2),
					$row('moved', 'App\\Quote', 'Moved', 3),
				]),
			],
			props: [
				'rows' => [
					'control' => [
						'props' => [
							'blockTypes' => [
								[
									'type' => 'App\\Quote',
									'label' => 'Quote',
									'fields' => [['name' => 'text', 'label' => 'Words']],
								],
							],
						],
					],
				],
			],
			locales: ['en' => 'English', 'de' => 'German'],
		);
		[$gallery, $blocks] = array_map(static fn(array $field): array => $field['locales'][0]['detail'], $fields);

		$this->assertTrue($gallery['reordered']);
		$this->assertSame(['changed', 'added'], array_column($gallery['items'], 'kind'));
		$this->assertSame('A picture.jpg', $gallery['items'][0]['name']);
		$this->assertSame('Alternative text (English)', $gallery['items'][0]['meta'][0]['label']);
		$this->assertTrue($gallery['items'][1]['gone']);
		$this->assertSame(1, $blocks['unchanged']);
		$this->assertSame(
			['Note', 'Quote'],
			array_column($blocks['rows'], 'label'),
			'a type no longer allowed by its name',
		);
		$this->assertSame(['Quote', 'Note'], [
			$blocks['rows'][0]['retyped']['before']['text'],
			$blocks['rows'][0]['retyped']['after']['text'],
		]);
		$this->assertTrue($blocks['rows'][1]['moved']);
		$this->assertTrue($blocks['rows'][1]['layout']);
	}

	public function testFieldsComeInTheFormsOrderAndASitesClassByItsOutput(): void
	{
		$before = [
			'content' => [
				'gone' => ['type' => Field\Text::class, 'value' => ['zxx' => 'Old']],
				'grade' => ['type' => TestGrade::class, 'value' => ['zxx' => 2]],
				'title' => ['type' => Field\Text::class, 'value' => ['en' => 'Old', 'de' => 'Alt']],
			],
			'settings' => ['handle' => 'old', 'paths' => ['en' => '/old']],
		];
		$after = [
			'content' => [
				'grade' => ['type' => TestGrade::class, 'value' => ['zxx' => 3]],
				'title' => ['type' => Field\Text::class, 'value' => ['en' => 'New', 'de' => 'Neu']],
			],
			'settings' => ['handle' => 'new', 'paths' => ['en' => '/new']],
		];

		$fields = $this->comparison(
			[['name' => 'title', 'label' => 'Title'], ['name' => 'grade', 'label' => 'Grade']],
			['en' => 'English', 'de' => 'German'],
			static fn(string $field): ?array => $field === 'grade' ? ['Grade 2', 'Grade 3'] : null,
		)->fields(new Diff()->states($before, $after));

		$this->assertSame(['Title', 'Grade', 'gone', 'Handle', 'URL paths'], array_column($fields, 'label'));
		$this->assertSame(['English', 'German'], array_column($fields[0]['locales'], 'name'));
		$this->assertSame(['Grade 2', 'Grade 3'], $this->texts($fields[1]['locales'][0]['detail']));
		$this->assertNull($fields[3]['locales'][0]['name'], 'a neutral value names no locale');
	}

	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @param array<string, array<string, mixed>> $props
	 * @param array<string, string> $locales
	 * @return list<array<string, mixed>>
	 */
	private function compare(
		array $before,
		array $after,
		array $props = [],
		array $locales = ['en' => 'English'],
	): array {
		$fields = array_map(
			static fn(string $name): array => ['name' => $name, 'label' => $name, ...($props[$name] ?? [])],
			array_keys($after + $before),
		);

		return $this->comparison($fields, $locales)->fields(
			new Diff()->states(['content' => $before], ['content' => $after]),
		);
	}

	/**
	 * @param list<array<string, mixed>> $fields
	 * @param array<string, string> $locales
	 */
	private function comparison(array $fields, array $locales, ?\Closure $output = null): Comparison
	{
		return new Comparison(
			$fields,
			$locales,
			static fn(string $value): string => "day {$value}",
			static fn(string $value): string => "at {$value}",
			static fn(string $uid): ?array => match ($uid) {
				'picture' => ['name' => 'A picture.jpg', 'thumb' => "/thumb/{$uid}.jpg"],
				'other' => ['name' => 'Other.jpg', 'thumb' => null],
				'file-one' => ['name' => 'One file.pdf', 'thumb' => null],
				default => null,
			},
			static fn(string $uid): ?string => $uid === 'page-one' ? 'Page one' : null,
			$output,
		);
	}

	/** @return array<string, mixed> */
	private function field(string $type, mixed $value): array
	{
		return ['type' => $type, 'value' => ['zxx' => $value]];
	}

	/**
	 * @param array<string, mixed> $detail
	 * @return list<?string>
	 */
	private function texts(array $detail): array
	{
		return [$detail['before']['text'] ?? null, $detail['after']['text'] ?? null];
	}
}
