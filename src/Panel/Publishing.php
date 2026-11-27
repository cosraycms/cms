<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Cosray\Cms;
use Cosray\Context;
use Cosray\Contract\PublishOption;
use Cosray\Contract\StatusNote;
use Cosray\Exception\RuntimeException;
use Cosray\Node\Wrapper;
use Cosray\Panel\Inspector\Section;
use ReflectionClass;

/**
 * What sites and plugins add to a node's publishing in the editor: notes
 * in its status and entries of the menu beside the publish button.
 */
final class Publishing
{
	/** @var list<class-string<StatusNote>|StatusNote> */
	private array $notes = [];

	/** @var list<class-string<PublishOption>|PublishOption> */
	private array $options = [];

	/** @param class-string<StatusNote>|StatusNote $note */
	public function note(string|StatusNote $note): self
	{
		$this->notes[] = is_string($note) ? self::checked($note, StatusNote::class) : $note;

		return $this;
	}

	/** @param class-string<PublishOption>|PublishOption $option */
	public function option(string|PublishOption $option): self
	{
		$this->options[] = is_string($option) ? self::checked($option, PublishOption::class) : $option;

		return $this;
	}

	/**
	 * The notes of a node, in the order they were registered. A class name
	 * is built for the request, with the constructor arguments nodes get,
	 * the request's Cms among them.
	 *
	 * @return list<string>
	 */
	public function notes(Wrapper $node, Context $context, ?Cms $cms = null): array
	{
		$notes = [];

		foreach ($this->notes as $definition) {
			$note = self::build($definition, $context, $cms)->note($node);

			if ($note !== null && $note !== '') {
				$notes[] = $note;
			}
		}

		return $notes;
	}

	/**
	 * The menu entries of a node, in the order they were registered.
	 *
	 * @return list<Section>
	 */
	public function options(Wrapper $node, Context $context, ?Cms $cms = null): array
	{
		$options = [];

		foreach ($this->options as $definition) {
			$option = self::build($definition, $context, $cms)->option($node);

			if ($option === null) {
				continue;
			}

			if (isset($options[$option->key])) {
				throw new RuntimeException("Two publish options share the key {$option->key}");
			}

			$options[$option->key] = $option;
		}

		return array_values($options);
	}

	/**
	 * @template T of object
	 * @param class-string<T>|T $definition
	 * @return T
	 */
	private static function build(string|object $definition, Context $context, ?Cms $cms): object
	{
		return is_string($definition)
			? $context->create($definition, $cms === null ? [] : [Cms::class => $cms])
			: $definition;
	}

	/**
	 * @template T of object
	 * @param class-string<T> $contract
	 * @return class-string<T>
	 */
	private static function checked(string $class, string $contract): string
	{
		if (!class_exists($class) || !is_a($class, $contract, true)) {
			throw new RuntimeException("{$class} must implement {$contract}");
		}

		if (!new ReflectionClass($class)->isInstantiable()) {
			throw new RuntimeException("{$class} must be instantiable");
		}

		return $class;
	}
}
