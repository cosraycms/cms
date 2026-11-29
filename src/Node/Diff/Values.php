<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * A value before and after, as stored: a short value of one locale, a
 * handle, a URL path, a per-use value, a block's layout, or whatever a
 * field holds that is compared no closer. Null where a state has none.
 *
 * @api
 */
final readonly class Values
{
	public function __construct(
		public mixed $before,
		public mixed $after,
	) {}
}
