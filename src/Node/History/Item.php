<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use DateTimeImmutable;

/**
 * An entry as the history works it out, with what the walk needs besides:
 * the action naming its revision, whether it made that revision a version,
 * and the main version before it.
 *
 * @internal
 */
final readonly class Item
{
	/**
	 * @param list<string> $actions
	 * @param array<string, mixed> $cause
	 * @param ?array{from: ?string, to: ?string} $move
	 * @param ?string $action the action naming the revision, null for a revision without events
	 * @param bool $makes whether the item made its revision a version
	 * @param ?int $before the main revision before the item
	 */
	public function __construct(
		public string $id,
		public DateTimeImmutable $at,
		public ?string $actor,
		public array $actions,
		public array $cause,
		public ?array $move,
		public ?string $action,
		public ?int $revision,
		public ?int $previous,
		public bool $makes,
		public ?int $before,
	) {}

	public function has(string ...$actions): bool
	{
		return array_intersect($actions, $this->actions) !== [];
	}

	/**
	 * @param ?list<string> $changed
	 * @param list<Period> $online
	 */
	public function entry(?string $kind, ?array $changed, array $online): Entry
	{
		return new Entry(
			id: $this->id,
			at: $this->at,
			actor: $this->actor,
			actions: $this->actions,
			cause: $this->cause,
			move: $this->move,
			revision: $this->revision,
			kind: $kind,
			previous: $this->previous,
			changed: $changed,
			online: $online,
		);
	}
}
