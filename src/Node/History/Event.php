<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use DateTimeImmutable;

/**
 * One recorded action on the node.
 *
 * @internal
 */
final readonly class Event
{
	/** Actions that write or drop a revision, the first one naming an entry's revision. */
	public const array CONTENT = ['created', 'saved', 'applied', 'drafted', 'discarded'];

	/**
	 * @param ?string $name the name of the actor
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		public int $id,
		public DateTimeImmutable $at,
		public int $actor,
		public ?string $name,
		public string $action,
		public ?int $revision,
		public array $data,
	) {}

	/** @param array<string, mixed> $row an `events/log` row */
	public static function of(array $row): self
	{
		$data = json_decode((string) $row['data'], true);

		return new self(
			(int) $row['event'],
			new DateTimeImmutable((string) $row['at']),
			(int) $row['actor'],
			is_string($row['name']) ? $row['name'] : null,
			(string) $row['action'],
			$row['revision'] === null ? null : (int) $row['revision'],
			is_array($data) ? $data : [],
		);
	}

	public function is(string ...$actions): bool
	{
		return in_array($this->action, $actions, true);
	}

	/** The revision it wrote or dropped, null for any other action. */
	public function wrote(): ?int
	{
		return $this->is(...self::CONTENT) ? $this->revision : null;
	}

	/** Whether it belongs to the same write: the actions of one write share their time and actor. */
	public function joins(self $event): bool
	{
		return ($this->at <=> $event->at) === 0 && $this->actor === $event->actor;
	}
}
