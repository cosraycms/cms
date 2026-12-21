<?php

declare(strict_types=1);

namespace Cosray\Node;

use Cosray\Exception\RuntimeException;

/**
 * The node classes of an application by type handle. The application's
 * container holds the one the bootstrap filled.
 *
 * @internal
 */
final class Classes
{
	/** @var array<string, class-string> */
	private array $classes = [];

	/** @param class-string $class */
	public function add(string $handle, string $class): void
	{
		$this->classes[$handle] = $class;
	}

	public function has(string $handle): bool
	{
		return isset($this->classes[$handle]);
	}

	/** @return class-string */
	public function get(string $handle): string
	{
		return (
			$this->classes[$handle] ?? throw new RuntimeException(
				"No node class is registered for the type '{$handle}'",
			)
		);
	}

	/**
	 * Every registered class by its handle, in registration order.
	 *
	 * @return array<string, class-string>
	 */
	public function all(): array
	{
		return $this->classes;
	}
}
