<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Console\Buffer;
use Celema\Console\Io;
use Celema\Console\Runner;
use Celema\Core\App;
use Celema\Quma\Commands as QumaCommands;
use Celema\Quma\Connection;
use Celema\Router\Router;
use Cosray\Bootstrap;
use Cosray\MigrationFactory;
use Cosray\Tests\Fixtures\Node\PlainPage;
use Cosray\Tests\Fixtures\Node\TestSetting;
use Cosray\Tests\Fixtures\Node\TestSubmission;
use Cosray\Tests\TestCase;
use Override;

/**
 * Every run is a test run, so a check that fails to stop one leaves nothing
 * in the shared database.
 *
 * @internal
 *
 * @coversNothing
 */
final class PublicationCheckTest extends TestCase
{
	private string $dir;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();
		$this->dir = sys_get_temp_dir() . '/cosray-publication-check-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	#[Override]
	protected function tearDown(): void
	{
		array_map(unlink(...), glob($this->dir . '/*') ?: []);
		rmdir($this->dir);
		parent::tearDown();
	}

	public function testARunThatMatchesTheTypesPasses(): void
	{
		[$exit, $output] = $this->migrate(
			$this->node('check-page', 'plain-page', published: true),
			$this->node('check-record', 'test-submission', published: null),
		);

		$this->assertSame(0, $exit, $output);
		$this->assertStringContainsString('Rolled back 2 migrations', $output);
	}

	public function testRowsThatDoNotMatchTheTypesFailTheRun(): void
	{
		[$exit, $output] = $this->migrate(
			$this->node('check-record', 'test-submission', published: true),
			$this->node('check-page', 'plain-page', published: null),
		);

		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('Due to errors no migrations applied', $output);
		$this->assertStringContainsString(
			'test-submission, records with a publication row: check-record',
			$output,
		);
		$this->assertStringContainsString('plain-page, nodes without a publication row: check-page', $output);
	}

	public function testAMigrationOfTheSameRunCanBringTheRowsInLine(): void
	{
		[$exit, $output] = $this->migrate(
			$this->node('check-record', 'test-submission', published: true),
			"DELETE FROM cms.publications p USING cms.nodes n, cms.types t
			WHERE n.node = p.node AND t.type = n.type AND t.handle = 'test-submission';",
		);

		$this->assertSame(0, $exit, $output);
	}

	public function testAWorkingCopyItsTypeNoLongerShowsFailsTheRun(): void
	{
		[$exit, $output] = $this->migrate(
			$this->node('check-setting', 'test-setting', published: true),
			"WITH revision AS (
				INSERT INTO cms.revisions (node, base, editor, content, settings)
				SELECT node, revision, 1, '{}', '{}' FROM cms.nodes WHERE uid = 'check-setting'
				RETURNING revision, node, base
			)
			INSERT INTO cms.drafts (node, revision, base, created)
			SELECT node, revision, base, now() FROM revision;",
		);

		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString(
			'test-setting, nodes with a working copy their type no longer shows: check-setting',
			$output,
		);
	}

	public function testALongListIsCutShort(): void
	{
		[$exit, $output] = $this->migrate(...array_map(
			fn(int $number): string => $this->node("check-page-{$number}", 'plain-page', published: null),
			range(1, 7),
		));

		$this->assertSame(1, $exit, $output);
		$this->assertStringContainsString('check-page-5 and 2 more', $output);
		$this->assertStringNotContainsString('check-page-6', $output);
	}

	/** A migration that adds a node, without a publication row for null. */
	private function node(string $uid, string $type, ?bool $published): string
	{
		$sql = "INSERT INTO cms.types (handle) VALUES ('{$type}') ON CONFLICT DO NOTHING;
			INSERT INTO cms.nodes (uid, type, creator, content, title)
			SELECT '{$uid}', type, 1, '{}', '{}' FROM cms.types WHERE handle = '{$type}';
			INSERT INTO cms.revisions (node, editor, content, settings)
			SELECT node, 1, '{}', '{}' FROM cms.nodes WHERE uid = '{$uid}';
			UPDATE cms.nodes n SET revision = r.revision
			FROM cms.revisions r WHERE r.node = n.node AND n.uid = '{$uid}';";

		if ($published === null) {
			return $sql;
		}

		$online = $published ? 'true' : 'false';

		return (
			$sql
				. "INSERT INTO cms.publications (node, published)
			SELECT node, {$online} FROM cms.nodes WHERE uid = '{$uid}';"
		);
	}

	/** @return array{int, string} */
	private function migrate(string ...$migrations): array
	{
		foreach (array_values($migrations) as $index => $sql) {
			file_put_contents(sprintf('%s/261219-1200%02d-check.sql', $this->dir, $index), $sql);
		}

		$bootstrap = new Bootstrap($this->config([
			'db.dsn' => self::databaseDsn(),
			'db.migrations' => [$this->dir],
			'path.root' => self::root() . '/tests/Fixtures/Boiler',
			'path.views' => '/templates',
		]));
		$bootstrap->node(PlainPage::class);
		$bootstrap->node(TestSetting::class);
		$bootstrap->node(TestSubmission::class);
		$app = new App($this->factory(), new Router(), $this->container());
		$app->load($bootstrap);

		$buffer = new Buffer();
		$commands = QumaCommands::get(
			$app->container()->get(Connection::class),
			migrationFactory: new MigrationFactory($app->container()),
		);
		$exit = new Runner($commands, new Io($buffer))->run(['run', 'db:migrations', '--test-run', '--yes']);

		return [$exit, $buffer->output() . $buffer->errorOutput()];
	}
}
