<?php

declare(strict_types=1);

namespace Cosray\Schema;

use Attribute;

#[Attribute]
class Route
{
	/**
	 * @param string|array<string,string> $value
	 * @param bool $sitemap whether the sitemap lists the type's nodes
	 */
	public function __construct(
		public readonly array|string $value,
		public readonly bool $sitemap = true,
	) {}
}
