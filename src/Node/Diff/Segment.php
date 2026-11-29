<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * A run of a text that both states share, or that only one of them holds.
 * Printed in order, the equal and removed segments read as the text
 * before, the equal and added ones as the text after. In rich text an
 * inline image is a segment of its own, with its asset uid and no text.
 *
 * @api
 */
final readonly class Segment
{
	public const string EQUAL = 'equal';
	public const string REMOVED = 'removed';
	public const string ADDED = 'added';

	/**
	 * @param string $kind EQUAL, REMOVED or ADDED
	 * @param ?string $image the uid of an inline image's asset
	 */
	public function __construct(
		public string $kind,
		public string $text,
		public ?string $image = null,
	) {}
}
