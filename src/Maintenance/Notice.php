<?php

declare(strict_types=1);

namespace Cosray\Maintenance;

/**
 * What a page served during maintenance mode can tell its reader. The
 * middleware sets it as the request's `maintenance` attribute.
 */
final readonly class Notice
{
	public function __construct(
		/** The operator's message, if any. */
		public ?string $message,
		/** Whether the browser's writes pass, as it opened the bypass link. */
		public bool $passes,
	) {}
}
