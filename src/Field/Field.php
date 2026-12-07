<?php

declare(strict_types=1);

namespace Cosray\Field;

use Celema\Sire\Contract;
use Celema\Sire\Extra;
use Celema\Sire\Shape;
use Closure;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Schema\Handler;
use Cosray\Locale;
use Cosray\Validation\Shapes;
use Cosray\Value\Value;
use Cosray\Value\ValueContext;
use Override;
use ReflectionProperty;

abstract class Field implements
	Capability\Defaultable,
	Capability\Describable,
	Capability\Hidable,
	Capability\Immutable,
	Capability\Labelable,
	Capability\Requirable,
	Capability\Resizable,
	Capability\Validatable
{
	use Capability\IsRequirable;
	use Capability\IsLabelable;
	use Capability\IsDescribable;
	use Capability\IsHidable;
	use Capability\IsImmutable;
	use Capability\IsDefaultable;
	use Capability\IsResizable;
	use Capability\IsValidatable;

	public const string NEUTRAL_LOCALE = 'zxx';

	public readonly string $type;

	/** @var list<array{object, Handler}> */
	protected array $meta = [];

	protected ?Services $services = null;

	/**
	 * The stored data as-is, unaffected by When deactivation.
	 *
	 * @var array<string, mixed>
	 */
	protected array $stored = [];

	final public function __construct(
		public readonly string $name,
		public readonly Owner $owner,
		protected readonly ValueContext $valueContext,
	) {
		$this->type = $this::class;
	}

	#[Override]
	public function __toString(): string
	{
		return $this->value()->__toString();
	}

	abstract public function value(): Value;

	/** @return array<string, mixed> */
	abstract public function structure(mixed $value = null): array;

	abstract public function shape(): Shape;

	public function isset(): bool
	{
		return $this->value()->isset();
	}

	/** @param array<string, mixed> $stored */
	public function init(
		Services $services,
		?ReflectionProperty $property = null,
		array $stored = [],
	): void {
		$this->services = $services;
		$this->stored = $stored;

		if ($property === null) {
			return;
		}

		foreach ($property->getAttributes() as $attr) {
			$instance = $attr->newInstance();
			$handler = $services->schemas->getHandler($instance);

			if ($handler === null) {
				continue;
			}

			$handler->apply($instance, $this);
			$this->meta[] = [$instance, $handler];
		}
	}

	public function services(): Services
	{
		return $this->services ?? throw new RuntimeException("Field '{$this->name}' is not initialized");
	}

	/**
	 * The stored data as-is — the deliberate bypass around When
	 * deactivation for consumers that need the dormant value.
	 *
	 * @return array<string, mixed>
	 */
	public function stored(): array
	{
		return $this->stored;
	}

	/**
	 * The assets and nodes stored data of this type points to. They feed
	 * the reference indexes, asset preloading and the editor's previews.
	 *
	 * @param array<mixed> $field The field's stored data: `type`, `value`, `meta` and so on.
	 * @return array{assets: list<string>, nodes: list<string>}
	 */
	public static function references(array $field): array
	{
		unset($field);

		return ['assets' => [], 'nodes' => []];
	}

	public function control(): Control
	{
		return Control::text();
	}

	/**
	 * Describes the editor UI for the field's meta map — a group whose
	 * sub-control keys name the meta entries. Null means the field has
	 * no user-editable meta.
	 */
	public function metaControl(): ?Control
	{
		return null;
	}

	/** @return array<string, mixed> */
	public function properties(): array
	{
		$properties = [
			'name' => $this->name,
			'type' => $this::class,
			'control' => $this->control()->resolve($this->services()->controls)->array(),
		];

		$metaControl = $this->metaControl();

		if ($metaControl !== null) {
			$properties['metaControl'] = $metaControl->resolve($this->services()->controls)->array();
		}

		foreach ($this->meta as [$meta, $handler]) {
			$properties = array_merge($properties, $handler->properties($meta, $this));
		}

		return $this->localize($properties);
	}

	/**
	 * Translate the field's display strings for the active locale at emit time.
	 * The schema (and thus the raw attribute strings) stays untouched because
	 * it is cached per class; only the serialized copy is localized.
	 *
	 * @param array<string, mixed> $properties
	 * @return array<string, mixed>
	 */
	private function localize(array $properties): array
	{
		foreach (['label', 'description', 'placeholder'] as $key) {
			$value = $properties[$key] ?? null;

			if (is_string($value)) {
				$properties[$key] = __($value);
			}
		}

		$options = $properties['options'] ?? null;

		if (is_array($options)) {
			$properties['options'] = array_map($this->localizeOption(...), $options);
		}

		return $properties;
	}

	/**
	 * Translate a select option's label. Plain string options are left as-is
	 * (their value doubles as the label and must stay stable); labelled options
	 * `{value, label}` get their label translated.
	 */
	private function localizeOption(mixed $option): mixed
	{
		if (!is_array($option)) {
			return $option;
		}

		$label = $option['label'] ?? null;

		return is_string($label) ? [...$option, 'label' => __($label)] : $option;
	}

	/** @return array<string, mixed> */
	public function getFileStructure(string $type, mixed $value = null): array
	{
		unset($type);

		return [
			'type' => $this::class,
			'value' => $this->listValueMap($value),
		];
	}

	/** @return array<string, mixed> */
	public function getSimpleStructure(string $type, mixed $value = null): array
	{
		unset($type);

		return [
			'type' => $this::class,
			'value' => $this->scalarValueMap($value),
		];
	}

	protected function addType(Shape $shape): void
	{
		$shape->add('type', 'string')->rules('required', 'in:' . $this::class);
	}

	protected function addMeta(Shape $shape): void
	{
		$shape->add('meta', $this->metaShape())->optional()->nullable();
	}

	protected function metaShape(): Shape
	{
		return Shapes::create()->extra(Extra::Allow);
	}

	/**
	 * The name a validation message calls this field by.
	 *
	 * Rules run on the entry inside the value map, one level below the field
	 * itself, and sire labels an issue with the key it validated — without
	 * this a failing title reports "zxx must be at least 3 characters".
	 */
	protected function valueLabel(?Locale $locale = null): string
	{
		$label = __($this->getLabel() ?? $this->name);

		if ($locale === null || count($this->owner->locales()) < 2) {
			return $label;
		}

		return $label . ' (' . $locale->title . ')';
	}

	/**
	 * A value per locale of the owner. A required field needs one only in
	 * the default language; the others may wait for their translation.
	 * A request that selected locales of its own needs it in their first.
	 *
	 * @param string|Contract\Validator|Closure(bool): (string|Contract\Validator) $type
	 *        the value's type, or a closure that gets whether the locale is
	 *        the default and returns it
	 * @param list<string> $rules for each locale's value
	 * @param ?Closure(mixed): mixed $prepare for each locale's value
	 */
	protected function localeShape(
		string|Contract\Validator|Closure $type,
		array $rules = [],
		?Closure $prepare = null,
	): Shape {
		$shape = Shapes::create();
		$locales = $this->owner->locales();
		$default = $this->owner->selected()->getDefault()->id;

		foreach ($locales as $locale) {
			$isDefault = $locale->id === $default;
			$field = $shape
				->add($locale->id, $type instanceof Closure ? $type($isDefault) : $type)
				->label($this->valueLabel($locale));

			if ($prepare !== null) {
				$field->prepare($prepare);
			}

			if ($this->isRequired() && $isDefault) {
				$field->rules(...[...$rules, 'required']);
			} else {
				$field->rules(...$rules)->optional()->nullable();
			}
		}

		return $shape;
	}

	/** @param list<string> $validators */
	protected function zxxShape(string|Contract\Validator $valueShape, array $validators = []): Shape
	{
		$shape = Shapes::create();
		$field = $shape
			->add(self::NEUTRAL_LOCALE, $valueShape)
			->label($this->valueLabel())
			->rules(...$validators);

		if (!$this->isRequired()) {
			$field->optional()->nullable();
		}

		return $shape;
	}

	protected function scalarValue(mixed $value = null): mixed
	{
		return $value ?? $this->default;
	}

	/** @return array<mixed> */
	protected function scalarValueMap(mixed $value = null): array
	{
		$value ??= $this->default;

		if (is_array($value) && array_key_exists(self::NEUTRAL_LOCALE, $value)) {
			return $value;
		}

		return [self::NEUTRAL_LOCALE => $value];
	}

	/**
	 * The items of every locale's list in a stored list value, such as
	 * the `{uid, meta?}` items of a media or Reference field.
	 *
	 * @param array<mixed> $field
	 * @return list<array<mixed>>
	 */
	protected static function storedItems(array $field): array
	{
		$items = [];

		foreach (is_array($field['value'] ?? null) ? $field['value'] : [] as $list) {
			foreach (is_array($list) ? $list : [] as $item) {
				if (is_array($item)) {
					$items[] = $item;
				}
			}
		}

		return $items;
	}

	/**
	 * The non-empty `uid` strings of stored items.
	 *
	 * @param list<array<mixed>> $items
	 * @return list<string>
	 */
	protected static function itemUids(array $items): array
	{
		$uids = [];

		foreach ($items as $item) {
			if (is_string($item['uid'] ?? null) && $item['uid'] !== '') {
				$uids[] = $item['uid'];
			}
		}

		return $uids;
	}

	/** @return array<mixed> */
	protected function listValueMap(mixed $value = null): array
	{
		$value ??= $this->default ?? [];

		if (is_array($value) && array_key_exists(self::NEUTRAL_LOCALE, $value)) {
			return $value;
		}

		return [self::NEUTRAL_LOCALE => is_array($value) ? $value : []];
	}
}
