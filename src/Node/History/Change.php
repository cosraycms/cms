<?php

declare(strict_types=1);

namespace Cosray\Node\History;

/**
 * A field that differs between two revisions, as far as an editor can tell
 * them apart (`Node\Essence`).
 *
 * @api
 */
final readonly class Change
{
	public const string ADDED = 'added';
	public const string REMOVED = 'removed';
	public const string CHANGED = 'changed';

	/**
	 * @param string $field the content field, or History::HANDLE or History::PATHS
	 * @param string $kind ADDED, REMOVED or CHANGED
	 */
	public function __construct(
		public string $field,
		public string $kind,
	) {}
}
