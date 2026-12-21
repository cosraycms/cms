<?php

declare(strict_types=1);

namespace Cosray\Node;

use Celema\Container\Container;

/**
 * The node classes of an application by type handle, as the container
 * holds them once the application has registered its nodes.
 *
 * @internal
 */
final class Classes
{
	private const string TAG = 'cosray.cms.node';

	public function __construct(
		private readonly Container $container,
	) {}

	/**
	 * @param non-empty-string $handle
	 * @param class-string $class
	 */
	public function add(string $handle, string $class): void
	{
		$this->container->tag(self::TAG)->add($handle, $class);
	}

	/** Whether a class is registered under the handle. */
	public function has(string $handle): bool
	{
		// The tag's has() also answers for the ids of the container it belongs to.
		return in_array($handle, $this->container->tag(self::TAG)->entries(), true);
	}

	/**
	 * The class registered under the handle. The container refuses a handle
	 * that has() denies.
	 *
	 * @return class-string
	 */
	public function get(string $handle): string
	{
		$class = $this->container->tag(self::TAG)->entry($handle)->definition();
		assert(is_string($class) && class_exists($class), 'A registered node type must be an existing class');

		return $class;
	}

	/**
	 * Every registered class by its handle, in registration order.
	 *
	 * @return array<string, class-string>
	 */
	public function all(): array
	{
		$tag = $this->container->tag(self::TAG);
		$classes = [];

		foreach ($tag->entries() as $handle) {
			$class = $tag->entry($handle)->definition();

			if (is_string($class) && class_exists($class)) {
				$classes[$handle] = $class;
			}
		}

		return $classes;
	}
}
