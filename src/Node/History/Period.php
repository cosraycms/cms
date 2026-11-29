<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use DateTimeImmutable;

/**
 * A time a version was online. Either end is null where the events do not
 * tell it; `$ongoing` says the version is online now.
 *
 * @api
 */
final readonly class Period
{
	public function __construct(
		public ?DateTimeImmutable $from,
		public ?DateTimeImmutable $until,
		public bool $ongoing = false,
	) {}
}
