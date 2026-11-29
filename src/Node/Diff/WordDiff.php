<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * Compares two texts word by word. A token is a run of letters, marks and
 * digits, a run of whitespace, or any other single character, so the
 * tokens of a text join to it again. A longest common subsequence of the
 * tokens is kept; the rest is removed or added. Adjacent segments of one
 * kind are merged, and a change keeps its removed words before its added
 * ones, a lone space between two changes going into both.
 *
 * The comparison is quadratic. Past a common start and end, texts whose
 * changed tokens multiply to more than LIMIT are not compared: the result
 * is null, and a caller reports the text as replaced whole.
 *
 * @internal
 */
final class WordDiff
{
	public const int LIMIT = 500_000;

	/** An equal space between two changes, which goes into both. */
	private const string BOTH = 'both';

	/** A token that stands for an inline image, followed by its asset uid. */
	public const string OBJECT = "\u{FFFC}";

	/** @return list<string> */
	public static function tokens(string $text): array
	{
		if ($text === '') {
			return [];
		}

		// Text that is not valid UTF-8 stays one token rather than failing.
		return preg_match_all('/\s+|[\p{L}\p{M}\p{N}]+|./su', $text, $matches) ? $matches[0] : [$text];
	}

	/** @return ?list<Segment> */
	public static function texts(string $before, string $after): ?array
	{
		return self::compare(self::tokens($before), self::tokens($after));
	}

	/**
	 * Compares two lists of tokens. A token starting with OBJECT is an
	 * inline image: a segment of its own with the uid that follows.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 * @return ?list<Segment>
	 */
	public static function compare(array $before, array $after): ?array
	{
		$start = 0;
		$max = min(count($before), count($after));

		while ($start < $max && $before[$start] === $after[$start]) {
			$start++;
		}

		$end = 0;

		while (
			$end < ($max - $start)
			&& $before[count($before) - 1 - $end] === $after[count($after) - 1 - $end]
		) {
			$end++;
		}

		$old = array_slice($before, $start, count($before) - $start - $end);
		$new = array_slice($after, $start, count($after) - $start - $end);

		if ((count($old) * count($new)) > self::LIMIT) {
			return null;
		}

		$ops = [
			...array_map(static fn(string $word): array => [Segment::EQUAL, $word], array_slice($before, 0, $start)),
			...self::lcs($old, $new),
			...array_map(
				static fn(string $word): array => [Segment::EQUAL, $word],
				array_slice($before, count($before) - $end),
			),
		];

		return self::segments($ops);
	}

	/**
	 * @param list<string> $old
	 * @param list<string> $new
	 * @return list<array{string, string}>
	 */
	private static function lcs(array $old, array $new): array
	{
		$n = count($old);
		$m = count($new);
		$width = $m + 1;
		// Lengths of the common subsequences of the suffixes, row by row in one flat array.
		$table = array_fill(0, ($n + 1) * $width, 0);

		for ($i = $n - 1; $i >= 0; $i--) {
			for ($j = $m - 1; $j >= 0; $j--) {
				$table[($i * $width) + $j] = $old[$i] === $new[$j]
					? $table[(($i + 1) * $width) + $j + 1] + 1
					: max($table[(($i + 1) * $width) + $j], $table[($i * $width) + $j + 1]);
			}
		}

		$ops = [];
		$i = 0;
		$j = 0;

		while ($i < $n && $j < $m) {
			if ($old[$i] === $new[$j]) {
				$ops[] = [Segment::EQUAL, $old[$i++]];
				$j++;
			} elseif ($table[(($i + 1) * $width) + $j] >= $table[($i * $width) + $j + 1]) {
				$ops[] = [Segment::REMOVED, $old[$i++]];
			} else {
				$ops[] = [Segment::ADDED, $new[$j++]];
			}
		}

		while ($i < $n) {
			$ops[] = [Segment::REMOVED, $old[$i++]];
		}

		while ($j < $m) {
			$ops[] = [Segment::ADDED, $new[$j++]];
		}

		return $ops;
	}

	/**
	 * @param list<array{string, string}> $ops
	 * @return list<Segment>
	 */
	private static function segments(array $ops): array
	{
		$count = count($ops);

		// A lone space between two changes belongs to both, so the change reads as one.
		foreach ($ops as $index => [$kind, $token]) {
			if (
				$kind === Segment::EQUAL
				&& trim($token) === ''
				&& $index > 0
				&& $index < ($count - 1)
				&& $ops[$index - 1][0] !== Segment::EQUAL
				&& $ops[$index + 1][0] !== Segment::EQUAL
			) {
				$ops[$index] = [self::BOTH, $token];
			}
		}

		$segments = [];
		$equal = [];
		$removed = [];
		$added = [];

		foreach ($ops as [$kind, $token]) {
			if ($kind === Segment::EQUAL) {
				self::flush($segments, Segment::REMOVED, $removed);
				self::flush($segments, Segment::ADDED, $added);
				$equal[] = $token;

				continue;
			}

			self::flush($segments, Segment::EQUAL, $equal);

			if ($kind !== Segment::ADDED) {
				$removed[] = $token;
			}

			if ($kind !== Segment::REMOVED) {
				$added[] = $token;
			}
		}

		self::flush($segments, Segment::EQUAL, $equal);
		self::flush($segments, Segment::REMOVED, $removed);
		self::flush($segments, Segment::ADDED, $added);

		return $segments;
	}

	/**
	 * Appends the tokens as segments of the kind and empties them.
	 *
	 * @param list<Segment> $segments
	 * @param list<string> $tokens
	 */
	private static function flush(array &$segments, string $kind, array &$tokens): void
	{
		if ($tokens === []) {
			return;
		}

		foreach (self::merge($kind, $tokens) as $segment) {
			$segments[] = $segment;
		}

		$tokens = [];
	}

	/**
	 * @param list<string> $tokens
	 * @return list<Segment>
	 */
	private static function merge(string $kind, array $tokens): array
	{
		$segments = [];
		$text = '';

		foreach ($tokens as $token) {
			if (str_starts_with($token, self::OBJECT)) {
				if ($text !== '') {
					$segments[] = new Segment($kind, $text);
					$text = '';
				}

				$segments[] = new Segment($kind, '', substr($token, strlen(self::OBJECT)));

				continue;
			}

			$text .= $token;
		}

		if ($text !== '') {
			$segments[] = new Segment($kind, $text);
		}

		return $segments;
	}
}
