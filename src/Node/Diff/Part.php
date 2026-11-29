<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * A block of a rich text document compared with its counterpart: a
 * paragraph, heading, code block, rule, or a block type the format does
 * not know, as stored. Lists and quotes are flattened into the blocks
 * they hold, which name them in `$context`. Consecutive unchanged parts
 * form a run a caller can collapse.
 *
 * @api
 */
final readonly class Part
{
	public const string UNCHANGED = 'unchanged';
	public const string ADDED = 'added';
	public const string REMOVED = 'removed';
	public const string CHANGED = 'changed';

	/** The same words with other marks or attributes, or another block type. */
	public const string FORMATTED = 'formatted';

	/**
	 * @param string $kind UNCHANGED, ADDED, REMOVED, CHANGED or FORMATTED
	 * @param string $type the block's node type, the later state's where both have one
	 * @param ?int $level a heading's level
	 * @param list<string> $context the containers it sits in, outermost first, such as
	 *     `['bulletList', 'listItem']` or `['blockquote']`
	 * @param ?string $before its plain text before, an inline image as U+FFFC and a hard
	 *     break as a line break; null for an added part
	 * @param ?string $after its plain text after; null for a removed part
	 * @param list<Segment> $segments its text as segments: equal for an unchanged or
	 *     formatted part, added or removed whole, and by word for a changed one
	 * @param bool $whole whether a changed part was too long to compare by word
	 */
	public function __construct(
		public string $kind,
		public string $type,
		public ?int $level,
		public array $context,
		public ?string $before,
		public ?string $after,
		public array $segments,
		public bool $whole = false,
	) {}
}
