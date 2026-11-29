<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * A rich text document of one locale compared block by block. Blocks
 * equal in content, marks and context are kept by a longest common
 * subsequence; between them, removed and added blocks are paired where
 * they correspond and compared by word. Marks are not compared one by
 * one: a block with the same words and other marks is formatted.
 *
 * @api
 */
final readonly class Document
{
	/** How much of their words two blocks share at least to count as one block changed. */
	private const float SIMILAR = 0.5;

	/** @param list<Part> $parts in reading order */
	public function __construct(
		public array $parts,
	) {}

	/** Null where a value is neither a document nor null. */
	public static function of(mixed $before, mixed $after): ?self
	{
		if ($before !== null && !is_array($before) || $after !== null && !is_array($after)) {
			return null;
		}

		$old = $before === null ? [] : Leaf::all($before);
		$new = $after === null ? [] : Leaf::all($after);
		$steps = Lcs::align(
			array_map(static fn(Leaf $leaf): string => $leaf->key, $old),
			array_map(static fn(Leaf $leaf): string => $leaf->key, $new),
		);

		if ($steps === null) {
			return new self(self::gap($old, $new, pair: false));
		}

		$parts = [];
		$removed = [];
		$added = [];

		foreach ($steps as [$i, $j]) {
			if ($i !== null && $j !== null) {
				array_push($parts, ...self::gap($removed, $added));
				$parts[] = self::part(Part::UNCHANGED, $new[$j]);
				$removed = [];
				$added = [];
			} elseif ($i !== null) {
				$removed[] = $old[$i];
			} elseif ($j !== null) {
				$added[] = $new[$j];
			}
		}

		array_push($parts, ...self::gap($removed, $added));

		return new self($parts);
	}

	/**
	 * The blocks between two unchanged ones: pairs of corresponding blocks
	 * changed, the rest removed before added.
	 *
	 * @param list<Leaf> $removed
	 * @param list<Leaf> $added
	 * @return list<Part>
	 */
	private static function gap(array $removed, array $added, bool $pair = true): array
	{
		$pairs = [];

		if ($pair && count($removed) === count($added)) {
			$pairs = array_keys($removed);
		} elseif ($pair) {
			$next = 0;

			foreach ($removed as $i => $leaf) {
				for ($j = $next; $j < count($added); $j++) {
					if (self::similarity($leaf, $added[$j]) >= self::SIMILAR) {
						$pairs[$i] = $j;
						$next = $j + 1;

						break;
					}
				}
			}
		}

		$parts = [];
		$i = 0;
		$j = 0;

		foreach ($pairs as $from => $to) {
			for (; $i < $from; $i++) {
				$parts[] = self::part(Part::REMOVED, $removed[$i]);
			}

			for (; $j < $to; $j++) {
				$parts[] = self::part(Part::ADDED, $added[$j]);
			}

			$parts[] = self::changed($removed[$i++], $added[$j++]);
		}

		for (; $i < count($removed); $i++) {
			$parts[] = self::part(Part::REMOVED, $removed[$i]);
		}

		for (; $j < count($added); $j++) {
			$parts[] = self::part(Part::ADDED, $added[$j]);
		}

		return $parts;
	}

	private static function part(string $kind, Leaf $leaf): Part
	{
		[$before, $after] = match ($kind) {
			Part::ADDED => [[], $leaf->tokens],
			Part::REMOVED => [$leaf->tokens, []],
			default => [$leaf->tokens, $leaf->tokens],
		};

		return new Part(
			$kind,
			$leaf->type,
			$leaf->level,
			$leaf->context,
			$kind === Part::ADDED ? null : $leaf->text,
			$kind === Part::REMOVED ? null : $leaf->text,
			WordDiff::compare($before, $after) ?? [],
		);
	}

	private static function changed(Leaf $before, Leaf $after): Part
	{
		if ($before->tokens === $after->tokens) {
			return new Part(
				Part::FORMATTED,
				$after->type,
				$after->level,
				$after->context,
				$before->text,
				$after->text,
				WordDiff::compare($after->tokens, $after->tokens) ?? [],
			);
		}

		$segments = WordDiff::compare($before->tokens, $after->tokens);

		return new Part(
			Part::CHANGED,
			$after->type,
			$after->level,
			$after->context,
			$before->text,
			$after->text,
			$segments ?? [
				...(WordDiff::compare($before->tokens, []) ?? []),
				...(WordDiff::compare([], $after->tokens) ?? []),
			],
			whole: $segments === null,
		);
	}

	/** The share of their words two blocks have in common. */
	private static function similarity(Leaf $before, Leaf $after): float
	{
		$total = count($before->tokens) + count($after->tokens);

		if ($total === 0) {
			return 1.0;
		}

		$steps = Lcs::align($before->tokens, $after->tokens) ?? [];
		$shared = count(array_filter($steps, static fn(array $step): bool => $step[0] !== null && $step[1] !== null));

		return (2 * $shared) / $total;
	}
}
