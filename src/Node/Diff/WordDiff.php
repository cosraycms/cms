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
 * changed tokens multiply to more than LIMIT, about 700 tokens or 350
 * words changed on each side, are not compared: the result is null, and
 * a caller reports the text as replaced whole.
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
		$steps = Lcs::align($before, $after);

		if ($steps === null) {
			return null;
		}

		$ops = [];

		foreach ($steps as [$i, $j]) {
			if ($i !== null) {
				$ops[] = [$j === null ? Segment::REMOVED : Segment::EQUAL, $before[$i]];
			} elseif ($j !== null) {
				$ops[] = [Segment::ADDED, $after[$j]];
			}
		}

		return self::segments($ops);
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
