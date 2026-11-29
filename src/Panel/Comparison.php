<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Closure;
use Cosray\Field;
use Cosray\Field\Field as BaseField;
use Cosray\Node\Diff\Document;
use Cosray\Node\Diff\Item;
use Cosray\Node\Diff\Items;
use Cosray\Node\Diff\Part;
use Cosray\Node\Diff\Row;
use Cosray\Node\Diff\Rows;
use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Node\History;
use Cosray\Node\History\Change;

/**
 * How two states of a node differ, worded as the editor shows its fields,
 * for the history dialog: each changed field with its label, in the order
 * of the form, fields the type no longer has after them, handle and paths
 * last. It resolves what the comparison keeps as stored: option labels,
 * dates, the files and pages items point to, block and entry types.
 *
 * @phpstan-type Value array{text: string, color: ?string, code: bool, thumb: ?string}
 * @phpstan-type Line array{label: string, before: ?Value, after: ?Value}
 * @phpstan-type Segments list<array{kind: string, text: string, thumb: ?string}>
 * @phpstan-type Detail array<string, mixed>
 * @phpstan-type FieldView array{label: string, locales: list<array{name: ?string, detail: Detail}>, meta: list<Line>}
 */
final readonly class Comparison
{
	/** @var array<string, array<string, mixed>> field properties by name */
	private array $fields;

	/**
	 * @param list<array<string, mixed>> $fields the editor's field properties, in form order
	 * @param array<string, string> $locales the content locales' names by id
	 * @param Closure(string): ?string $date a stored date, `Y-m-d`, as the panel words it
	 * @param Closure(string): ?string $dateTime a stored date and time as the panel words it
	 * @param Closure(string): ?array{name: string, thumb: ?string} $asset an asset by uid, null when gone
	 * @param Closure(string): ?string $node a node's title by uid, null when gone
	 * @param ?Closure(string): ?array{?string, ?string} $output a field's text output before and after,
	 *     for a field class of a site or plugin, which the comparison only knows by its stored value
	 */
	public function __construct(
		array $fields,
		private array $locales,
		private Closure $date,
		private Closure $dateTime,
		private Closure $asset,
		private Closure $node,
		private ?Closure $output = null,
	) {
		$this->fields = self::byName($fields);
	}

	/**
	 * @param array<string, Change> $changes
	 * @return list<FieldView>
	 */
	public function fields(array $changes): array
	{
		return $this->list($changes, $this->fields, top: true);
	}

	/**
	 * @param array<string, Change> $changes
	 * @param array<string, array<string, mixed>> $fields
	 * @return list<FieldView>
	 */
	private function list(array $changes, array $fields, bool $top = false): array
	{
		$markers = [History::HANDLE, History::PATHS];
		$order = [
			...array_intersect(array_keys($fields), array_keys($changes)),
			...array_diff(array_keys($changes), array_keys($fields), $markers),
			...array_intersect($markers, array_keys($changes)),
		];

		return array_values(array_map(
			fn(string $name): array => $this->field($changes[$name], $fields[$name] ?? [], $top),
			array_map(strval(...), $order),
		));
	}

	/**
	 * @param array<string, mixed> $props
	 * @return FieldView
	 */
	private function field(Change $change, array $props, bool $top): array
	{
		$label = match ($change->field) {
			History::HANDLE => __('editor:handle'),
			History::PATHS => __('editor:paths'),
			default => is_string($props['label'] ?? null) && $props['label'] !== '' ? $props['label'] : $change->field,
		};
		$own = $top && $this->output !== null && self::foreign($change->type) ? ($this->output)($change->field) : null;
		$locales = [];

		foreach ($change->locales as $locale => $detail) {
			$locales[] = [
				'name' => $this->localeName((string) $locale),
				'detail' =>
					$own !== null && $detail instanceof Values
						? ['kind' => 'values', 'before' => self::text($own[0]), 'after' => self::text($own[1])]
						: $this->detail($detail, $change->type, $props),
			];
		}

		return ['label' => $label, 'locales' => $locales, 'meta' => $this->meta($change->meta)];
	}

	/**
	 * @param array<string, mixed> $props
	 * @return Detail
	 */
	private function detail(Values|Words|Document|Items|Rows $detail, ?string $type, array $props): array
	{
		return match (true) {
			$detail instanceof Words => [
				'kind' => 'words',
				'segments' => $this->segments($detail->segments),
				'whole' => $detail->whole,
				'block' => self::is($type, Field\Textarea::class) || $detail->whole,
			],
			$detail instanceof Document => ['kind' => 'document', 'blocks' => $this->blocks($detail)],
			$detail instanceof Items => $this->items($detail, $type),
			$detail instanceof Rows => $this->rows($detail, $props),
			default => [
				'kind' => 'values',
				'before' => $this->value($detail->before, $type, $props),
				'after' => $this->value($detail->after, $type, $props),
			],
		};
	}

	/**
	 * @param list<Segment> $segments
	 * @return Segments
	 */
	private function segments(array $segments): array
	{
		return array_map(
			fn(Segment $segment): array => [
				'kind' => $segment->kind,
				'text' => $segment->text,
				'thumb' => $segment->image === null ? null : ($this->asset)($segment->image)['thumb'] ?? '',
			],
			$segments,
		);
	}

	/**
	 * The parts of a document, runs of unchanged ones as their count, and
	 * a list item's number counted along its list.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function blocks(Document $document): array
	{
		$blocks = [];
		$number = 0;

		foreach ($document->parts as $part) {
			$list = match (true) {
				in_array('orderedList', $part->context, true) => 'ordered',
				in_array('bulletList', $part->context, true) => 'bullet',
				default => null,
			};
			$number = $list === 'ordered' ? $number + ($part->kind === Part::REMOVED ? 0 : 1) : 0;

			if ($part->kind === Part::UNCHANGED) {
				$last = array_key_last($blocks);

				if ($last !== null && isset($blocks[$last]['run'])) {
					$blocks[$last]['run']++;
				} else {
					$blocks[] = ['run' => 1];
				}

				continue;
			}

			$blocks[] = [
				'kind' => $part->kind,
				'type' => $part->type,
				'level' => $part->level,
				'list' => $list,
				'number' => $list === 'ordered' && $part->kind !== Part::REMOVED ? $number : null,
				'quote' => in_array('blockquote', $part->context, true),
				'segments' => $this->segments($part->segments),
				'whole' => $part->whole,
			];
		}

		return $blocks;
	}

	/** @return Detail */
	private function items(Items $items, ?string $type): array
	{
		$nodes = self::is($type, Field\Reference::class);
		$listed = [];

		foreach ($items->items as $item) {
			if ($item->kind === Item::UNCHANGED) {
				continue;
			}

			$asset = $nodes ? null : ($this->asset)($item->uid);
			$title = $nodes ? ($this->node)($item->uid) : $asset['name'] ?? null;
			$listed[] = [
				'kind' => $item->kind,
				'name' => $title ?? $item->uid,
				'gone' => $title === null,
				'thumb' => $asset['thumb'] ?? null,
				'meta' => $this->meta($item->meta),
			];
		}

		return ['kind' => 'items', 'items' => $listed, 'reordered' => $items->reordered];
	}

	/**
	 * @param array<string, mixed> $props
	 * @return Detail
	 */
	private function rows(Rows $rows, array $props): array
	{
		$types = self::rowTypes($props);
		$listed = [];
		$unchanged = 0;

		foreach ($rows->rows as $row) {
			if ($row->kind === Row::UNCHANGED && !$row->moved && $row->layout === null) {
				$unchanged++;

				continue;
			}

			$type = $types[$row->type] ?? [];
			$listed[] = [
				'kind' => $row->kind,
				'moved' => $row->moved,
				'layout' => $row->layout !== null,
				'label' => is_string($type['label'] ?? null) ? $type['label'] : self::short($row->type),
				'retyped' => $row->retyped === null
					? null
					: [
						'label' => __('history:retyped'),
						'before' => self::text(self::rowLabel($types, $row->retyped->before)),
						'after' => self::text(self::rowLabel($types, $row->retyped->after)),
					],
				'fields' => $this->list(
					$row->fields,
					self::byName(is_array($type['fields'] ?? null) ? $type['fields'] : []),
				),
				'meta' => $this->meta($row->meta),
			];
		}

		return ['kind' => 'rows', 'rows' => $listed, 'unchanged' => $unchanged];
	}

	/**
	 * A field's, item's or row's own values that differ, each a line.
	 *
	 * @param array<string, array<string, Values>> $meta
	 * @return list<Line>
	 */
	private function meta(array $meta): array
	{
		$lines = [];

		foreach ($meta as $name => $locales) {
			foreach ($locales as $locale => $values) {
				$locale = $this->localeName((string) $locale);
				$label = self::metaLabel((string) $name);
				$lines[] = [
					'label' => $locale === null ? $label : "{$label} ({$locale})",
					'before' => $this->value($values->before, null, []),
					'after' => $this->value($values->after, null, []),
				];
			}
		}

		return $lines;
	}

	/**
	 * A value as the editor shows it: an option by its label, a checkbox as
	 * yes or no, a date in the panel's words, a colour with its swatch, a
	 * link by what it points to; anything else as stored.
	 *
	 * @param array<string, mixed> $props
	 * @return ?Value
	 */
	private function value(mixed $value, ?string $type, array $props): ?array
	{
		if ($value === null || $value === '' || $value === []) {
			return null;
		}

		$control = is_array($props['control']['props'] ?? null) ? $props['control']['props'] : [];
		$yesNo = $value === true ? __('field:yes') : __('field:no');
		$state = $control['labels'][$value === true ? 'true' : 'false'] ?? null;

		return match (true) {
			self::is($type, Field\Checkbox::class) && is_bool($value) => self::text(
				is_string($state) ? $state : $yesNo,
			),
			(self::is($type, Field\Option::class) || self::is($type, Field\Radio::class)) && is_scalar($value)
				=> self::text(
				self::option($props, (string) $value),
			),
			self::is($type, Field\Color::class) && is_string($value) => [
				'text' => self::option($props, $value),
				'color' => $value,
				'code' => false,
				'thumb' => null,
			],
			self::is($type, Field\DateTime::class) && is_string($value) => self::text(
				($this->dateTime)($value) ?? $value,
			),
			self::is($type, Field\Date::class) && is_string($value) => self::text(($this->date)($value) ?? $value),
			is_array($value) && array_intersect_key($value, ['href' => true, 'node' => true, 'asset' => true]) !== []
				=> self::text($this->link($value)),
			is_bool($value) => self::text($yesNo),
			is_scalar($value) => self::text((string) $value),
			default => [
				'text' => (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
				'color' => null,
				'code' => true,
				'thumb' => null,
			],
		};
	}

	/** @param array<mixed> $link */
	private function link(array $link): string
	{
		return match (true) {
			is_string($link['node'] ?? null) => ($this->node)($link['node']) ?? $link['node'],
			is_string($link['asset'] ?? null) => ($this->asset)($link['asset'])['name'] ?? $link['asset'],
			default => is_string($link['href'] ?? null) ? $link['href'] : '',
		};
	}

	private function localeName(string $locale): ?string
	{
		if ($locale === BaseField::NEUTRAL_LOCALE || count($this->locales) < 2) {
			return null;
		}

		return $this->locales[$locale] ?? $locale;
	}

	/** @return ?Value */
	private static function text(?string $text): ?array
	{
		return (
			$text === null || $text === '' ? null : ['text' => $text, 'color' => null, 'code' => false, 'thumb' => null]
		);
	}

	/**
	 * An option's label, where the field still defines the option.
	 *
	 * @param array<string, mixed> $props
	 */
	private static function option(array $props, string $value): string
	{
		$options = is_array($props['options'] ?? null) ? $props['options'] : [];

		foreach ($options as $key => $option) {
			if (is_array($option) && (string) ($option['value'] ?? '') === $value) {
				return is_string($option['label'] ?? null) ? $option['label'] : $value;
			}

			if (is_string($key) && $key === $value && is_string($option)) {
				return $option;
			}
		}

		return $value;
	}

	/**
	 * The block or entry types a rows field allows, by class.
	 *
	 * @param array<string, mixed> $props
	 * @return array<string, array<string, mixed>>
	 */
	private static function rowTypes(array $props): array
	{
		$control = is_array($props['control']['props'] ?? null) ? $props['control']['props'] : [];
		$types = [];

		foreach ([...((array) ($control['blockTypes'] ?? [])), ...((array) ($control['entryTypes'] ?? []))] as $type) {
			if (is_array($type) && is_string($type['type'] ?? null)) {
				$types[$type['type']] = $type;
			}
		}

		return $types;
	}

	/** @param array<string, array<string, mixed>> $types */
	private static function rowLabel(array $types, mixed $type): ?string
	{
		if (!is_string($type)) {
			return null;
		}

		$label = $types[$type]['label'] ?? null;

		return is_string($label) ? $label : self::short($type);
	}

	private static function metaLabel(string $name): string
	{
		return match ($name) {
			'alt' => __('image:alt-text-long'),
			'caption' => __('image:caption'),
			'attribution' => __('image:attribution'),
			'link' => __('image:link'),
			'focus', 'focal' => __('image:focus'),
			'timezone' => __('user:panel-timezone'),
			'class' => __('block:class'),
			'id' => __('block:id'),
			default => $name,
		};
	}

	/** The last part of a class name, for a type the field no longer allows. */
	private static function short(string $class): string
	{
		$position = strrpos($class, '\\');

		return $position === false ? $class : substr($class, $position + 1);
	}

	/** Whether a field class is a site's or a plugin's own, which the comparison knows only by its value. */
	private static function foreign(?string $type): bool
	{
		return (
			$type !== null
				&& class_exists($type)
				&& is_a($type, BaseField::class, true)
				&& !str_starts_with($type, 'Cosray\\Field\\')
		);
	}

	private static function is(?string $type, string $class): bool
	{
		return $type !== null && class_exists($type) && is_a($type, $class, true);
	}

	/**
	 * @param list<array<string, mixed>>|array<mixed> $fields
	 * @return array<string, array<string, mixed>>
	 */
	private static function byName(array $fields): array
	{
		$named = [];

		foreach ($fields as $field) {
			if (is_array($field) && is_string($field['name'] ?? null)) {
				$named[$field['name']] = $field;
			}
		}

		return $named;
	}
}
