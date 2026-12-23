<?php

declare(strict_types=1);

namespace Cosray\References;

use Celema\Quma\Database;
use Celema\Quma\Query;
use Closure;
use Generator;

/**
 * Rebuilds both reference indexes from the stored content: all live
 * nodes, their working copies, every user's fields, and every menu
 * item's references (image icons, asset links, and the node a `node` or
 * `children` item points at).
 * Everything in the indexes is derived, so a rebuild is always safe; it
 * is the recovery path after restores, imports, or content migrations.
 *
 * Other sessions can rely on the indexes meanwhile, as deleting an asset
 * does: only owners whose references are wrong are touched, each in a
 * short transaction of its own, and those of owners that are gone are
 * dropped last. The transaction locks the owner's row before it reads the
 * content again, so it cannot overwrite a concurrent save with what the
 * owner held earlier.
 *
 * @phpstan-type Refs = array{assets: list<string>, nodes: list<string>}
 * @phpstan-type Counts = array{owners: int, assets: int, nodes: int, skipped: int}
 */
final class Rebuild
{
	private readonly Scanner $scanner;
	private readonly Sync $sync;

	public function __construct(
		private readonly Database $db,
	) {
		$this->scanner = new Scanner();
		$this->sync = new Sync($db);
	}

	/** @return Counts */
	public function run(): array
	{
		$total = ['owners' => 0, 'assets' => 0, 'nodes' => 0, 'skipped' => 0];
		$references = $this->db->references;
		$sources = [
			$this->rebuild($references->nodes(...), $references->lockNode(...), $this->node(...), 0),
			$this->rebuild($references->users(...), $references->lockUser(...), $this->user(...), 0),
			$this->rebuild($references->menuItems(...), $references->lockMenuItem(...), $this->menuItem(...), ''),
		];

		foreach ($sources as $source) {
			foreach ($source as $counts) {
				$total['owners'] += $counts['owners'];
				$total['assets'] += $counts['assets'];
				$total['nodes'] += $counts['nodes'];
				$total['skipped'] += $counts['skipped'];
			}
		}

		$references->deleteOrphans()->run();

		return $total;
	}

	/**
	 * @param Closure(array<string, int|string>): Query $read a batch of rows `after` a key, or the row of one `key`
	 * @param Closure(array<string, int|string>): Query $lock
	 * @param Closure(array<string, ?string>): array<string, Refs> $refs what a row references, by owner type
	 * @return Generator<int, Counts> for each owner
	 */
	private function rebuild(Closure $read, Closure $lock, Closure $refs, int|string $after): Generator
	{
		while ($rows = $read(['after' => $after])->all()) {
			$found = array_map($refs, $rows);
			$indexed = $this->indexed(array_keys($found[0]), array_column($rows, 'uid'));

			foreach ($rows as $i => $row) {
				$after = $row['key'];

				if ($this->matches($found[$i], $indexed[$row['uid']] ?? [])) {
					foreach ($found[$i] as $owner) {
						yield $this->counts($owner, count($owner['assets']), count($owner['nodes']));
					}

					continue;
				}

				yield from $this->db->transaction(function () use ($read, $lock, $refs, $after): array {
					$lock(['key' => $after])->run();
					// Null for an owner deleted since the batch was read.
					$row = $read(['key' => $after])->first();

					return $row === null ? [] : $this->replace($row['uid'], $refs($row));
				});
			}
		}
	}

	/**
	 * What the indexes hold for the given owners, by uid and owner type.
	 *
	 * @param list<string> $types
	 * @param list<string> $uids
	 * @return array<string, array<string, array<string, list<string>>>>
	 */
	private function indexed(array $types, array $uids): array
	{
		$indexed = [];

		foreach ($this->db->references->indexed(['types' => $types, 'uids' => $uids])->all() as $row) {
			$indexed[$row['ownerUid']][$row['ownerType']][$row['kind']][] = $row['uid'];
		}

		return $indexed;
	}

	/**
	 * @param array<string, Refs> $found
	 * @param array<string, array<string, list<string>>> $indexed
	 */
	private function matches(array $found, array $indexed): bool
	{
		foreach ($found as $type => $refs) {
			foreach ($refs as $kind => $uids) {
				$stored = $indexed[$type][$kind] ?? [];

				// Neither list holds a uid twice.
				if (count($uids) !== count($stored) || array_diff($uids, $stored) !== []) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param array<string, Refs> $found
	 * @return list<Counts>
	 */
	private function replace(string $uid, array $found): array
	{
		$counts = [];

		foreach ($found as $type => $refs) {
			$stored = $this->sync->replace($type, $uid, $refs);
			$counts[] = $this->counts($refs, $stored['assets'], $stored['nodes']);
		}

		return $counts;
	}

	/**
	 * @param Refs $refs
	 * @return Counts
	 */
	private function counts(array $refs, int $assets, int $nodes): array
	{
		$found = count($refs['assets']) + count($refs['nodes']);

		return [
			'owners' => $found > 0 ? 1 : 0,
			'assets' => $assets,
			'nodes' => $nodes,
			'skipped' => $found - $assets - $nodes,
		];
	}

	/**
	 * @param array<string, ?string> $row
	 * @return array<string, Refs>
	 */
	private function node(array $row): array
	{
		return ['node' => $this->scan($row['content']), 'draft' => $this->scan($row['draft'])];
	}

	/**
	 * @param array<string, ?string> $row
	 * @return array<string, Refs>
	 */
	private function user(array $row): array
	{
		return ['user' => $this->scan($row['content'])];
	}

	/**
	 * @param array<string, ?string> $row
	 * @return array<string, Refs>
	 */
	private function menuItem(array $row): array
	{
		return ['menu' => [
			'assets' => $this->uids($row['image'], $row['asset']),
			'nodes' => $this->uids($row['node']),
		]];
	}

	/** @return list<string> */
	private function uids(?string ...$uids): array
	{
		return array_values(array_unique(array_filter(
			$uids,
			static fn(?string $uid): bool => $uid !== null && $uid !== '',
		)));
	}

	/** @return Refs */
	private function scan(?string $content): array
	{
		return $this->scanner->scan($content === null ? null : json_decode($content, true));
	}
}
