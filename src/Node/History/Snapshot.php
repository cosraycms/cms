<?php

declare(strict_types=1);

namespace Cosray\Node\History;

/**
 * What a revision holds: content in the shape of `nodes.content`, and the
 * handle and URL paths in the shape of a working copy's settings. A
 * revision from before revisions kept them has empty settings.
 *
 * @api
 */
final readonly class Snapshot
{
	/**
	 * @param array<string, mixed> $content
	 * @param array{handle?: ?string, paths?: array<string, string>} $settings
	 */
	public function __construct(
		public int $revision,
		public array $content,
		public array $settings,
	) {}
}
