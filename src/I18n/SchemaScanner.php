<?php

declare(strict_types=1);

namespace Cosray\I18n;

use Celema\Verba\Tool\Message;
use Celema\Verba\Tool\Scanner;
use Cosray\App;
use Cosray\Collection\AllContent;
use Cosray\Collection\Ref;
use Cosray\Field\Definitions;
use Cosray\NavigationItem;
use Cosray\Schema\Allows;
use Cosray\Schema\Badge;
use Cosray\Schema\Description;
use Cosray\Schema\Label;
use Cosray\Schema\Options;
use Cosray\Schema\Placeholder;
use Cosray\Schema\StateLabels;
use Override;
use ReflectionClass;

/**
 * Harvests the translatable strings Cosray reads off schemas at serialization
 * time so `i18n:sync` sees them like any `__()` call: node and collection
 * labels/badges, field labels, descriptions and option labels, and the
 * navigation section, link and collection names.
 *
 * The strings are read straight from the schema attributes by reflection and
 * from the booted navigation tree — nothing is instantiated. It mirrors the
 * runtime translation points in Node\Serializer, Field\Field and Navigation, so
 * the ids it emits are exactly the ones looked up when the panel renders.
 *
 * @api
 */
final class SchemaScanner implements Scanner
{
	/**
	 * @param list<class-string> $classes node types to reflect for schema attributes
	 * @param list<string> $labels ready display strings (navigation names)
	 * @param bool $cosray scan Cosray's own classes too, for Cosray's catalogs; an app's scan leaves them to those
	 */
	public function __construct(
		private readonly array $classes,
		private readonly array $labels = [],
		private readonly bool $cosray = false,
	) {}

	/**
	 * Build a scanner from a booted app: every registered node and block type
	 * plus the navigation section, link and collection names. Cosray's built-in
	 * collection is left out: its label is Cosray's message, which Cosray's
	 * own catalogs translate, so the app's domain lists only what the app
	 * declares.
	 */
	public static function fromApp(App $app): self
	{
		$labels = [];
		self::walk($app->navigation()->items(), $labels);

		$bootstrap = $app->bootstrap();

		return new self(
			[...$bootstrap->nodeClasses(), ...$bootstrap->blockClasses()],
			array_values(array_unique($labels)),
		);
	}

	/**
	 * @return list<Message>
	 */
	#[Override]
	public function scan(): array
	{
		/** @var array<string, Message> $messages */
		$messages = [];

		foreach ($this->labels as $label) {
			$this->add($messages, $label, 'navigation');
		}

		$seen = [];

		foreach ($this->classes as $class) {
			$this->fromClass($class, $messages, $seen);
		}

		return array_values($messages);
	}

	/**
	 * @return list<string>
	 */
	#[Override]
	public function warnings(): array
	{
		return [];
	}

	/**
	 * A class's strings, and those of the row and block types its fields
	 * allow. Cosray's own classes, embedded ones included, are left to
	 * Cosray's catalogs unless this scan builds them.
	 *
	 * @param class-string $class
	 * @param array<string, Message> $messages
	 * @param array<string, true> $seen
	 */
	private function fromClass(string $class, array &$messages, array &$seen): void
	{
		$reflection = new ReflectionClass($class);

		if (isset($seen[$class]) || $this->skips($reflection)) {
			return;
		}

		$seen[$class] = true;

		foreach ($reflection->getAttributes(Label::class) as $attribute) {
			$this->add($messages, $attribute->newInstance()->label, $class);
		}

		foreach ($reflection->getAttributes(Badge::class) as $attribute) {
			$this->add($messages, $attribute->newInstance()->badge, $class);
		}

		$this->fromProperties($reflection, $messages, $seen);

		foreach (Definitions::for($class)->embedded() as $embedded) {
			$embeddedReflection = new ReflectionClass($embedded->type);

			if ($this->skips($embeddedReflection)) {
				continue;
			}

			foreach ($embeddedReflection->getAttributes(Label::class) as $attribute) {
				$this->add($messages, $attribute->newInstance()->label, $embedded->type);
			}

			$this->fromProperties($embeddedReflection, $messages, $seen);
		}
	}

	/** @param ReflectionClass<object> $reflection */
	private function skips(ReflectionClass $reflection): bool
	{
		return !$this->cosray && str_starts_with((string) $reflection->getFileName(), dirname(__DIR__) . '/');
	}

	/**
	 * @param ReflectionClass<object> $reflection
	 * @param array<string, Message> $messages
	 * @param array<string, true> $seen
	 */
	private function fromProperties(ReflectionClass $reflection, array &$messages, array &$seen): void
	{
		foreach ($reflection->getProperties() as $property) {
			$where = $reflection->getName() . '::$' . $property->getName();

			foreach ($property->getAttributes(Label::class) as $attribute) {
				$this->add($messages, $attribute->newInstance()->label, $where);
			}

			foreach ($property->getAttributes(Description::class) as $attribute) {
				$this->add($messages, $attribute->newInstance()->description, $where);
			}

			foreach ($property->getAttributes(Placeholder::class) as $attribute) {
				$this->add($messages, $attribute->newInstance()->placeholder, $where);
			}

			foreach ($property->getAttributes(StateLabels::class) as $attribute) {
				foreach (get_object_vars($attribute->newInstance()) as $label) {
					if ($label !== null) {
						$this->add($messages, $label, $where);
					}
				}
			}

			foreach ($property->getAttributes(Options::class) as $attribute) {
				foreach ($this->optionLabels($attribute->newInstance()->options) as $label) {
					$this->add($messages, $label, $where);
				}
			}

			foreach ($property->getAttributes(Allows::class) as $attribute) {
				foreach ($attribute->newInstance()->types as $type) {
					if (class_exists($type)) {
						$this->fromClass($type, $messages, $seen);
					}
				}
			}
		}
	}

	/**
	 * Select options mirror Field::localizeOption: only array options carry a
	 * translatable `label`; a plain-string option doubles as its own value.
	 *
	 * @param array<array-key, mixed> $options
	 * @return list<string>
	 */
	private function optionLabels(array $options): array
	{
		$labels = [];

		foreach ($options as $option) {
			if (!is_array($option) || !is_string($option['label'] ?? null)) {
				continue;
			}

			$labels[] = $option['label'];
		}

		return $labels;
	}

	/**
	 * @param array<string, Message> $messages
	 */
	private function add(array &$messages, string $id, string $location): void
	{
		if ($id === '' || isset($messages[$id])) {
			return;
		}

		$messages[$id] = new Message(null, $id, null, [$location]);
	}

	/**
	 * @param list<NavigationItem> $items
	 * @param list<string> $labels
	 */
	private static function walk(array $items, array &$labels): void
	{
		foreach ($items as $item) {
			if ($item instanceof Ref && $item->class === AllContent::class) {
				continue;
			}

			$labels[] = $item->meta->label;
			self::walk($item->children(), $labels);
		}
	}
}
