<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Block;
use Cosray\Field;
use Cosray\Node\Diff;
use Cosray\Node\Diff\Item;
use Cosray\Node\Diff\Items;
use Cosray\Node\Diff\Row;
use Cosray\Node\Diff\Rows;
use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Node\History\Change;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeDiffRowsTest extends TestCase
{
	public function testItemsAreMatchedByUid(): void
	{
		$items = self::items(
			Field\Image::class,
			[['uid' => 'a'], ['uid' => 'b', 'meta' => ['alt' => ['de' => 'Alt', 'en' => 'Old']]], ['uid' => 'c']],
			[['uid' => 'b', 'meta' => ['alt' => ['de' => 'Alt', 'en' => 'New']]], ['uid' => 'd'], ['uid' => 'a']],
		);

		$this->assertTrue($items->reordered);
		$this->assertEquals(
			[
				new Item('b', Item::CHANGED, false, ['alt' => ['en' => new Values('Old', 'New')]]),
				new Item('c', Item::REMOVED, false, []),
				new Item('d', Item::ADDED, false, []),
				new Item('a', Item::UNCHANGED, true, []),
			],
			$items->items,
		);
	}

	public function testPerUseValuesNotKeptByLocaleAreNeutral(): void
	{
		$items = self::items(
			Field\Image::class,
			[['uid' => 'a', 'meta' => ['attribution' => 'Own', 'caption' => 'Plain']]],
			[['uid' => 'a', 'meta' => ['attribution' => 'Agency', 'caption' => ['en' => 'Plain']]]],
		);

		$this->assertFalse($items->reordered);
		$this->assertEquals(
			[
				'attribution' => ['zxx' => new Values('Own', 'Agency')],
				'caption' => ['zxx' => new Values('Plain', ['en' => 'Plain'])],
			],
			$items->items[0]->meta,
		);
	}

	public function testAReferenceListedTwiceIsMatchedInOrder(): void
	{
		$items = self::items(Field\Reference::class, [['uid' => 'x'], ['uid' => 'x']], [['uid' => 'x']]);

		$this->assertEquals(
			[new Item('x', Item::UNCHANGED, false, []), new Item('x', Item::REMOVED, false, [])],
			$items->items,
		);
	}

	public function testRowsTellMovedFromRelaidFromChanged(): void
	{
		$rows = self::rows(
			[
				self::row('one', 'First'),
				self::row('two', 'Second', ['col' => 7, 'row' => 1, 'colspan' => 6, 'rowspan' => 1]),
				self::row('three', 'Third'),
				self::row('gone', 'Gone'),
			],
			[
				self::row('two', 'Second', ['col' => 1, 'row' => 1, 'colspan' => 12, 'rowspan' => 1]),
				self::row('three', 'Third changed'),
				self::row('one', 'First'),
				self::row('new', 'New'),
			],
		)->rows;

		$this->assertSame(
			[
				['two', Row::UNCHANGED, false, true],
				['three', Row::CHANGED, false, false],
				['gone', Row::REMOVED, false, false],
				['one', Row::UNCHANGED, true, false],
				['new', Row::ADDED, false, false],
			],
			array_map(static fn(Row $row): array => [$row->uid, $row->kind, $row->moved, $row->layout !== null], $rows),
		);
		$this->assertEquals(
			new Values(
				['col' => 7, 'row' => 1, 'colspan' => 6, 'rowspan' => 1],
				['col' => 1, 'row' => 1, 'colspan' => 12, 'rowspan' => 1],
			),
			$rows[0]->layout,
		);
		$this->assertSame(Block\Heading::class, $rows[1]->type);
		$this->assertEquals(
			['text' => new Change('text', Change::CHANGED, Field\Textarea::class, [
				'zxx' => new Words('Third', 'Third changed', [
					new Segment(Segment::EQUAL, 'Third'),
					new Segment(Segment::ADDED, ' changed'),
				]),
			])],
			$rows[1]->fields,
		);
		$this->assertSame(
			['text' => Change::REMOVED],
			array_map(static fn(Change $change): string => $change->kind, $rows[2]->fields),
		);
		$this->assertSame(
			['text' => Change::ADDED],
			array_map(static fn(Change $change): string => $change->kind, $rows[4]->fields),
		);
		$this->assertSame([], $rows[0]->fields);
	}

	public function testARowsTypeAndOwnValuesAreReported(): void
	{
		$before = self::row('one', 'Same');
		$after = ['type' => Block\Iframe::class, 'meta' => ['class' => ['zxx' => 'wide']]] + self::row('one', 'Same');
		$row = self::rows([$before], [$after])->rows[0];

		$this->assertSame(Row::CHANGED, $row->kind);
		$this->assertSame(Block\Iframe::class, $row->type);
		$this->assertEquals(new Values(Block\Heading::class, Block\Iframe::class), $row->retyped);
		$this->assertEquals(['class' => ['zxx' => new Values(null, 'wide')]], $row->meta);
		$this->assertSame([], $row->fields);
	}

	public function testEntriesCompareTheirFieldsAsContent(): void
	{
		$entry = static fn(string $title): array => [
			'uid' => 'entry1',
			'type' => 'App\Entry\Person',
			'fields' => ['name' => ['type' => Field\Text::class, 'value' => ['en' => $title]]],
		];
		$changes = new Diff()->content(
			['people' => ['type' => Field\Entries::class, 'value' => ['zxx' => [$entry('Ada')]]]],
			['people' => ['type' => Field\Entries::class, 'value' => ['zxx' => [$entry('Grace')]]]],
		);
		$rows = $changes['people']->locales['zxx'];

		$this->assertInstanceOf(Rows::class, $rows);
		$this->assertSame('App\Entry\Person', $rows->rows[0]->type);
		$this->assertNull($rows->rows[0]->layout);
		$this->assertEquals(
			['en' => new Words('Ada', 'Grace', [
				new Segment(Segment::REMOVED, 'Ada'),
				new Segment(Segment::ADDED, 'Grace'),
			])],
			$rows->rows[0]->fields['name']->locales,
		);
	}

	public function testAnUnknownClassComparesByTheShapeOfItsValue(): void
	{
		$changes = new Diff()->content(
			[
				'picked' => ['type' => 'App\Field\Gone', 'value' => ['zxx' => [['uid' => 'a']]]],
				'grid' => ['type' => 'App\Field\Gone', 'value' => ['zxx' => [self::row('one', 'Old')]]],
			],
			[
				'picked' => ['type' => 'App\Field\Gone', 'value' => ['zxx' => [['uid' => 'b']]]],
				'grid' => ['type' => 'App\Field\Gone', 'value' => ['zxx' => [self::row('one', 'New')]]],
			],
		);

		$this->assertInstanceOf(Items::class, $changes['picked']->locales['zxx']);
		$this->assertInstanceOf(Rows::class, $changes['grid']->locales['zxx']);
	}

	public function testRowsWithoutUidsShowAsStored(): void
	{
		$changes = new Diff()->content(
			['grid' => ['type' => Field\Blocks::class, 'value' => ['en' => [['type' => 'x']]]]],
			['grid' => ['type' => Field\Blocks::class, 'value' => ['en' => [['type' => 'y']]]]],
		);

		$this->assertEquals(['en' => new Values([['type' => 'x']], [['type' => 'y']])], $changes['grid']->locales);
	}

	/**
	 * @param list<array<string, mixed>> $before
	 * @param list<array<string, mixed>> $after
	 */
	private static function items(string $type, array $before, array $after): Items
	{
		$items =
			new Diff()->content(
				['media' => ['type' => $type, 'value' => ['zxx' => $before]]],
				['media' => ['type' => $type, 'value' => ['zxx' => $after]]],
			)['media']->locales['zxx'] ?? null;
		self::assertInstanceOf(Items::class, $items);

		return $items;
	}

	/**
	 * @param list<array<string, mixed>> $before
	 * @param list<array<string, mixed>> $after
	 */
	private static function rows(array $before, array $after): Rows
	{
		$rows =
			new Diff()->content(
				['blocks' => ['type' => Field\Blocks::class, 'value' => ['en' => $before]]],
				['blocks' => ['type' => Field\Blocks::class, 'value' => ['en' => $after]]],
			)['blocks']->locales['en'] ?? null;
		self::assertInstanceOf(Rows::class, $rows);

		return $rows;
	}

	/**
	 * @param array<string, int> $layout
	 * @return array<string, mixed>
	 */
	private static function row(string $uid, string $text, array $layout = ['colspan' => 12, 'rowspan' => 1]): array
	{
		return [
			'uid' => $uid,
			'type' => Block\Heading::class,
			'layout' => $layout,
			'fields' => ['text' => ['type' => Field\Textarea::class, 'value' => ['zxx' => $text]]],
		];
	}
}
