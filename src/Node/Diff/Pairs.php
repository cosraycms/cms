<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

/**
 * Matches the items of two lists by their uids, in the order a caller
 * shows them: the later list's order, each removed item after the kept
 * item it followed before. Equal uids in one list are matched in order.
 *
 * @internal
 */
final class Pairs
{
	/**
	 * Index pairs, the first index null for an added item and the second
	 * for a removed one, each with whether a kept item moved.
	 *
	 * @param list<string> $before
	 * @param list<string> $after
	 * @return list<array{?int, ?int, bool}>
	 */
	public static function of(array $before, array $after): array
	{
		$old = self::keys($before);
		$new = self::keys($after);
		$at = array_flip($new);
		$moved = array_flip(Lcs::moved($old, $new));
		$kept = -1;
		$following = [];

		foreach ($old as $i => $key) {
			if (isset($at[$key])) {
				$kept = $i;
			} else {
				$following[$kept][] = $i;
			}
		}

		$index = array_flip($old);
		$pairs = array_map(static fn(int $i): array => [$i, null, false], $following[-1] ?? []);

		foreach ($new as $j => $key) {
			$i = $index[$key] ?? null;
			$pairs[] = [$i, $j, isset($moved[$key])];

			foreach ($i === null ? [] : $following[$i] ?? [] as $removed) {
				$pairs[] = [$removed, null, false];
			}
		}

		return $pairs;
	}

	/**
	 * Keys unique in their list: a uid, with its occurrence where it recurs.
	 *
	 * @param list<string> $uids
	 * @return list<string>
	 */
	private static function keys(array $uids): array
	{
		$seen = [];

		return array_map(static function (string $uid) use (&$seen): string {
			$seen[$uid] = ($seen[$uid] ?? 0) + 1;

			return $seen[$uid] === 1 ? $uid : "{$uid}\0{$seen[$uid]}";
		}, $uids);
	}
}
