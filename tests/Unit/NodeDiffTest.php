<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Field;
use Cosray\Node\Diff;
use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Node\History;
use Cosray\Node\History\Change;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeDiffTest extends TestCase
{
	public function testOnlyTheLocalesThatDifferAreListed(): void
	{
		$changes = self::content(
			['title' => self::field(Field\Text::class, ['de' => 'Hallo Welt', 'en' => 'Hello world'])],
			['title' => self::field(Field\Text::class, ['de' => 'Hallo Welt', 'en' => 'Hello there world'])],
		);

		$this->assertSame(['title'], array_keys($changes));
		$this->assertSame(Change::CHANGED, $changes['title']->kind);
		$this->assertSame(Field\Text::class, $changes['title']->type);
		$this->assertSame(['en'], array_keys($changes['title']->locales));
		$this->assertEquals(
			new Words('Hello world', 'Hello there world', [
				new Segment(Segment::EQUAL, 'Hello '),
				new Segment(Segment::ADDED, 'there '),
				new Segment(Segment::EQUAL, 'world'),
			]),
			$changes['title']->locales['en'],
		);
	}

	public function testAnEmptyValueIsNoValue(): void
	{
		$this->assertSame([], self::content(
			['title' => self::field(Field\Text::class, ['en' => ''])],
			['title' => self::field(Field\Text::class, ['en' => null])],
		));
		$this->assertSame([], self::content(
			['title' => self::field(Field\Text::class, ['en' => null])],
			[],
		));

		$changes = self::content([], ['intro' => self::field(Field\Textarea::class, ['en' => 'New'])]);

		$this->assertSame(Change::ADDED, $changes['intro']->kind);
		$this->assertEquals(
			new Words(null, 'New', [new Segment(Segment::ADDED, 'New')]),
			$changes['intro']->locales['en'],
		);
	}

	public function testShortValuesComeBeforeAndAfter(): void
	{
		$changes = self::content(
			[
				'count' => self::field(Field\Number::class, ['zxx' => 3]),
				'size' => self::field(Field\Option::class, ['zxx' => 'small']),
				'done' => self::field(Field\Checkbox::class, ['zxx' => true]),
				'kept' => self::field(Field\Decimal::class, ['zxx' => 1041]),
			],
			[
				'count' => self::field(Field\Number::class, ['zxx' => 4]),
				'size' => self::field(Field\Option::class, ['zxx' => 'large']),
				'done' => self::field(Field\Checkbox::class, ['zxx' => false]),
				'kept' => self::field(Field\Decimal::class, ['zxx' => '1041']),
			],
		);

		$this->assertEquals(['zxx' => new Values(3, 4)], $changes['count']->locales);
		$this->assertEquals(['zxx' => new Values('small', 'large')], $changes['size']->locales);
		$this->assertEquals(['zxx' => new Values(true, false)], $changes['done']->locales);
		$this->assertArrayNotHasKey('kept', $changes, 'a number and its text are the same');
	}

	public function testAFieldsOwnValuesDifferByNameAndLocale(): void
	{
		$changes = self::content(
			[
				'at' => [
					'type' => Field\DateTime::class,
					'value' => ['zxx' => '2026-07-30T17:00:00Z'],
					'meta' => ['timezone' => ['zxx' => 'Europe/Berlin'], 'note' => 'kept'],
				],
			],
			[
				'at' => [
					'type' => Field\DateTime::class,
					'value' => ['zxx' => '2026-07-30T17:00:00Z'],
					'meta' => ['timezone' => ['zxx' => 'UTC'], 'note' => 'changed'],
				],
			],
		);

		$this->assertSame([], $changes['at']->locales);
		$this->assertEquals(
			[
				'timezone' => ['zxx' => new Values('Europe/Berlin', 'UTC')],
				'note' => ['zxx' => new Values('kept', 'changed')],
			],
			$changes['at']->meta,
		);
	}

	public function testHandleAndPathsCompareWhereBothStatesKeepThem(): void
	{
		$changes = new Diff()->states(
			['content' => [], 'settings' => ['handle' => null, 'paths' => ['de' => '/ueber', 'en' => '/about']]],
			['content' => [], 'settings' => ['handle' => 'about', 'paths' => ['de' => '/ueber', 'en' => '/about-us']]],
		);

		$this->assertEquals(
			[
				History::HANDLE => new Change(History::HANDLE, Change::ADDED, locales: ['zxx' => new Values(
					null,
					'about',
				)]),
				History::PATHS => new Change(History::PATHS, Change::CHANGED, locales: [
					'en' => new Values('/about', '/about-us'),
				]),
			],
			$changes,
		);
		$this->assertSame([], new Diff()->states(
			['content' => [], 'settings' => []],
			['content' => [], 'settings' => ['handle' => 'about', 'paths' => ['en' => '/about']]],
		));
	}

	public function testWithoutDetailAChangeNamesItsFieldAndKind(): void
	{
		$this->assertEquals(
			[
				'title' => new Change('title', Change::CHANGED),
				History::HANDLE => new Change(History::HANDLE, Change::REMOVED),
			],
			new Diff()->states(
				[
					'content' => ['title' => self::field(Field\Text::class, ['en' => 'A'])],
					'settings' => ['handle' => 'a'],
				],
				[
					'content' => ['title' => self::field(Field\Text::class, ['en' => 'B'])],
					'settings' => ['handle' => null],
				],
				detail: false,
			),
		);
	}

	public function testAClassThatExtendsAKnownOneComparesAsIt(): void
	{
		$changes = self::content(
			['code' => self::field(Field\Code::class, ['zxx' => 'echo 1;'])],
			['code' => self::field(Field\Code::class, ['zxx' => 'echo 2;'])],
		);

		$this->assertInstanceOf(Words::class, $changes['code']->locales['zxx']);
	}

	public function testAnUnknownClassComparesByItsValues(): void
	{
		$changes = self::content(
			['owner' => self::field('App\Field\Gone', ['zxx' => 'user-a'])],
			['owner' => self::field('App\Field\Gone', ['zxx' => 'user-b'])],
		);

		$this->assertSame('App\Field\Gone', $changes['owner']->type);
		$this->assertEquals(['zxx' => new Values('user-a', 'user-b')], $changes['owner']->locales);
	}

	public function testMalformedDataShowsAsStored(): void
	{
		$changes = self::content(
			[
				'title' => 'a bare string',
				'text' => self::field(Field\Text::class, ['en' => ['not' => 'a text']]),
				'list' => [
					'type' => Field\Text::class,
					'value' => ['one', 'two'],
				],
			],
			[
				'title' => ['no' => 'value'],
				'text' => self::field(Field\Text::class, ['en' => 'a text']),
				'list' => [
					'type' => Field\Text::class,
					'value' => ['one'],
				],
			],
		);

		$this->assertEquals(['zxx' => new Values('a bare string', ['no' => 'value'])], $changes['title']->locales);
		$this->assertNull($changes['title']->type);
		$this->assertEquals(['en' => new Values(['not' => 'a text'], 'a text')], $changes['text']->locales);
		$this->assertEquals(['zxx' => new Values(['one', 'two'], ['one'])], $changes['list']->locales);
		$this->assertSame([], new Diff()->states(['content' => 'nothing'], []));
	}

	public function testATextTooLongToCompareIsReplacedWhole(): void
	{
		$before = implode(' ', array_map(static fn(int $i): string => "old{$i}", range(1, 400)));
		$after = implode(' ', array_map(static fn(int $i): string => "new{$i}", range(1, 400)));
		$words = self::content(
			['text' => self::field(Field\Textarea::class, ['en' => $before])],
			['text' => self::field(Field\Textarea::class, ['en' => $after])],
		)['text']->locales['en'];

		$this->assertInstanceOf(Words::class, $words);
		$this->assertTrue($words->whole);
		$this->assertEquals(
			[new Segment(Segment::REMOVED, $before), new Segment(Segment::ADDED, $after)],
			$words->segments,
		);
	}

	/**
	 * @param array<string, mixed> $before
	 * @param array<string, mixed> $after
	 * @return array<string, Change>
	 */
	private static function content(array $before, array $after): array
	{
		return new Diff()->content($before, $after);
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private static function field(string $type, array $value): array
	{
		return ['type' => $type, 'value' => $value];
	}
}
