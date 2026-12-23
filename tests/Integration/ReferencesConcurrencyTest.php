<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Quma\Database;
use Celema\Quma\Execution;
use Cosray\Actor;
use Cosray\Assets\Library;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Image;
use Cosray\Field\Reference;
use Cosray\Field\Services;
use Cosray\Menus;
use Cosray\Node\Store;
use Cosray\Node\Wrapper;
use Cosray\References\Rebuild;
use Cosray\References\Sync;
use Cosray\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Runs the rebuild in a second process, as locks only show between sessions.
 *
 * @internal
 *
 * @coversNothing
 */
final class ReferencesConcurrencyTest extends IntegrationTestCase
{
	private const string TYPE = 'test-draft-page';

	protected bool $useTransactions = false;

	/**
	 * The two nodes link to each other. The rebuild goes by node id, so it
	 * waits either for the saved node's row or, holding the other node, for the
	 * foreign key check of the link to it. The save then writes its own link
	 * while the rebuild holds what it holds.
	 */
	#[TestWith([true], 'the saved node comes first')]
	#[TestWith([false], 'the saved node comes last')]
	public function testRebuildWaitsForASaveAndKeepsWhatItWrote(bool $savedFirst): void
	{
		$name = uniqid('refcon-');
		[$saved, $other, $before, $after] = ["{$name}-saved", "{$name}-other", "{$name}-before", "{$name}-after"];
		$process = null;
		$pipes = [];
		$owners = null;

		try {
			$this->insertAsset($before);
			$this->insertAsset($after);
			$type = $this->createTestType(self::TYPE);
			$contents = [$saved => $this->content($before, $other), $other => $this->content($before, $saved)];

			foreach ($savedFirst ? $contents : array_reverse($contents) as $uid => $content) {
				$this->db()->transaction(
					fn(): int => $this->createTestNode(['uid' => $uid, 'type' => $type, 'content' => $content]),
				);
			}

			// Without the link, so that the rebuild has to replace the references of both.
			new Sync($this->db())->replace('node', $saved, ['assets' => [$before], 'nodes' => []]);

			$rebuild = function (Execution $execution) use ($name, $before, &$process, &$pipes, &$owners): void {
				if ($process !== null || basename((string) $execution->script) !== 'lockRow.sql') {
					return;
				}

				$process = $this->rebuild($name, $pipes);
				$observer = new Database($this->conn());
				$this->assertTrue($this->waits($observer, $name), 'The rebuild must wait for the save.');
				$owners = new Library($observer, $this->config())->delete($before);
			};
			$this->save(new Database($this->conn()->onExecute($rebuild)), $saved, $this->content($after, $other));

			$this->assertIsResource($process);
			$error = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
			$exit = proc_close($process);
			$process = null;

			$this->assertSame(0, $exit, $error);
			// Halfway through the rebuild, the file was still known to be in use.
			$this->assertSame([$saved], array_column($owners ?? [], 'ownerUid'));
			$this->assertSame([$after, $other], $this->references($saved));
			$this->assertSame([$before, $saved], $this->references($other));
		} finally {
			if (is_resource($process)) {
				proc_terminate($process);
				proc_close($process);
			}

			$this->cleanUp($name);
		}
	}

	public function testNoSaveSlipsInBetweenReadingAnOwnerAndReplacingItsReferences(): void
	{
		$name = uniqid('refcon-');
		$observer = new Database($this->conn());
		$owners = [
			'lockNode.sql' => "cms.nodes WHERE uid = '{$name}-node'",
			'lockUser.sql' => 'cms.users WHERE usr = 1',
			'lockMenuItem.sql' => "cms.menu_items WHERE item = '{$name}-item'",
		];
		$held = [];

		try {
			$type = $this->createTestType(self::TYPE);
			$this->db()->transaction(
				fn(): int => $this->createTestNode(['uid' => "{$name}-node", 'type' => $type]),
			);
			$menus = new Menus($this->db());
			$menus->create($name, ['zxx' => 'Test menu']);
			$menus->add($name, ['type' => 'url'], item: "{$name}-item");

			// References that none of the owners hold, so that the rebuild has to replace them.
			$this->insertAsset("{$name}-stale");
			$sync = new Sync($this->db());
			$user = $this->db()->execute('SELECT uid FROM cms.users WHERE usr = 1')->one()['uid'];

			foreach (['node' => "{$name}-node", 'user' => $user, 'menu' => "{$name}-item"] as $type => $uid) {
				$sync->replace($type, $uid, ['assets' => ["{$name}-stale"], 'nodes' => []]);
			}

			$conn = $this->conn()->onExecute(
				static function (Execution $execution) use ($observer, $owners, &$held): void {
					$script = basename((string) $execution->script);
					$owner = $owners[$script] ?? null;

					// The lock an UPDATE of the row takes; no row means it would have to wait.
					if (
						$owner !== null
						&& $observer->execute("SELECT 1 FROM {$owner} FOR NO KEY UPDATE SKIP LOCKED")->first() === null
					) {
						$held[] = $script;
					}
				},
			);
			new Rebuild(new Database($conn))->run();

			$this->assertSame(array_keys($owners), $held);
		} finally {
			$this->cleanUp($name);
		}
	}

	/**
	 * @param array<mixed> $pipes
	 * @return resource
	 */
	private function rebuild(string $name, array &$pipes): mixed
	{
		$process = proc_open(
			[PHP_BINARY, self::root() . '/tests/Fixtures/references-rebuild.php', $name],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			env_vars: [...getenv(), 'COSRAY_REFERENCES_DSN' => self::databaseDsn()],
		);
		$this->assertIsResource($process);

		return $process;
	}

	/** @param array<string, mixed> $content */
	private function save(Database $db, string $uid, array $content): void
	{
		$context = new Context($db, $this->request(), $this->config(), $this->container(), $this->factory());
		$services = Services::withDefaults();
		$cms = new Cms($context, $services);
		$node = $cms->node->byUid($uid, published: null);
		$this->assertNotNull($node);

		Store::of($context, $cms, $services->types)->save(
			Wrapper::unwrap($node),
			['uid' => $uid, 'published' => true, 'hidden' => false, 'locked' => false, 'content' => $content],
			$context->locales(),
			Actor::system(),
		);
	}

	/** @return array<string, mixed> */
	private function content(string $asset, string $node): array
	{
		return [
			'image' => ['type' => Image::class, 'value' => ['zxx' => [['uid' => $asset]]]],
			'related' => ['type' => Reference::class, 'value' => ['zxx' => [['uid' => $node]]]],
		];
	}

	private function waits(Database $observer, string $name): bool
	{
		$deadline = microtime(true) + 10;

		while (microtime(true) < $deadline) {
			$waiting = $observer->execute(
				"SELECT EXISTS (
					SELECT FROM pg_stat_activity
					WHERE datname = current_database() AND application_name = :name AND wait_event_type = 'Lock'
				) AS waiting",
				['name' => $name],
			)->one()['waiting'];

			if ($waiting) {
				return true;
			}

			usleep(10_000);
		}

		return false;
	}

	/** @return list<string> the assets and nodes the node references, in this order */
	private function references(string $uid): array
	{
		return array_column(
			$this->db()->execute(
				"SELECT asset_uid AS uid, 1 AS kind FROM cms.asset_references
					WHERE owner_type = 'node' AND owner_uid = :uid
				UNION ALL
				SELECT target_uid, 2 FROM cms.node_references
					WHERE owner_type = 'node' AND owner_uid = :uid
				ORDER BY kind, uid",
				['uid' => $uid],
			)->all(),
			'uid',
		);
	}

	private function insertAsset(string $uid): void
	{
		$this->db()->execute(
			"INSERT INTO cms.assets (uid, disk, key, filename, creator)
			VALUES (:uid, 'local', :key, 'test.png', 1)",
			['uid' => $uid, 'key' => "re/{$uid}/test.png"],
		)->run();
	}

	private function cleanUp(string $name): void
	{
		$nodes = "SELECT node FROM cms.nodes WHERE uid LIKE '{$name}-%'";

		foreach ([
			"DELETE FROM cms.full_text WHERE node IN ({$nodes})",
			"DELETE FROM cms.url_paths WHERE node IN ({$nodes})",
			"DELETE FROM cms.asset_references WHERE owner_uid LIKE '{$name}-%' OR asset_uid LIKE '{$name}-%'",
			"DELETE FROM cms.node_references WHERE owner_uid LIKE '{$name}-%'",
			"DELETE FROM cms.nodes WHERE uid LIKE '{$name}-%'",
			"DELETE FROM cms.assets WHERE uid LIKE '{$name}-%'",
			"DELETE FROM cms.menu_items WHERE menu = '{$name}'",
			"DELETE FROM cms.menus WHERE menu = '{$name}'",
			"DELETE FROM cms.types WHERE handle = '" . self::TYPE . "'",
		] as $sql) {
			$this->db()->execute($sql)->run();
		}
	}
}
