<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

use Cosray\Field\Field;
use Cosray\Node\Essence;

/**
 * Splits values that differ by the locales they are kept by. A value
 * that is no locale map is neutral, `zxx`.
 *
 * @internal
 */
final class ByLocale
{
	/** Keys of a locale map: a language tag, `zxx` among them. */
	private const string LOCALE = '/^[a-z]{2,3}(?:[-_][A-Za-z0-9]{1,8})*$/';

	/**
	 * The values of a field's, item's or row's own data that differ, by
	 * name and locale.
	 *
	 * @return array<string, array<string, Values>>
	 */
	public static function meta(mixed $before, mixed $after): array
	{
		$from = is_array($before) ? $before : [];
		$to = is_array($after) ? $after : [];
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
	public static function split(mixed $before, mixed $after): array
	{
		if (Essence::same($before, $after)) {
			return [];
		}

		if ($before !== null && !self::is($before) || $after !== null && !self::is($after)) {
			return [Field::NEUTRAL_LOCALE => new Values($before, $after)];
		}

		$from = $before ?? [];
		$to = $after ?? [];
		$split = [];

		foreach (array_keys($to + $from) as $locale) {
			if (!Essence::same($from[$locale] ?? null, $to[$locale] ?? null)) {
				$split[$locale] = new Values($from[$locale] ?? null, $to[$locale] ?? null);
			}
		}

		return $split;
	}

	/**
	 * Whether a value is a map by locale.
	 *
	 * @phpstan-assert-if-true array<string, mixed> $value
	 */
	public static function is(mixed $value): bool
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
}
