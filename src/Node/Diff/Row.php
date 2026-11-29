<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

use Cosray\Node\History\Change;

/**
 * A block or entry row matched by its uid. Its place among the rows, its
 * layout on a block grid and its content are told apart: a kept row may
 * have moved or changed its layout and still be unchanged in content.
 *
 * @api
 */
final readonly class Row
{
	public const string UNCHANGED = 'unchanged';
	public const string ADDED = 'added';
	public const string REMOVED = 'removed';
	public const string CHANGED = 'changed';

	/**
	 * @param string $type the row's class as stored, the later state's where both have one
	 * @param string $kind UNCHANGED, ADDED, REMOVED or CHANGED: kept with other content
	 * @param bool $moved whether a kept row changed its place among the others
	 * @param ?Values $layout a kept block's position and size on the grid before and after, where they differ
	 * @param ?Values $retyped a kept row's class before and after, where it differs
	 * @param array<string, array<string, Values>> $meta a kept row's own values that differ, by name and locale
	 * @param array<string, Change> $fields its fields that differ, compared as a node's content;
	 *     all of them added for an added row and removed for a removed one
	 */
	public function __construct(
		public string $uid,
		public string $type,
		public string $kind,
		public bool $moved,
		public ?Values $layout,
		public ?Values $retyped,
		public array $meta,
		public array $fields,
	) {}
}
