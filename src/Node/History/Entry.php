<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use DateTimeImmutable;

/**
 * One write to a node: the actions it recorded at one time, with the
 * revision it wrote or dropped. A revision without events, from the
 * history before events were kept, is an entry of its own without actions.
 *
 * @api
 */
final readonly class Entry
{
	/** A revision that was the main version, or one from before events were kept. */
	public const string VERSION = 'version';

	/** A saved state of a working copy that did not become the main version. */
	public const string DRAFT = 'draft';

	/** The last state of a working copy that was discarded. */
	public const string DISCARDED = 'discarded';

	/**
	 * @param string $id what `History::entries()` pages by
	 * @param ?string $actor the name of the user who did it
	 * @param list<string> $actions in the order they were recorded, such as `['applied', 'unpublished']`
	 * @param array<string, mixed> $cause what the caller gave as the cause, such as `['source' => 'revert', 'of' => 17]`
	 * @param ?array{from: ?string, to: ?string} $move the uids of the parents a move left and joined
	 * @param ?int $revision the revision the write made, drafted or discarded; null for a status change alone
	 * @param ?string $kind what the revision is: VERSION, DRAFT or DISCARDED
	 * @param ?int $previous the state the write replaced, which `$changed` compares with
	 * @param ?list<string> $changed the fields that differ from `$previous`, with History::HANDLE and
	 *     History::PATHS; null without a revision or a state to compare with
	 * @param list<Period> $online when the revision was online, as far as the events tell
	 */
	public function __construct(
		public string $id,
		public DateTimeImmutable $at,
		public ?string $actor,
		public array $actions,
		public array $cause,
		public ?array $move,
		public ?int $revision,
		public ?string $kind,
		public ?int $previous,
		public ?array $changed,
		public array $online,
	) {}

	/** Whether the write did one of the actions. */
	public function has(string ...$actions): bool
	{
		return array_intersect($actions, $this->actions) !== [];
	}
}
