<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Quma\Database;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Node\Store;
use Cosray\Node\Wrapper;
use Cosray\Tests\IntegrationTestCase;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeCirclesTest extends IntegrationTestCase
{
	private const string TYPE = 'test-draft-page';

	private string $name;

	protected function setUp(): void
	{
		parent::setUp();
		$this->name = uniqid('circle-');
	}

	#[TestWith(['top'], 'itself')]
	#[TestWith(['middle'], 'its child')]
	#[TestWith(['bottom'], 'a deeper descendant')]
	public function testANodeCannotMoveBelowItself(string $parent): void
	{
		$this->nodes(['top' => null, 'middle' => 'top', 'bottom' => 'middle']);

		try {
			$this->move($this->db(), 'top', $parent);
			$this->fail('The move closes a circle.');
		} catch (HttpBadRequest $e) {
			$this->assertSame(['parent'], $e->payload()['errors'][0]->path);
			$this->assertSame($e->payload()['message'], $e->getMessage());
		}

		$this->assertSame(['bottom' => 'middle', 'middle' => 'top', 'top' => null], $this->parents());
	}

	public function testANodeMovesAnywhereElse(): void
	{
		$this->nodes(['top' => null, 'middle' => 'top', 'bottom' => 'middle', 'other' => null]);

		$this->move($this->db(), 'bottom', 'top');
		$this->move($this->db(), 'middle', 'bottom');
		$this->move($this->db(), 'top', 'other');

		$this->assertSame(
			['bottom' => 'top', 'middle' => 'bottom', 'other' => null, 'top' => 'other'],
			$this->parents(),
		);
	}

	public function testANodeAlreadyInACircleCanBeSavedAndMovedOut(): void
	{
		$this->nodes(['one' => null, 'two' => 'one', 'other' => null]);
		$this->db()->execute(
			"UPDATE cms.nodes SET parent = (SELECT node FROM cms.nodes WHERE uid = '{$this->name}-two')
			WHERE uid = '{$this->name}-one'",
		)->run();

		$this->move($this->db(), 'one', 'two');
		$this->move($this->db(), 'other', 'one');
		$this->move($this->db(), 'one', null);

		$this->assertSame(['one' => null, 'other' => 'one', 'two' => 'one'], $this->parents());
	}

	/** Each move is fine on its own; the second one has to see the first. */
	public function testTwoMovesAtOnceCannotCloseACircleTogether(): void
	{
		// The second session sees only committed nodes.
		$this->db()->discard();
		$process = null;

		try {
			$this->nodes(['one' => null, 'below-one' => 'one', 'two' => null, 'below-two' => 'two']);
			$this->db()->transaction(function () use (&$process, &$pipes): void {
				$this->move($this->db(), 'one', 'below-two');
				$process = proc_open(
					[
						PHP_BINARY,
						self::root() . '/tests/Fixtures/move-node.php',
						$this->name,
						"{$this->name}-two",
						"{$this->name}-below-one",
					],
					[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
					$pipes,
					env_vars: [...getenv(), 'COSRAY_MOVE_DSN' => self::databaseDsn()],
				);
				$this->assertIsResource($process);
				$this->assertTrue($this->waits(), 'The second move must wait for the first.');
			});
			$output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
			proc_close($process);
			$process = null;

			$this->assertSame('descendant', json_decode($output, true)['code'] ?? $output);
			$this->assertSame(
				['below-one' => 'one', 'below-two' => 'two', 'one' => 'below-two', 'two' => null],
				$this->parents(),
			);
		} finally {
			if (is_resource($process)) {
				proc_terminate($process);
				proc_close($process);
			}

			$this->cleanUp();
		}
	}

	/** @param array<string, ?string> $nodes uid => the uid of the parent */
	private function nodes(array $nodes): void
	{
		$this->db()->transaction(function () use ($nodes): void {
			$type = $this->createTestType(self::TYPE);
			$ids = [];

			foreach ($nodes as $uid => $parent) {
				$ids[$uid] = $this->createTestNode([
					'uid' => "{$this->name}-{$uid}",
					'type' => $type,
					'parent' => $parent === null ? null : $ids[$parent],
				]);
			}
		});
	}

	private function move(Database $db, string $uid, ?string $parent): void
	{
		$context = new Context($db, $this->request(), $this->config(), $this->container(), $this->factory());
		$services = Services::withDefaults();
		$cms = new Cms($context, $services);
		$node = $cms->node->byUid("{$this->name}-{$uid}", published: null);
		$this->assertNotNull($node);

		Store::of($context, $cms, $services->types)->save(
			Wrapper::unwrap($node),
			[
				'uid' => "{$this->name}-{$uid}",
				'parent' => $parent === null ? null : "{$this->name}-{$parent}",
				'published' => true,
				'hidden' => false,
				'locked' => false,
				'content' => [],
			],
			$context->locales(),
			Actor::system(),
		);
	}

	/** @return array<string, ?string> uid => the uid of the parent, by uid */
	private function parents(): array
	{
		$rows = $this->db()->execute(
			"SELECT n.uid, p.uid AS parent FROM cms.nodes n LEFT JOIN cms.nodes p ON p.node = n.parent
			WHERE n.uid LIKE '{$this->name}-%'",
		)->all();
		$short = fn(?string $uid): ?string => $uid === null ? null : substr($uid, strlen($this->name) + 1);
		$parents = [];

		foreach ($rows as $row) {
			$parents[$short($row['uid'])] = $short($row['parent']);
		}

		ksort($parents);

		return $parents;
	}

	private function waits(): bool
	{
		$observer = new Database($this->conn());
		$deadline = microtime(true) + 10;

		while (microtime(true) < $deadline) {
			$waiting = $observer->execute(
				"SELECT EXISTS (
					SELECT FROM pg_stat_activity
					WHERE datname = current_database() AND application_name = :name AND wait_event_type = 'Lock'
				) AS waiting",
				['name' => $this->name],
			)->one()['waiting'];

			if ($waiting) {
				return true;
			}

			usleep(10_000);
		}

		return false;
	}

	private function cleanUp(): void
	{
		$nodes = "SELECT node FROM cms.nodes WHERE uid LIKE '{$this->name}-%'";

		foreach ([
			"UPDATE cms.nodes SET parent = NULL WHERE uid LIKE '{$this->name}-%'",
			"DELETE FROM cms.full_text WHERE node IN ({$nodes})",
			"DELETE FROM cms.url_paths WHERE node IN ({$nodes})",
			"DELETE FROM cms.nodes WHERE uid LIKE '{$this->name}-%'",
			"DELETE FROM cms.types WHERE handle = '" . self::TYPE . "'",
		] as $sql) {
			$this->db()->execute($sql)->run();
		}
	}
}
