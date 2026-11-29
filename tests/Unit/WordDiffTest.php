<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\WordDiff;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class WordDiffTest extends TestCase
{
	public function testTokensJoinToTheTextAgain(): void
	{
		$text = "Grüße, Zoë!  Das kostet 12,50 € –\tnicht \u{4E16}\u{754C}.";
		$tokens = WordDiff::tokens($text);

		$this->assertSame($text, implode('', $tokens));
		$this->assertSame(['Grüße', ',', ' ', 'Zoë', '!', '  ', 'Das'], array_slice($tokens, 0, 7));
		$this->assertContains("\u{4E16}\u{754C}", $tokens);
		$this->assertSame([], WordDiff::tokens(''));
	}

	public function testTextThatIsNotUtf8StaysOneToken(): void
	{
		$this->assertSame(["caf\xE9 au lait"], WordDiff::tokens("caf\xE9 au lait"));
	}

	public function testAChangedWordIsRemovedThenAdded(): void
	{
		$this->assertEquals(
			[
				new Segment(Segment::EQUAL, 'The '),
				new Segment(Segment::REMOVED, 'quick'),
				new Segment(Segment::ADDED, 'slow'),
				new Segment(Segment::EQUAL, ' brown fox.'),
			],
			WordDiff::texts('The quick brown fox.', 'The slow brown fox.'),
		);
	}

	public function testALoneSpaceBetweenTwoChangesGoesIntoBoth(): void
	{
		$this->assertEquals(
			[
				new Segment(Segment::REMOVED, 'quick brown'),
				new Segment(Segment::ADDED, 'lazy red'),
				new Segment(Segment::EQUAL, ' fox'),
			],
			WordDiff::texts('quick brown fox', 'lazy red fox'),
		);
	}

	public function testWordsAddedAndRemovedKeepTheirPlaceInTheText(): void
	{
		$segments = WordDiff::texts('One two three four.', 'One three four five.');

		$this->assertEquals(
			[
				new Segment(Segment::EQUAL, 'One '),
				new Segment(Segment::REMOVED, 'two '),
				new Segment(Segment::EQUAL, 'three four'),
				new Segment(Segment::ADDED, ' five'),
				new Segment(Segment::EQUAL, '.'),
			],
			$segments,
		);
		$this->assertSame('One two three four.', self::read($segments, Segment::ADDED));
		$this->assertSame('One three four five.', self::read($segments, Segment::REMOVED));
	}

	public function testEqualAndEmptyTexts(): void
	{
		$this->assertEquals([new Segment(Segment::EQUAL, 'Same')], WordDiff::texts('Same', 'Same'));
		$this->assertEquals([new Segment(Segment::ADDED, 'New text')], WordDiff::texts('', 'New text'));
		$this->assertEquals([new Segment(Segment::REMOVED, 'Old')], WordDiff::texts('Old', ''));
		$this->assertSame([], WordDiff::texts('', ''));
	}

	public function testAnObjectTokenIsASegmentOfItsOwn(): void
	{
		$image = WordDiff::OBJECT . 'asset123';
		$other = WordDiff::OBJECT . 'asset456';

		$this->assertEquals(
			[
				new Segment(Segment::EQUAL, 'See '),
				new Segment(Segment::REMOVED, '', 'asset123'),
				new Segment(Segment::ADDED, '', 'asset456'),
				new Segment(Segment::EQUAL, ' here'),
			],
			WordDiff::compare(['See', ' ', $image, ' ', 'here'], ['See', ' ', $other, ' ', 'here']),
		);
	}

	public function testTextsBeyondTheLimitAreNotCompared(): void
	{
		$words = (int) ceil(sqrt(WordDiff::LIMIT) / 2) + 1;
		$before = implode(' ', array_map(static fn(int $i): string => "a{$i}", range(1, $words)));
		$after = implode(' ', array_map(static fn(int $i): string => "b{$i}", range(1, $words)));

		$this->assertNull(WordDiff::texts($before, $after));
		$this->assertNotNull(
			WordDiff::texts("Start {$before} end", "Start {$before} and end"),
			'the common start and end do not count',
		);
	}

	/** @param list<Segment> $segments */
	private static function read(array $segments, string $without): string
	{
		return implode('', array_map(
			static fn(Segment $segment): string => $segment->kind === $without ? '' : $segment->text,
			$segments,
		));
	}
}
