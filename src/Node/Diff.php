<?php

declare(strict_types=1);

namespace Cosray\Node;

use Cosray\Field;
use Cosray\Node\Diff\Document;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Node\History\Change;
use Throwable;

/**
 * Compares two states of a node, each its content and its settings, the
 * handle and URL paths, as a revision or a user's unsaved edits hold
 * them. Stored values name their field class, so the comparison needs
 * nothing besides the two states; it resolves nothing either: uids,
 * stored option values and field names come back as they are. A field
 * class it does not know, or a value of an unexpected shape, is compared
 * by the shape of its value, and at worst as values before and after.
 * It checks no permissions.
 *
 * @api
 */
final class Diff
{
	/** Keys of a locale map: a language tag, `zxx` among them. */
	private const string LOCALE = '/^[a-z]{2,3}(?:[-_][A-Za-z0-9]{1,8})*$/';

	/**
	 * The fields that differ between two states, keyed by field, with
	 * History::HANDLE and History::PATHS. A state is an array with
	 * `content` and `settings`; a handle or paths missing from either
	 * state, as from revisions older than the history, count as unchanged.
	 * Without `$detail`, a change names only its field and kind.
	 *
	 * @param array<mixed> $before
	 * @param array<mixed> $after
	 * @return array<string, Change>
	 */
	public function states(array $before, array $after, bool $detail = true): array
	{
		$changes = $this->content(self::map($before['content'] ?? null), self::map($after['content'] ?? null), $detail);
		$from = self::map($before['settings'] ?? null);
		$to = self::map($after['settings'] ?? null);

		foreach ([History::HANDLE => 'handle', History::PATHS => 'paths'] as $marker => $key) {
			if (!array_key_exists($key, $from) || !array_key_exists($key, $to)) {
				continue;
			}

			$kind = self::kind($from[$key], $to[$key]);

			if ($kind === null) {
				continue;
			}

			$locales = match (true) {
				!$detail => [],
				$key === 'handle' => [Field\Field::NEUTRAL_LOCALE => new Values($from[$key], $to[$key])],
				default => self::split($from[$key], $to[$key]),
			};
			$changes[$marker] = new Change($marker, $kind, locales: $locales);
		}

		return $changes;
	}

	/**
	 * The fields that differ between two contents, as `states()` compares
	 * them, such as the fields of a block or entry row.
	 *
	 * @param array<mixed> $before
	 * @param array<mixed> $after
	 * @return array<string, Change>
	 */
	public function content(array $before, array $after, bool $detail = true): array
	{
		$changes = [];

		foreach (array_keys($after + $before) as $field) {
			$field = (string) $field;
			$kind = self::kind($before[$field] ?? null, $after[$field] ?? null);

			if ($kind !== null) {
				$changes[$field] = $detail
					? $this->field($field, $kind, $before[$field] ?? null, $after[$field] ?? null)
					: new Change($field, $kind);
			}
		}

		return $changes;
	}

	/** Whether two values differ, and how, as far as an editor can tell them apart. */
	private static function kind(mixed $before, mixed $after): ?string
	{
		$before = Essence::of($before);
		$after = Essence::of($after);

		return match (true) {
			$before === $after => null,
			$before === null => Change::ADDED,
			$after === null => Change::REMOVED,
			default => Change::CHANGED,
		};
	}

	private function field(string $name, string $kind, mixed $before, mixed $after): Change
	{
		$from = is_array($before) ? $before : [];
		$to = is_array($after) ? $after : [];
		$type = self::type($to) ?? self::type($from);
		$old = self::values($before);
		$new = self::values($after);
		$locales = [];

		foreach (array_keys($new + $old) as $locale) {
			$locale = (string) $locale;

			if (Essence::same($old[$locale] ?? null, $new[$locale] ?? null)) {
				continue;
			}

			try {
				$locales[$locale] = $this->locale($type, $old[$locale] ?? null, $new[$locale] ?? null);
			} catch (Throwable) {
				// A comparison is a view of history: stored data it cannot read shows as it is.
				$locales[$locale] = new Values($old[$locale] ?? null, $new[$locale] ?? null);
			}
		}

		return new Change($name, $kind, $type, $locales, self::meta($from['meta'] ?? null, $to['meta'] ?? null));
	}

	private function locale(?string $type, mixed $before, mixed $after): Values|Words|Document
	{
		if (self::is($type, Field\RichText::class)) {
			// Legacy HTML from before the structured format is a string.
			return (
				Document::of($before, $after)
					?? self::words($before, $after)
					?? new Values($before, $after)
			);
		}

		if (self::is($type, Field\Text::class)) {
			return self::words($before, $after) ?? new Values($before, $after);
		}

		return new Values($before, $after);
	}

	/** Whether the stored field class is the given one or extends it, as a site's or plugin's may. */
	private static function is(?string $type, string $class): bool
	{
		return $type !== null && class_exists($type) && is_a($type, $class, true);
	}

	private static function words(mixed $before, mixed $after): ?Words
	{
		return self::text($before) && self::text($after) ? Words::of($before, $after) : null;
	}

	/** @phpstan-assert-if-true ?string $value */
	private static function text(mixed $value): bool
	{
		return $value === null || is_string($value);
	}

	/**
	 * A field's values by locale. A value that is not kept by locale, as in
	 * malformed data, is neutral.
	 *
	 * @return array<string, mixed>
	 */
	private static function values(mixed $field): array
	{
		if (!is_array($field) || !array_key_exists('value', $field)) {
			return $field === null ? [] : [Field\Field::NEUTRAL_LOCALE => $field];
		}

		$value = $field['value'];

		return self::locales($value) ? $value : [Field\Field::NEUTRAL_LOCALE => $value];
	}

	/**
	 * The values of a field's or item's own data that differ, by name and
	 * locale; a value not kept by locale is neutral.
	 *
	 * @return array<string, array<string, Values>>
	 */
	private static function meta(mixed $before, mixed $after): array
	{
		$from = self::map($before);
		$to = self::map($after);
		$meta = [];

		foreach (array_keys($to + $from) as $name) {
			$split = self::split($from[$name] ?? null, $to[$name] ?? null);

			if ($split !== []) {
				$meta[(string) $name] = $split;
			}
		}

		return $meta;
	}

	/**
	 * Two values by locale where both are kept by locale, else as one
	 * neutral value; only what differs.
	 *
	 * @return array<string, Values>
	 */
	private static function split(mixed $before, mixed $after): array
	{
		if (Essence::same($before, $after)) {
			return [];
		}

		if ($before !== null && !self::locales($before) || $after !== null && !self::locales($after)) {
			return [Field\Field::NEUTRAL_LOCALE => new Values($before, $after)];
		}

		$from = self::map($before);
		$to = self::map($after);
		$split = [];

		foreach (array_keys($to + $from) as $locale) {
			if (!Essence::same($from[$locale] ?? null, $to[$locale] ?? null)) {
				$split[(string) $locale] = new Values($from[$locale] ?? null, $to[$locale] ?? null);
			}
		}

		return $split;
	}

	/** @phpstan-assert-if-true array<string, mixed> $value */
	private static function locales(mixed $value): bool
	{
		return (
			is_array($value)
				&& $value !== []
				&& array_all(
					array_keys($value),
					static fn(int|string $key): bool => is_string($key) && preg_match(self::LOCALE, $key) === 1,
				)
		);
	}

	/** @param array<mixed> $field */
	private static function type(array $field): ?string
	{
		return is_string($field['type'] ?? null) ? $field['type'] : null;
	}

	/** @return array<mixed> */
	private static function map(mixed $value): array
	{
		return is_array($value) ? $value : [];
	}
}
