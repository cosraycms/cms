<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * An item of a list of images, files, videos or references, matched by
 * its uid: an asset's or a node's, as stored.
 *
 * @api
 */
final readonly class Item
{
	public const string UNCHANGED = 'unchanged';
	public const string ADDED = 'added';
	public const string REMOVED = 'removed';
	public const string CHANGED = 'changed';

	/**
	 * @param string $kind UNCHANGED, ADDED, REMOVED or CHANGED: kept with other per-use values
	 * @param bool $moved whether a kept item changed its place among the others
	 * @param array<string, array<string, Values>> $meta its per-use values that differ, such as
	 *     a caption, by name and locale; a value kept for all locales is under `zxx`
	 */
	public function __construct(
		public string $uid,
		public string $kind,
		public bool $moved,
		public array $meta,
	) {}
}
