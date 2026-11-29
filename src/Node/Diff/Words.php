<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * A text of one locale compared word by word: the segments read as one
 * text with its removed and added words. A text too long to compare by
 * word is `$whole`: one removed and one added segment.
 *
 * @api
 */
final readonly class Words
{
	/** @param list<Segment> $segments */
	public function __construct(
		public ?string $before,
		public ?string $after,
		public array $segments,
		public bool $whole = false,
	) {}

	public static function of(?string $before, ?string $after): self
	{
		$segments = WordDiff::texts($before ?? '', $after ?? '');

		if ($segments !== null) {
			return new self($before, $after, $segments);
		}

		return new self(
			$before,
			$after,
			array_values(array_filter(
				[new Segment(Segment::REMOVED, $before ?? ''), new Segment(Segment::ADDED, $after ?? '')],
				static fn(Segment $segment): bool => $segment->text !== '',
			)),
			whole: true,
		);
	}
}
