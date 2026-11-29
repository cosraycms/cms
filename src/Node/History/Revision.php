<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use DateTimeImmutable;

/**
 * A revision of the node as its history reads it, without its content.
 *
 * @internal
 */
final readonly class Revision
{
	/** @param ?string $editor the name of its author */
	public function __construct(
		public int $id,
		public ?int $base,
		public DateTimeImmutable $created,
		public ?string $editor,
	) {}

	/** @param array<string, mixed> $row a `revisions/log` row */
	public static function of(array $row): self
	{
		return new self(
			(int) $row['revision'],
			$row['base'] === null ? null : (int) $row['base'],
			new DateTimeImmutable((string) $row['created']),
			is_string($row['editor']) ? $row['editor'] : null,
		);
	}
}
