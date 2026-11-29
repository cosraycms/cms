<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

use Cosray\Node\Diff;
use Cosray\Node\Essence;

/**
 * The block or entry rows of one locale compared row by row. Rows come in
 * the later order, a removed one after the row it followed.
 *
 * @api
 */
final readonly class Rows
{
	/** @param list<Row> $rows */
	public function __construct(
		public array $rows,
	) {}

	/** Null where a value is neither a list of rows with a uid nor null. */
	public static function of(Diff $diff, mixed $before, mixed $after): ?self
	{
		$old = Items::list($before);
		$new = Items::list($after);

		if ($old === null || $new === null) {
			return null;
		}

		$rows = [];

		foreach (Pairs::of(array_column($old, 'uid'), array_column($new, 'uid')) as [$i, $j, $moved]) {
			$rows[] = self::row($diff, $i === null ? null : $old[$i], $j === null ? null : $new[$j], $moved);
		}

		return new self($rows);
	}

	/** Whether a value is a list of rows, each with a uid and fields. */
	public static function fits(mixed $value): bool
	{
		$rows = Items::list($value);

		return $rows !== null && array_all($rows, static fn(array $row): bool => is_array($row['fields'] ?? null));
	}

	/**
	 * @param ?array<mixed> $from
	 * @param ?array<mixed> $to
	 */
	private static function row(Diff $diff, ?array $from, ?array $to, bool $moved): Row
	{
		$fields = $diff->content(self::fields($from), self::fields($to));
		$type = self::type($to) ?? self::type($from) ?? '';
		$uid = (string) ($to['uid'] ?? $from['uid'] ?? '');

		if ($from === null || $to === null) {
			return new Row($uid, $type, $from === null ? Row::ADDED : Row::REMOVED, false, null, null, [], $fields);
		}

		$content = static fn(array $row): array => array_diff_key($row, ['layout' => true]);

		return new Row(
			$uid,
			$type,
			Essence::same($content($from), $content($to)) ? Row::UNCHANGED : Row::CHANGED,
			$moved,
			Essence::same($from['layout'] ?? null, $to['layout'] ?? null)
				? null
				: new Values($from['layout'] ?? null, $to['layout'] ?? null),
			self::type($from) === self::type($to) ? null : new Values(self::type($from), self::type($to)),
			ByLocale::meta($from['meta'] ?? null, $to['meta'] ?? null),
			$fields,
		);
	}

	/**
	 * @param ?array<mixed> $row
	 * @return array<mixed>
	 */
	private static function fields(?array $row): array
	{
		return is_array($row['fields'] ?? null) ? $row['fields'] : [];
	}

	/** @param ?array<mixed> $row */
	private static function type(?array $row): ?string
	{
		return is_string($row['type'] ?? null) ? $row['type'] : null;
	}
}
