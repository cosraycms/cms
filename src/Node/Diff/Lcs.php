<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * Aligns two sequences of strings by a longest common subsequence: each
 * step is a pair of indexes, both set where the sequences share an item,
 * one null where an item is only in the first or only in the second.
 * Removals come before additions where both meet.
 *
 * The alignment is quadratic. Past a common start and end, sequences
 * whose remaining items multiply to more than WordDiff::LIMIT are not
 * aligned: the result is null.
 *
 * @internal
 */
final class Lcs
{
	/**
	 * @param list<string> $before
	 * @param list<string> $after
	 * @return ?list<array{?int, ?int}>
	 */
	public static function align(array $before, array $after): ?array
	{
		$n = count($before);
		$m = count($after);
		$start = 0;

		while ($start < $n && $start < $m && $before[$start] === $after[$start]) {
			$start++;
		}

		$end = 0;

		while ($end < ($n - $start) && $end < ($m - $start) && $before[$n - 1 - $end] === $after[$m - 1 - $end]) {
			$end++;
		}

		$rows = $n - $start - $end;
		$columns = $m - $start - $end;

		if (($rows * $columns) > WordDiff::LIMIT) {
			return null;
		}

		$steps = [];

		for ($k = 0; $k < $start; $k++) {
			$steps[] = [$k, $k];
		}

		$width = $columns + 1;
		// Lengths of the common subsequences of the suffixes, row by row in one flat array.
		$table = array_fill(0, ($rows + 1) * $width, 0);

		for ($i = $rows - 1; $i >= 0; $i--) {
			for ($j = $columns - 1; $j >= 0; $j--) {
				$table[($i * $width) + $j] = $before[$start + $i] === $after[$start + $j]
					? $table[(($i + 1) * $width) + $j + 1] + 1
					: max($table[(($i + 1) * $width) + $j], $table[($i * $width) + $j + 1]);
			}
		}

		$i = 0;
		$j = 0;

		while ($i < $rows || $j < $columns) {
			if ($i < $rows && $j < $columns && $before[$start + $i] === $after[$start + $j]) {
				$steps[] = [$start + $i++, $start + $j++];
			} elseif (
				$j >= $columns
				|| $i < $rows
				&& $table[(($i + 1) * $width) + $j] >= $table[($i * $width) + $j + 1]
			) {
				$steps[] = [$start + $i++, null];
			} else {
				$steps[] = [null, $start + $j++];
			}
		}

		for ($k = 0; $k < $end; $k++) {
			$steps[] = [$n - $end + $k, $m - $end + $k];
		}

		return $steps;
	}

	/**
	 * The items both sequences hold that the alignment does not keep in
	 * order: what moved. Each item is unique in its sequence.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 * @return list<string>
	 */
	public static function moved(array $before, array $after): array
	{
		$kept = array_values(array_intersect($before, $after));
		$shared = array_values(array_intersect($after, $before));
		$stay = [];

		foreach (self::align($kept, $shared) ?? [] as [$i, $j]) {
			if ($i !== null && $j !== null) {
				$stay[] = $kept[$i];
			}
		}

		return array_values(array_diff($shared, $stay));
	}
}
