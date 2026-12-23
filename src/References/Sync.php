<?php

declare(strict_types=1);

namespace Cosray\References;

use Celema\Quma\Database;

/**
 * Keeps the derived reference indexes (`asset_references`,
 * `node_references`) in step with an owner's content: full replace per
 * owner, no diffing. Inserts join against the target tables, so
 * dangling uids are skipped instead of tripping the FK.
 */
final class Sync
{
	public function __construct(
		private readonly Database $db,
	) {}

	/**
	 * Replaces the owner's references in one step, so that no other session
	 * sees the owner without them.
	 *
	 * @param array{assets: list<string>, nodes: list<string>} $refs
	 * @return array{assets: int, nodes: int} how many were stored; dangling ones are not
	 */
	public function replace(string $ownerType, string $ownerUid, array $refs): array
	{
		return $this->db->transaction(function () use ($ownerType, $ownerUid, $refs): array {
			$this->remove($ownerType, $ownerUid);
			$owner = ['ownerType' => $ownerType, 'ownerUid' => $ownerUid];
			$references = $this->db->references;

			return [
				'assets' => $refs['assets'] === []
					? 0
					: $references->insertAssets([...$owner, 'uids' => $refs['assets']])->len(),
				'nodes' => $refs['nodes'] === []
					? 0
					: $references->insertNodes([...$owner, 'uids' => $refs['nodes']])->len(),
			];
		});
	}

	public function remove(string $ownerType, string $ownerUid): void
	{
		$this->db->references->deleteOwner([
			'ownerType' => $ownerType,
			'ownerUid' => $ownerUid,
		])->run();
	}
}
