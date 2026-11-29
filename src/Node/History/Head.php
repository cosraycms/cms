<?php

declare(strict_types=1);

namespace Cosray\Node\History;

/**
 * What a node's history is read against: its main revision, its working
 * copy and its publication, which a record does not have.
 *
 * @internal
 */
final readonly class Head
{
	public function __construct(
		public int $node,
		public ?int $revision,
		public ?int $draft,
		public bool $publication,
		public bool $published,
		public bool $hidden,
	) {}

	/** @param array<string, mixed> $row a `nodes/head` row */
	public static function of(array $row): self
	{
		return new self(
			(int) $row['node'],
			$row['revision'] === null ? null : (int) $row['revision'],
			$row['draft'] === null ? null : (int) $row['draft'],
			(bool) $row['publication'],
			(bool) $row['published'],
			(bool) $row['hidden'],
		);
	}

	public function online(): bool
	{
		return $this->publication && $this->published;
	}
}
