<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Field;
use Cosray\Node\Diff;
use Cosray\Node\Diff\Document;
use Cosray\Node\Diff\Part;
use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeDiffRichtextTest extends TestCase
{
	public function testUnchangedBlocksSurroundAChangedOne(): void
	{
		$parts = self::parts(
			self::doc(self::p('One.'), self::p('The quick fox.'), self::p('Three.')),
			self::doc(self::p('One.'), self::p('The slow fox.'), self::p('Three.')),
		);

		$this->assertSame(
			[Part::UNCHANGED, Part::CHANGED, Part::UNCHANGED],
			array_map(static fn(Part $part): string => $part->kind, $parts),
		);
		$this->assertEquals(
			new Part(Part::CHANGED, 'paragraph', null, [], 'The quick fox.', 'The slow fox.', [
				new Segment(Segment::EQUAL, 'The '),
				new Segment(Segment::REMOVED, 'quick'),
				new Segment(Segment::ADDED, 'slow'),
				new Segment(Segment::EQUAL, ' fox.'),
			]),
			$parts[1],
		);
		$this->assertEquals([new Segment(Segment::EQUAL, 'One.')], $parts[0]->segments);
		$this->assertSame('One.', $parts[0]->before);
		$this->assertSame('One.', $parts[0]->after);
	}

	public function testTheSameWordsWithOtherMarksAreFormatted(): void
	{
		$parts = self::parts(
			self::doc(self::p('Read this.')),
			self::doc([
				'type' => 'paragraph',
				'content' => [
					['type' => 'text', 'text' => 'Read '],
					['type' => 'text', 'text' => 'this', 'marks' => [['type' => 'bold']]],
					['type' => 'text', 'text' => '.'],
				],
			]),
		);

		$this->assertCount(1, $parts);
		$this->assertSame(Part::FORMATTED, $parts[0]->kind);
		$this->assertEquals([new Segment(Segment::EQUAL, 'Read this.')], $parts[0]->segments);
	}

	public function testListsQuotesAndHeadingsNameTheirBlocks(): void
	{
		$parts = self::parts(
			self::doc(self::p('Intro')),
			self::doc(
				['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Title']]],
				self::p('Intro'),
				[
					'type' => 'bulletList',
					'content' => [
						['type' => 'listItem', 'content' => [self::p('First')]],
						['type' => 'listItem', 'content' => [self::p('Second')]],
					],
				],
				['type' => 'blockquote', 'content' => [self::p('Quoted')]],
				['type' => 'horizontalRule'],
				['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
			),
		);

		$this->assertSame(
			[
				[Part::ADDED, 'heading', 2, [], 'Title'],
				[Part::UNCHANGED, 'paragraph', null, [], 'Intro'],
				[Part::ADDED, 'paragraph', null, ['bulletList', 'listItem'], 'First'],
				[Part::ADDED, 'paragraph', null, ['bulletList', 'listItem'], 'Second'],
				[Part::ADDED, 'paragraph', null, ['blockquote'], 'Quoted'],
				[Part::ADDED, 'horizontalRule', null, [], ''],
				[Part::ADDED, 'codeBlock', null, [], 'echo 1;'],
			],
			array_map(
				static fn(Part $part): array => [$part->kind, $part->type, $part->level, $part->context, $part->after],
				$parts,
			),
		);
		$this->assertNull($parts[0]->before);
		$this->assertEquals([new Segment(Segment::ADDED, 'Title')], $parts[0]->segments);
	}

	public function testBlocksThatCorrespondArePairedAndTheRestAddedOrRemoved(): void
	{
		$parts = self::parts(
			self::doc(self::p('Alpha beta gamma'), self::p('Gone for good'), self::p('Delta')),
			self::doc(
				self::p('Alpha beta gamma delta'),
				self::p('Something new'),
				self::p('Brand new too'),
				self::p('Delta'),
			),
		);

		$this->assertSame(
			[
				[Part::CHANGED, 'Alpha beta gamma', 'Alpha beta gamma delta'],
				[Part::REMOVED, 'Gone for good', null],
				[Part::ADDED, null, 'Something new'],
				[Part::ADDED, null, 'Brand new too'],
				[Part::UNCHANGED, 'Delta', 'Delta'],
			],
			array_map(static fn(Part $part): array => [$part->kind, $part->before, $part->after], $parts),
		);
	}

	public function testPairsKeepTheirPlaceAmongAddedAndRemovedBlocks(): void
	{
		$parts = self::parts(
			self::doc(self::p('Gone away'), self::p('Alpha beta gamma'), ['type' => 'paragraph']),
			self::doc(
				self::p('Totally new'),
				self::p('Alpha beta gamma delta'),
				['type' => 'paragraph', 'attrs' => ['align' => 'center']],
				self::p('Other'),
			),
		);

		$this->assertSame(
			[
				[Part::REMOVED, 'Gone away', null],
				[Part::ADDED, null, 'Totally new'],
				[Part::CHANGED, 'Alpha beta gamma', 'Alpha beta gamma delta'],
				[Part::FORMATTED, '', ''],
				[Part::ADDED, null, 'Other'],
			],
			array_map(static fn(Part $part): array => [$part->kind, $part->before, $part->after], $parts),
		);
	}

	public function testAParagraphTooLongToCompareIsReplacedWhole(): void
	{
		$words = static fn(string $prefix): string => implode(' ', array_map(
			static fn(int $i): string => "{$prefix}{$i}",
			range(1, 400),
		));
		$parts = self::parts(self::doc(self::p($words('old'))), self::doc(self::p($words('new'))));

		$this->assertSame(Part::CHANGED, $parts[0]->kind);
		$this->assertTrue($parts[0]->whole);
		$this->assertSame(
			[Segment::REMOVED, Segment::ADDED],
			array_map(static fn(Segment $segment): string => $segment->kind, $parts[0]->segments),
		);
	}

	public function testHardBreaksAndImagesReadInTheirPlace(): void
	{
		$parts = self::parts(
			self::doc(self::p('Before')),
			self::doc([
				'type' => 'paragraph',
				'content' => [
					['type' => 'text', 'text' => 'Line'],
					['type' => 'hardBreak'],
					['type' => 'text', 'text' => 'Next '],
					['type' => 'image', 'attrs' => ['uid' => 'asset-a']],
				],
			]),
		);

		$this->assertSame("Line\nNext \u{FFFC}", $parts[0]->after);
		$this->assertEquals(
			[
				new Segment(Segment::REMOVED, 'Before'),
				new Segment(Segment::ADDED, "Line\nNext "),
				new Segment(Segment::ADDED, '', 'asset-a'),
			],
			$parts[0]->segments,
		);
	}

	public function testAnExchangedImageChangesItsParagraph(): void
	{
		$image = static fn(string $uid): array => ['type' => 'image', 'attrs' => ['uid' => $uid]];
		$parts = self::parts(
			self::doc(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'See '], $image('asset-a')]]),
			self::doc(['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'See '], $image('asset-b')]]),
		);

		$this->assertSame(Part::CHANGED, $parts[0]->kind);
		$this->assertSame("See \u{FFFC}", $parts[0]->after);
		$this->assertEquals(
			[
				new Segment(Segment::EQUAL, 'See '),
				new Segment(Segment::REMOVED, '', 'asset-a'),
				new Segment(Segment::ADDED, '', 'asset-b'),
			],
			$parts[0]->segments,
		);
	}

	public function testALocaleAddedAddsTheWholeDocument(): void
	{
		$changes = new Diff()->content(
			['body' => self::field(['de' => self::doc(self::p('Hallo'))])],
			['body' => self::field([
				'de' => self::doc(self::p('Hallo')),
				'en' => self::doc(self::p('Hello'), self::p('World')),
			])],
		);

		$this->assertSame(['en'], array_keys($changes['body']->locales));
		$document = $changes['body']->locales['en'];
		$this->assertInstanceOf(Document::class, $document);
		$this->assertSame(
			[Part::ADDED, Part::ADDED],
			array_map(static fn(Part $part): string => $part->kind, $document->parts),
		);
	}

	public function testLegacyHtmlComparesAsText(): void
	{
		$changes = new Diff()->content(
			['body' => ['type' => Field\RichText::class, 'value' => ['en' => '<p>Old</p>']]],
			['body' => ['type' => Field\RichText::class, 'value' => ['en' => '<p>New</p>']]],
		);

		$this->assertInstanceOf(Words::class, $changes['body']->locales['en']);
	}

	public function testUnknownAndMalformedNodesDoNotFail(): void
	{
		$parts = self::parts(
			['type' => 'doc', 'content' => 'not a list'],
			[
				'type' => 'doc',
				'content' => [
					[
						'type' => 'figure',
						'content' => [['type' => 'caption', 'content' => [['type' => 'text', 'text' => 'Nested']]]],
					],
					'stray',
					['content' => [['type' => 'text', 'text' => 7]]],
				],
			],
		);

		$this->assertSame(
			[[Part::ADDED, 'figure', 'Nested'], [Part::ADDED, '', '']],
			array_map(static fn(Part $part): array => [$part->kind, $part->type, $part->after], $parts),
		);

		$changes = new Diff()->content(
			['body' => self::field(['en' => self::doc(self::p('A'))])],
			['body' => self::field(['en' => 42])],
		);

		$this->assertEquals(['en' => new Values(self::doc(self::p('A')), 42)], $changes['body']->locales);
	}

	/**
	 * @param array<mixed> $before
	 * @param array<mixed> $after
	 * @return list<Part>
	 */
	private static function parts(array $before, array $after): array
	{
		$document =
			new Diff()->content(
				['body' => self::field(['en' => $before])],
				['body' => self::field(['en' => $after])],
			)['body']->locales['en'] ?? null;
		self::assertInstanceOf(Document::class, $document);

		return $document->parts;
	}

	/**
	 * @param array<string, mixed> $value
	 * @return array<string, mixed>
	 */
	private static function field(array $value): array
	{
		return ['type' => Field\RichText::class, 'format' => 'cosray-richtext', 'version' => 1, 'value' => $value];
	}

	/** @return array<string, mixed> */
	private static function doc(array ...$blocks): array
	{
		return ['type' => 'doc', 'content' => $blocks];
	}

	/** @return array<string, mixed> */
	private static function p(string $text): array
	{
		return ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
	}
}
