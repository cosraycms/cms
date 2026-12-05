<?php

declare(strict_types=1);

namespace Cosray\Tests;

use Celema\Container\Container;
use Celema\Quma\Connection;
use Celema\Quma\Database;
use Celema\Quma\Delimiters;
use Cosray\Bootstrap;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Context;
use Cosray\Migration\NodeContentNormalizer;
use Cosray\Tests\Fixtures\SharedDatabase;
use Cosray\Uid;
use PDO;
use RuntimeException;

/**
 * Base class for integration tests that interact with the database.
 *
 * This class extends TestCase and enables transaction-based test isolation
 * by default, ensuring each test has a clean database state. db() returns
 * the same instance throughout a test, on a connection all tests share.
 *
 * @internal
 *
 * @coversNothing
 */
class IntegrationTestCase extends TestCase
{
	protected static bool $dbInitialized = false;
	protected static ?Connection $sharedConnection = null;
	protected ?Database $testDb = null;
	protected bool $useTransactions = true;
	private ?NodeContentNormalizer $contentNormalizer = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		if (!self::$dbInitialized) {
			self::initializeTestDatabase();
			self::$dbInitialized = true;
		}
	}

	protected static function initializeTestDatabase(): void
	{
		// Create shared connection for migration check
		$config = new Config(self::root());

		self::$sharedConnection = new Connection(
			self::databaseDsn(),
			self::root() . '/db/sql',
		)
			->placeholders(Delimiters::comments(), $config->db->placeholders)
			->migrations(self::root() . '/db/migrations')
			->fetch(PDO::FETCH_ASSOC);

		$db = new SharedDatabase(self::$sharedConnection);

		// Check if migrations table exists
		$tableExists =
			$db->execute(
				"SELECT EXISTS (
				SELECT FROM information_schema.tables
				WHERE table_schema = 'public'
				AND table_name = 'migrations'
			) as exists",
			)->one()['exists'] ?? false;

		if (!$tableExists) {
			echo "\n⚠ Test database not initialized. Run: ./run recreate-db && ./run migrate --apply\n\n";

			throw new RuntimeException(
				'Test database not initialized. Run: ./run recreate-db && ./run migrate --apply',
			);
		}

		// Check if cms schema exists (indicates migrations have been run)
		$schemaExists =
			$db->execute(
				"SELECT EXISTS (
				SELECT FROM information_schema.schemata
				WHERE schema_name = 'cms'
			) as exists",
			)->one()['exists'] ?? false;

		if (!$schemaExists) {
			echo "\n⚠ Migrations not applied. Run: ./run migrate --apply\n\n";

			throw new RuntimeException(
				'Migrations not applied to test database. Run: ./run migrate --apply',
			);
		}
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->testDb = new SharedDatabase($this->conn());

		if ($this->useTransactions) {
			$this->testDb->isolate();
		}
	}

	protected function tearDown(): void
	{
		try {
			// The next test gets the same connection, so never leave it inside
			// a transaction, not even one a failed test without rollback began.
			$this->testDb?->discard();
		} finally {
			$this->testDb = null;
			parent::tearDown();
		}
	}

	public function conn(): Connection
	{
		$config = new Config(self::root());

		return new Connection(
			self::databaseDsn(),
			self::root() . '/db/sql',
		)
			->placeholders(Delimiters::comments(), $config->db->placeholders)
			->migrations(self::root() . '/db/migrations')
			->fetch(PDO::FETCH_ASSOC);
	}

	public function db(): Database
	{
		return $this->testDb ?? new Database($this->conn());
	}

	public function container(): Container
	{
		$container = new Container();

		// Register test Node classes for fixture types
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-article', \Cosray\Tests\Fixtures\Node\TestArticle::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-home', \Cosray\Tests\Fixtures\Node\TestHome::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-block', \Cosray\Tests\Fixtures\Node\TestBlock::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-widget', \Cosray\Tests\Fixtures\Node\TestWidget::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-document', \Cosray\Tests\Fixtures\Node\TestDocument::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-media-document', \Cosray\Tests\Fixtures\Node\TestMediaDocument::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-draft-page', \Cosray\Tests\Fixtures\Node\TestDraftPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-setting', \Cosray\Tests\Fixtures\Node\TestSetting::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('test-labelled-options', \Cosray\Tests\Fixtures\Node\TestLabelledOptions::class);

		// Register dynamically created test types (reuse TestPage for all page types)
		$container->tag(Bootstrap::NODE_TAG)
			->add('ordered-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('limit-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('hidden-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('routing-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('nested-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('unpublished-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('create-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('crud-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('update-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('delete-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('renderable-test-page', \Cosray\Tests\Fixtures\Node\TestPage::class);
		$container->tag(Bootstrap::NODE_TAG)
			->add('sortable-test-parent', \Cosray\Tests\Fixtures\Node\TestSortableParent::class);

		return $container;
	}

	/**
	 * Load SQL fixture files into the test database.
	 *
	 * @param string ...$fixtures Fixture names (without .sql extension)
	 */
	protected function loadFixtures(string ...$fixtures): void
	{
		$db = $this->db();

		foreach ($fixtures as $fixture) {
			$path = self::root() . "/tests/Fixtures/data/{$fixture}.sql";

			if (!file_exists($path)) {
				throw new RuntimeException("Fixture file not found: {$path}");
			}

			$sql = file_get_contents($path);
			$db->execute($sql)->run();
		}

		$this->normalizeStoredNodeContent();
		$this->reviseStoredNodes();
	}

	/**
	 * Gives a node a working copy with this content, as the store would.
	 *
	 * @param array<string, mixed> $content
	 * @param array<string, mixed> $settings
	 */
	protected function createTestDraft(int $node, array $content, array $settings = [], int $editor = 1): void
	{
		$this->db()->execute(
			'WITH revision AS (
				INSERT INTO cms.revisions (node, base, editor, content, settings)
				SELECT node, revision, :editor, :content::jsonb, :settings::jsonb FROM cms.nodes WHERE node = :node
				RETURNING revision, node, base
			)
			INSERT INTO cms.drafts (node, revision, base, created)
			SELECT node, revision, base, clock_timestamp() FROM revision',
			[
				'node' => $node,
				'editor' => $editor,
				'content' => json_encode($content === [] ? new \stdClass() : $content),
				'settings' => json_encode((object) $settings),
			],
		)->run();
	}

	/**
	 * Gives nodes written with plain SQL, as fixtures are, the main
	 * revision of their stored state that the store would have written.
	 */
	protected function reviseStoredNodes(): void
	{
		$this->db()->execute(
			"WITH revision AS (
				INSERT INTO cms.revisions (node, editor, created, content, settings)
				SELECT n.node, n.creator, n.edited, n.content, jsonb_build_object(
					'handle', h.handle,
					'paths', coalesce((
						SELECT jsonb_object_agg(p.locale, p.path) FROM cms.url_paths p
						WHERE p.node = n.node AND p.inactive IS NULL
					), '{}')
				)
				FROM cms.nodes n
				LEFT JOIN cms.handles h ON h.node = n.node
				WHERE n.revision IS NULL
				RETURNING revision, node, editor
			), event AS (
				INSERT INTO cms.events (node, actor, action, revision)
				SELECT node, editor, 'created', revision FROM revision
			)
			UPDATE cms.nodes n SET revision = revision.revision FROM revision WHERE n.node = revision.node",
		)->run();
	}

	/**
	 * Create a test content type.
	 *
	 * @return int The type ID
	 */
	protected function createTestType(string $handle): int
	{
		$sql = 'INSERT INTO cms.types (handle)
				VALUES (:handle)
				RETURNING type';

		return $this->db()->execute($sql, [
			'handle' => $handle,
		])->one()['type'];
	}

	private function contentNormalizer(): NodeContentNormalizer
	{
		return $this->contentNormalizer ??= new NodeContentNormalizer(
			new Uid(Uid::ALPHABET_LOWERCASE_WORD_SAFE, 13),
		);
	}

	private function normalizeStoredNodeContent(): void
	{
		$nodes = $this->db()->execute('SELECT node, content FROM cms.nodes')->all();

		foreach ($nodes as $node) {
			$content = json_decode((string) ($node['content'] ?? '{}'), true);

			if (!is_array($content)) {
				continue;
			}

			$this->db()->execute(
				'UPDATE cms.nodes SET content = :content::jsonb WHERE node = :node',
				[
					'node' => $node['node'],
					'content' => json_encode($this->contentNormalizer()->normalize($content)),
				],
			)->run();
		}
	}

	/**
	 * Create a test node.
	 *
	 * @param array $data Node data (uid, type, content, etc.)
	 * @return int The node ID
	 */
	protected function createTestNode(array $data): int
	{
		$defaults = [
			'uid' => uniqid('test-'),
			'parent' => null,
			'published' => true,
			'hidden' => false,
			'locked' => false,
			'creator' => 1, // System user
			'editor' => 1,
			'created' => 'now()',
			'changed' => 'now()',
			'content' => '{}',
			'title' => '{}',
		];

		$data = array_merge($defaults, $data);
		$handle = $data['handle'] ?? null;
		// Null for a record, which has no publication row.
		$publication = $data['published'] === null
			? null
			: [
				'published' => $data['published'],
				'hidden' => $data['hidden'],
			];
		unset($data['handle'], $data['published'], $data['hidden']);

		// Convert content array to JSON if needed
		if (is_array($data['content'])) {
			$data['content'] = $this->contentNormalizer()->normalize($data['content']);
			$data['content'] = json_encode($data['content']);
		}

		if (is_array($data['title'])) {
			$data['title'] = json_encode((object) $data['title']);
		}

		$sql = 'INSERT INTO cms.nodes (uid, parent, locked, type, creator, created, changed, edited, content, title)
				VALUES (:uid, :parent, :locked, :type, :creator, :created, :changed, :changed, :content::jsonb, :title::jsonb)
				RETURNING node';
		$editor = $data['editor'];
		unset($data['editor']);

		$nodeId = $this->db()->execute($sql, $data)->one()['node'];

		if ($publication !== null) {
			$this->db()->execute(
				'INSERT INTO cms.publications (node, published, hidden) VALUES (:node, :published, :hidden)',
				['node' => $nodeId, ...$publication],
			)->run();
		}

		if (is_string($handle) && trim($handle) !== '') {
			$this->db()->execute(
				'INSERT INTO cms.handles (node, handle, creator) VALUES (:node, :handle, 1)',
				['node' => $nodeId, 'handle' => trim($handle)],
			)->run();
		}

		$revision = $this->db()->execute(
			"INSERT INTO cms.revisions (node, editor, created, content, settings)
				SELECT node, :editor, edited, content, jsonb_build_object('handle', :handle::text, 'paths', '{}'::jsonb)
				FROM cms.nodes WHERE node = :node
				RETURNING revision",
			['node' => $nodeId, 'editor' => $editor, 'handle' => is_string($handle) ? trim($handle) : null],
		)->one()['revision'];
		$this->db()->execute('UPDATE cms.nodes SET revision = :revision WHERE node = :node', [
			'node' => $nodeId,
			'revision' => $revision,
		])->run();
		$this->db()->execute(
			"INSERT INTO cms.events (node, actor, action, revision) VALUES (:node, :actor, 'created', :revision)",
			['node' => $nodeId, 'actor' => $editor, 'revision' => $revision],
		)->run();

		return $nodeId;
	}

	/**
	 * Create a test user.
	 *
	 * @return int The user ID
	 */
	protected function createTestUser(array $data): int
	{
		$uid = $data['uid'] ?? uniqid('user-');
		$defaults = [
			'uid' => $uid,
			'username' => $data['username'] ?? $uid,
			'email' => $data['email'] ?? $uid . '@example.com',
			'password' => self::passwordHash(),
			'role' => 'editor',
			'active' => true,
			'data' => ['name' => 'Test User'],
			'creator' => 1,
			'editor' => 1,
		];

		$data = array_merge($defaults, $data);

		if (isset($data['data']) && is_array($data['data'])) {
			$data['data'] = json_encode($data['data']);
		}

		$sql = 'INSERT INTO cms.users (uid, username, email, password, roles, active, data, creator, editor)
				VALUES (:uid, :username, :email, :password, ARRAY[:role], :active, :data::jsonb, :creator, :editor)
				RETURNING usr';

		return $this->db()->execute($sql, $data)->one()['usr'];
	}

	/**
	 * Argon2id hash with the lowest cost PHP accepts. The default cost takes
	 * about 170 ms to hash and again to verify; tests only need a hash that
	 * verifies.
	 */
	protected static function passwordHash(#[\SensitiveParameter] string $password = 'password'): string
	{
		return password_hash($password, PASSWORD_ARGON2ID, [
			'memory_cost' => 8,
			'time_cost' => 1,
			'threads' => 1,
		]);
	}

	/**
	 * Create a URL path for a node.
	 *
	 * @param int $nodeId The node ID
	 * @param string $path The URL path (e.g., '/about/team')
	 * @param string $locale The locale (default: 'en')
	 */
	protected function createTestPath(int $nodeId, string $path, string $locale = 'en'): void
	{
		$sql = 'INSERT INTO cms.url_paths (node, path, locale, creator, editor)
				VALUES (:node, :path, :locale, 1, 1)';

		$this->db()->execute($sql, [
			'node' => $nodeId,
			'path' => $path,
			'locale' => $locale,
		])->run();
	}

	protected function createContext(): Context
	{
		return new Context(
			$this->db(),
			$this->request(),
			$this->config(),
			$this->container(),
			$this->factory(),
		);
	}

	protected function createCms(): Cms
	{
		return new Cms($this->createContext(), self::blockServices());
	}
}
