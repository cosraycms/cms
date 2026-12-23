<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Quma\Exception\ForeignKeyViolation;
use Celema\Quma\Execution;
use Cosray\Assets\Library;
use Cosray\Field\Text;
use Cosray\Menus;
use Cosray\References\Rebuild;
use Cosray\References\Sync;
use Cosray\References\Usage;
use Cosray\Tests\Fixtures\SharedDatabase;
use Cosray\Tests\IntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ReferencesTest extends IntegrationTestCase
{
	public function testReplaceInsertsRowsAndSkipsDanglingUids(): void
	{
		$this->insertAsset('refint-asset-a');
		$this->insertAsset('refint-asset-b');
		$typeId = $this->createTestType('refint-type');
		$this->createTestNode(['uid' => 'refint-target', 'type' => $typeId]);

		$sync = new Sync($this->db());
		$sync->replace('node', 'refint-owner', [
			'assets' => ['refint-asset-a', 'refint-asset-b', 'refint-dangling'],
			'nodes' => ['refint-target', 'refint-ghost'],
		]);

		$this->assertSame(['refint-asset-a', 'refint-asset-b'], $this->assetRefs('refint-owner'));
		$this->assertSame(['refint-target'], $this->nodeRefs('refint-owner'));

		// Full replace: a second sync drops rows that vanished from content.
		$sync->replace('node', 'refint-owner', [
			'assets' => ['refint-asset-b'],
			'nodes' => [],
		]);

		$this->assertSame(['refint-asset-b'], $this->assetRefs('refint-owner'));
		$this->assertSame([], $this->nodeRefs('refint-owner'));

		$sync->remove('node', 'refint-owner');

		$this->assertSame([], $this->assetRefs('refint-owner'));
	}

	public function testNodeDeleteScriptRemovesReferenceRows(): void
	{
		$this->insertAsset('refint-del-asset');
		$typeId = $this->createTestType('refint-del-type');
		$this->createTestNode(['uid' => 'refint-del-node', 'type' => $typeId]);

		new Sync($this->db())->replace('node', 'refint-del-node', [
			'assets' => ['refint-del-asset'],
			'nodes' => [],
		]);

		$this->assertSame(['refint-del-asset'], $this->assetRefs('refint-del-node'));

		$this->db()->nodes->delete(['uid' => 'refint-del-node', 'editor' => 1])->run();

		$this->assertSame([], $this->assetRefs('refint-del-node'));
		$this->assertNotNull(
			$this->db()->execute(
				'SELECT deleted FROM cms.nodes WHERE uid = :uid',
				['uid' => 'refint-del-node'],
			)->one()['deleted'],
		);
	}

	public function testRestrictBlocksDeletingReferencedAssets(): void
	{
		$this->insertAsset('refint-locked');
		new Sync($this->db())->replace('node', 'refint-lock-owner', [
			'assets' => ['refint-locked'],
			'nodes' => [],
		]);

		$this->expectException(ForeignKeyViolation::class);

		$this->db()->assets->delete(['uid' => 'refint-locked'])->run();
	}

	public function testAnAssetReferencedWhileItIsDeletedIsKept(): void
	{
		$this->insertAsset('refint-race');
		$db = $this->db();
		$raced = false;
		// References the asset right after the library found it unused.
		$conn = $this->conn()->onExecute(static function (Execution $execution) use ($db, &$raced): void {
			if ($raced || !str_ends_with((string) $execution->script, '/references/assetUsage.sql')) {
				return;
			}

			$raced = true;
			new Sync($db)->replace('node', 'refint-race-owner', ['assets' => ['refint-race'], 'nodes' => []]);
		});

		$owners = new Library(new SharedDatabase($conn), $this->config())->delete('refint-race');

		$this->assertSame(['refint-race-owner'], array_column($owners ?? [], 'ownerUid'));
		$this->assertNotNull($db->assets->byUid(['uid' => 'refint-race'])->first());
	}

	public function testUsageEnrichesOwnersForDisplay(): void
	{
		$this->insertAsset('refint-used');
		$typeId = $this->createTestType('refint-usage-type');
		$this->createTestNode([
			'uid' => 'refint-usage-node',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['de' => 'Sudhaus']],
			],
		]);
		$this->insertMenuItem('refint-menu-item', 'refint-used', ['de' => 'Hauptmenü']);

		$sync = new Sync($this->db());
		$sync->replace('node', 'refint-usage-node', ['assets' => ['refint-used'], 'nodes' => []]);
		$sync->replace('menu', 'refint-menu-item', ['assets' => ['refint-used'], 'nodes' => []]);

		$usage = new Usage($this->db())->forAsset('refint-used');

		$this->assertCount(2, $usage);
		[$menu, $node] = $usage;
		$this->assertSame('menu', $menu['ownerType']);
		$this->assertSame('refint-menu-item', $menu['ownerUid']);
		$this->assertSame('Hauptmenü', $menu['title']);
		$this->assertNull($menu['nodeType']);
		$this->assertSame('node', $node['ownerType']);
		$this->assertSame('refint-usage-node', $node['ownerUid']);
		$this->assertSame('Sudhaus', $node['title']);
		$this->assertSame('refint-usage-type', $node['nodeType']);
		$this->assertTrue($node['published']);
	}

	public function testUsageForNodeListsBacklinks(): void
	{
		$typeId = $this->createTestType('refint-backlink-type');
		$this->createTestNode(['uid' => 'refint-backlink-target', 'type' => $typeId]);
		$this->createTestNode([
			'uid' => 'refint-backlink-source',
			'type' => $typeId,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['de' => 'Quelle']],
			],
		]);

		new Sync($this->db())->replace('node', 'refint-backlink-source', [
			'assets' => [],
			'nodes' => ['refint-backlink-target'],
		]);

		$usage = new Usage($this->db())->forNode('refint-backlink-target');

		$this->assertCount(1, $usage);
		$this->assertSame('refint-backlink-source', $usage[0]['ownerUid']);
		$this->assertSame('Quelle', $usage[0]['title']);
	}

	public function testUsageForNodeNamesItsMenuOwners(): void
	{
		$typeId = $this->createTestType('refint-menuback-type');
		$this->createTestNode(['uid' => 'refint-menuback-target', 'type' => $typeId]);
		$this->insertAsset('refint-menuback-asset');
		$this->insertMenuItem('refint-menuback-item', 'refint-menuback-asset', ['de' => 'Im Menü']);

		new Sync($this->db())->replace('menu', 'refint-menuback-item', [
			'assets' => [],
			'nodes' => ['refint-menuback-target'],
		]);

		$usage = new Usage($this->db())->forNode('refint-menuback-target');

		$this->assertCount(1, $usage);
		$this->assertSame('menu', $usage[0]['ownerType']);
		// Without the menu join the row would come back with an empty label.
		$this->assertSame('Im Menü', $usage[0]['title']);
	}

	public function testRebuildScansNodesAndMenus(): void
	{
		$this->insertAsset('refint-rb-a');
		$this->insertAsset('refint-rb-b');
		$typeId = $this->createTestType('refint-rb-type');
		$this->createTestNode(['uid' => 'refint-rb-target', 'type' => $typeId]);

		$this->createTestNode([
			'uid' => 'refint-rb-node',
			'type' => $typeId,
			'content' => [
				'hero' => [
					'type' => \Cosray\Field\Image::class,
					'value' => ['zxx' => [['uid' => 'refint-rb-a'], ['uid' => 'refint-rb-gone']]],
				],
				'body' => [
					'type' => \Cosray\Field\RichText::class,
					'format' => 'cosray-richtext',
					'version' => 1,
					'value' => [
						'de' => [
							'type' => 'doc',
							'content' => [[
								'type' => 'paragraph',
								'content' => [[
									'type' => 'text',
									'text' => 'Link',
									'marks' => [['type' => 'link', 'attrs' => ['node' => 'refint-rb-target']]],
								]],
							]],
						],
					],
				],
			],
		]);
		$this->createTestNode([
			'uid' => 'refint-rb-deleted',
			'type' => $typeId,
			'content' => [
				'hero' => [
					'type' => \Cosray\Field\Image::class,
					'value' => ['zxx' => [['uid' => 'refint-rb-b']]],
				],
			],
		]);
		$this->db()->execute(
			'UPDATE cms.nodes SET deleted = now() WHERE uid = :uid',
			['uid' => 'refint-rb-deleted'],
		)->run();
		$this->insertMenuItem('refint-rb-menu', 'refint-rb-b', ['de' => 'Menü']);
		$this->db()->execute(
			"INSERT INTO cms.menu_items (item, menu, position, data)
			VALUES ('refint-rb-asset-item', 'refint-menu', 2, :data::jsonb)",
			['data' => json_encode([
				'type' => 'asset',
				'asset' => 'refint-rb-a',
				'image' => 'refint-rb-b',
				'title' => ['de' => 'Datei'],
			])],
		)->run();
		// A node item with an icon: both indexes hold it, from one owner row.
		$this->db()->execute(
			"INSERT INTO cms.menu_items (item, menu, position, data)
			VALUES ('refint-rb-node-item', 'refint-menu', 3, :data::jsonb)",
			['data' => json_encode([
				'type' => 'node',
				'node' => 'refint-rb-target',
				'image' => 'refint-rb-a',
				'title' => ['de' => 'Seite'],
			])],
		)->run();

		$result = new Rebuild($this->db())->run();

		$this->assertSame(['refint-rb-a'], $this->assetRefs('refint-rb-node'));
		$this->assertSame(['refint-rb-target'], $this->nodeRefs('refint-rb-node'));
		// Soft-deleted nodes are skipped, their asset is only held by the menu.
		$this->assertSame([], $this->assetRefs('refint-rb-deleted'));
		$this->assertSame(
			['refint-rb-b'],
			$this->assetRefs('refint-rb-menu', 'menu'),
		);
		// An asset menu item holds its link target and its icon.
		$this->assertSame(
			['refint-rb-a', 'refint-rb-b'],
			$this->assetRefs('refint-rb-asset-item', 'menu'),
		);
		// The node item keeps both its icon and its link target — merging the
		// two rebuild sources must not let one overwrite the other.
		$this->assertSame(['refint-rb-a'], $this->assetRefs('refint-rb-node-item', 'menu'));
		$this->assertSame(['refint-rb-target'], $this->nodeRefs('refint-rb-node-item', 'menu'));
		$this->assertGreaterThanOrEqual(2, $result['assets']);
		$this->assertGreaterThanOrEqual(1, $result['nodes']);
		$this->assertGreaterThanOrEqual(1, $result['skipped']);
	}

	public function testAnAssetInUseCannotBeDeletedDuringARebuild(): void
	{
		$this->insertAsset('refint-kept');
		$this->insertAsset('refint-kept-stale');
		$typeId = $this->createTestType('refint-kept-type');
		$content = [
			'hero' => [
				'type' => \Cosray\Field\Image::class,
				'value' => ['zxx' => [['uid' => 'refint-kept']]],
			],
		];
		$this->createTestNode(['uid' => 'refint-kept-node', 'type' => $typeId, 'content' => $content]);
		// One reference too many, so that the rebuild has to replace the node's.
		new Sync($this->db())->replace('node', 'refint-kept-node', [
			'assets' => ['refint-kept', 'refint-kept-stale'],
			'nodes' => [],
		]);

		$library = new Library($this->db(), $this->config());
		$owners = [];
		$conn = $this->conn()->onExecute(static function (Execution $execution) use ($library, &$owners): void {
			// Other sessions never see an owner between these, as they share a transaction.
			if (in_array(basename((string) $execution->script), ['deleteOwner.sql', 'insertAssets.sql'], true)) {
				return;
			}

			$owners[] = array_column($library->delete('refint-kept') ?? [], 'ownerUid');
		});

		new Rebuild(new SharedDatabase($conn))->run();

		$this->assertNotSame([], $owners);
		$this->assertSame([['refint-kept-node']], array_values(array_unique($owners, SORT_REGULAR)));
		$this->assertNotNull($this->db()->assets->byUid(['uid' => 'refint-kept'])->first());
		$this->assertSame(['refint-kept'], $this->assetRefs('refint-kept-node'));
	}

	public function testRebuildDropsReferencesOfOwnersThatNoLongerHoldThem(): void
	{
		$this->insertAsset('refint-stale');
		$typeId = $this->createTestType('refint-stale-type');
		$this->createTestNode(['uid' => 'refint-stale-target', 'type' => $typeId]);
		$this->createTestNode(['uid' => 'refint-stale-node', 'type' => $typeId]);
		$this->createTestNode(['uid' => 'refint-stale-deleted', 'type' => $typeId]);
		$this->db()->execute(
			'UPDATE cms.nodes SET deleted = now() WHERE uid = :uid',
			['uid' => 'refint-stale-deleted'],
		)->run();
		$this->insertMenuItem('refint-stale-item', '', ['de' => 'Ohne Bild']);

		$owners = [
			// Still there, but their content references nothing.
			['node', 'refint-stale-node'],
			['draft', 'refint-stale-node'],
			['menu', 'refint-stale-item'],
			// Gone.
			['node', 'refint-stale-deleted'],
			['draft', 'refint-stale-deleted'],
			['node', 'refint-stale-ghost'],
			['user', 'refint-stale-ghost'],
			['menu', 'refint-stale-ghost'],
		];
		$sync = new Sync($this->db());

		foreach ($owners as [$type, $uid]) {
			$sync->replace($type, $uid, ['assets' => ['refint-stale'], 'nodes' => ['refint-stale-target']]);
		}

		new Rebuild($this->db())->run();

		$this->assertSame([], new Usage($this->db())->forAsset('refint-stale'));
		$this->assertSame([], new Usage($this->db())->forNode('refint-stale-target'));
	}

	public function testRebuildKeepsWhatSavingAMenuItemIndexed(): void
	{
		$typeId = $this->createTestType('refint-item-type');
		$this->createTestNode(['uid' => 'refint-item-target', 'type' => $typeId]);
		// A leftover number must not turn into a backlink to this node.
		$this->createTestNode(['uid' => '0', 'type' => $typeId]);
		$menus = new Menus($this->db());
		$menus->create('refint-items', ['zxx' => 'Items']);
		$custom = $menus->add('refint-items', ['type' => 'teaser', 'node' => 'refint-item-target']);
		$number = $menus->add('refint-items', ['type' => 'teaser', 'node' => 0]);

		$this->assertSame(['refint-item-target'], $this->nodeRefs($custom, 'menu'));
		$this->assertSame([], $this->nodeRefs($number, 'menu'));

		new Rebuild($this->db())->run();

		$this->assertSame(['refint-item-target'], $this->nodeRefs($custom, 'menu'));
		$this->assertSame([], $this->nodeRefs($number, 'menu'));
	}

	public function testRebuildTracksReferenceFieldTargets(): void
	{
		$typeId = $this->createTestType('refint-reffield-type');
		$this->createTestNode(['uid' => 'refint-reffield-target', 'type' => $typeId]);
		$this->createTestNode([
			'uid' => 'refint-reffield-source',
			'type' => $typeId,
			'content' => [
				'related' => [
					'type' => \Cosray\Field\Reference::class,
					'value' => [
						'zxx' => [
							['uid' => 'refint-reffield-target'],
							['uid' => 'refint-reffield-gone'],
						],
					],
				],
			],
		]);

		new Rebuild($this->db())->run();

		// The existing target is tracked; the dangling uid is skipped.
		$this->assertSame(['refint-reffield-target'], $this->nodeRefs('refint-reffield-source'));

		$usage = new Usage($this->db())->forNode('refint-reffield-target');
		$this->assertCount(1, $usage);
		$this->assertSame('refint-reffield-source', $usage[0]['ownerUid']);
	}

	/** @return list<string> */
	private function assetRefs(string $ownerUid, string $ownerType = 'node'): array
	{
		return array_column(
			$this->db()->execute(
				'SELECT asset_uid FROM cms.asset_references
				WHERE owner_type = :type AND owner_uid = :uid ORDER BY asset_uid',
				['type' => $ownerType, 'uid' => $ownerUid],
			)->all(),
			'asset_uid',
		);
	}

	/** @return list<string> */
	private function nodeRefs(string $ownerUid, string $ownerType = 'node'): array
	{
		return array_column(
			$this->db()->execute(
				'SELECT target_uid FROM cms.node_references
				WHERE owner_type = :type AND owner_uid = :uid ORDER BY target_uid',
				['type' => $ownerType, 'uid' => $ownerUid],
			)->all(),
			'target_uid',
		);
	}

	private function insertAsset(string $uid): void
	{
		$this->db()->execute(
			"INSERT INTO cms.assets (uid, disk, key, filename, creator)
			VALUES (:uid, 'local', :key, 'test.png', 1)",
			['uid' => $uid, 'key' => substr($uid, 0, 2) . "/{$uid}/test.png"],
		)->run();
	}

	/** @param array<string, string> $title */
	private function insertMenuItem(string $item, string $assetUid, array $title): void
	{
		$this->db()->execute(
			"INSERT INTO cms.menus (menu, description) VALUES ('refint-menu', '{\"zxx\": \"Test menu\"}')
			ON CONFLICT DO NOTHING",
		)->run();
		$this->db()->execute(
			"INSERT INTO cms.menu_items (item, menu, position, data)
			VALUES (:item, 'refint-menu', 1, :data::jsonb)",
			['item' => $item, 'data' => json_encode(['image' => $assetUid, 'title' => $title])],
		)->run();
	}
}
