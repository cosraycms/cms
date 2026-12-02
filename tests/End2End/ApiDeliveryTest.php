<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Menus;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Node\FulltextPage;
use Cosray\Tests\Fixtures\Node\FulltextRecord;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class ApiDeliveryTest extends End2EndTestCase
{
	private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

	private string $publicDir;

	protected function setUp(): void
	{
		parent::setUp();

		$this->publicDir = sys_get_temp_dir() . '/cosray-api-' . bin2hex(random_bytes(4));
		mkdir("{$this->publicDir}/assets", 0o755, true);
		$this->app = $this->createApp([
			'api.path' => '/api',
			'api.anonymous' => true,
			'path.public' => $this->publicDir,
		]);
		$this->loadFixtures('basic-types');
	}

	protected function tearDown(): void
	{
		try {
			$this->removeDir($this->publicDir);
		} finally {
			parent::tearDown();
		}
	}

	public function testARouteResolvesToTheNodeInThePathsLocale(): void
	{
		$nodeId = $this->page('routed', ['en' => 'About', 'de' => 'Über'], '/about');
		$this->createTestPath($nodeId, '/ueber', 'de');

		$english = $this->json($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/about']]));
		$german = $this->json($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/ueber']]));

		$this->assertSame('routed', $english['node']['uid']);
		$this->assertSame('en', $english['node']['locale']);
		$this->assertSame('de', $german['node']['locale']);
		$this->assertSame('Über', $german['node']['fields']['title']);
	}

	public function testAnOldPathAnswersWithTheActivePath(): void
	{
		$nodeId = $this->page('moved', ['en' => 'Moved'], '/new-place');
		$this->db()->execute(
			"INSERT INTO cms.url_paths (node, path, locale, creator, editor, inactive) VALUES (:node, '/old-place', 'en', 1, 1, now())",
			['node' => $nodeId],
		)->run();

		$this->assertSame(
			['redirect' => '/new-place'],
			$this->json($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/old-place']])),
		);
	}

	public function testARouteFollowsTheWebsiteNotTheTypePermissions(): void
	{
		$this->page('hidden-route', ['en' => 'Draft'], '/draft-route', published: false);
		$documentId = $this->createTestNode([
			'uid' => 'routeless',
			'type' => $this->type('test-document'),
			'content' => ['title' => ['type' => Text::class, 'value' => ['zxx' => 'Home']]],
		]);
		$this->createTestPath($documentId, '/home-document');

		$this->problem($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/draft-route']]), 404);
		$this->problem($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/nowhere']]), 404);
		$this->problem($this->makeRequest('GET', '/api/route', ['query' => ['path' => 'no-slash']]), 400);
		$this->assertSame(
			'routeless',
			$this->json($this->makeRequest('GET', '/api/route', ['query' => [
				'path' => '/home-document',
			]]))['node']['uid'],
		);
	}

	public function testADeclaredReadPermissionAlsoGuardsPageUrls(): void
	{
		$this->db()->execute(
			"INSERT INTO cms.types (handle) VALUES ('test-private-page') ON CONFLICT DO NOTHING",
		)->run();
		$nodeId = $this->createTestNode([
			'uid' => 'private',
			'type' => $this->type('test-private-page'),
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Contract notes']]],
		]);
		$this->createTestPath($nodeId, '/private/notes');

		$this->assertSame(404, $this->makeRequest('GET', '/private/notes', ['headers' => [
			'Accept' => 'application/json',
		]])->getStatusCode());
		$this->problem($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/private/notes']]), 404);
		$this->problem($this->makeRequest('GET', '/api/nodes/private'), 404);

		$this->authenticateAs('editor');
		$this->assertSame('private', $this->json($this->makeRequest('GET', '/api/route', ['query' => [
			'path' => '/private/notes',
		]]))['node']['uid']);
	}

	public function testADeclaredDefaultReadPermissionGuardsStoredPathsToo(): void
	{
		$this->db()->execute(
			"INSERT INTO cms.types (handle) VALUES ('test-internal-document') ON CONFLICT DO NOTHING",
		)->run();
		$nodeId = $this->createTestNode([
			'uid' => 'internal',
			'type' => $this->type('test-internal-document'),
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Internal memo']]],
		]);
		$this->createTestPath($nodeId, '/internal-memo');

		$this->assertSame(404, $this->makeRequest('GET', '/internal-memo', ['headers' => [
			'Accept' => 'application/json',
		]])->getStatusCode());
		$this->problem($this->makeRequest('GET', '/api/route', ['query' => ['path' => '/internal-memo']]), 404);

		$this->authenticateAs('editor');
		$this->assertSame('internal', $this->json($this->makeRequest('GET', '/api/route', ['query' => [
			'path' => '/internal-memo',
		]]))['node']['uid']);
	}

	public function testMenusRenderAsTheWebsiteShowsThem(): void
	{
		$menus = new Menus($this->db());
		$menus->create('main', ['en' => 'Main navigation']);
		$top = $menus->add('main', ['type' => 'url', 'title' => ['en' => 'Shop'], 'path' => ['en' => '/shop']]);
		$menus->add(
			'main',
			['type' => 'url', 'title' => ['en' => 'Shoes'], 'path' => ['en' => '/shop/shoes']],
			parent: $top,
		);
		$menus->add(
			'main',
			['type' => 'url', 'title' => ['en' => 'Secret'], 'path' => ['en' => '/secret']],
			hidden: true,
		);

		$menu = $this->json($this->makeRequest('GET', '/api/menus/main'));

		$this->assertSame(['Shop'], array_column($menu['items'], 'title'));
		$this->assertSame('/shop', $menu['items'][0]['href']);
		$this->assertSame('Shoes', $menu['items'][0]['children'][0]['title']);
		$this->assertContains(
			['handle' => 'main', 'description' => 'Main navigation'],
			$this->json($this->makeRequest('GET', '/api/menus'))['items'],
		);
		$this->problem($this->makeRequest('GET', '/api/menus/nope'), 404);
	}

	public function testFileUrlsAreAbsolute(): void
	{
		$this->authenticateAs('editor');
		$uid = $this->json($this->upload(), 201)['uid'];
		$menus = new Menus($this->db());
		$menus->create('files', ['en' => 'Files']);
		$menus->add('files', ['type' => 'asset', 'asset' => $uid, 'image' => $uid, 'title' => ['en' => 'File']]);

		$asset = $this->json($this->makeRequest('GET', "https://cms.example/api/assets/{$uid}"));
		$this->assertStringStartsWith("https://cms.example/assets/{$uid[0]}{$uid[1]}/{$uid}/", $asset['url']);
		$this->assertStringStartsWith('https://cms.example/cache/', $asset['sizes']['thumb']);

		$item = $this->json($this->makeRequest('GET', 'https://cms.example/api/menus/files'))['items'][0];
		$this->assertSame($asset['url'], $item['href']);
		$this->assertSame($asset['url'], $item['image']);
	}

	public function testAssetsUploadListAndRead(): void
	{
		$this->problem($this->upload(), 403);
		$this->authenticateAs('editor');

		$created = $this->upload(['meta' => json_encode([
			'alt' => ['en' => 'A pixel'],
			'caption' => ['en' => 'One <small> pixel'],
			'attribution' => '© Jane Doe',
		])]);
		$asset = $this->json($created, 201);
		$this->assertSame('/api/assets/' . $asset['uid'], $created->getHeaderLine('Location'));
		$this->assertSame('image', $asset['kind']);
		$this->assertSame('A pixel', $asset['alt']);
		$this->assertSame(['html' => 'One &lt;small&gt; pixel'], $asset['caption']);
		$this->assertSame('© Jane Doe', $asset['attribution']);
		$this->assertStringEndsWith('-thumb.png', self::withoutFingerprints($asset['sizes']['thumb']));
		$this->assertSame($asset['uid'], $this->json($this->upload(), 200)['uid']);

		$list = $this->json($this->makeRequest('GET', '/api/assets', ['query' => ['kind' => 'image', 'q' => 'pixel']]));
		$this->assertSame([$asset['uid']], array_column($list['items'], 'uid'));

		$this->defaultAuthToken = null;
		$this->assertSame($asset['uid'], $this->json($this->makeRequest('GET', '/api/assets/' . $asset['uid']))['uid']);
		$this->problem($this->makeRequest('GET', '/api/assets'), 403);
		$this->problem($this->makeRequest('GET', '/api/assets/unknown'), 404);
	}

	public function testAnUploadNeedsAnAcceptableFile(): void
	{
		$this->authenticateAs('editor');

		$this->problem($this->makeRequest('POST', '/api/assets'), 400);
		$this->problem($this->upload(['type' => 'audio']), 400);
		$this->problem($this->upload(['type' => 'video']), 422);
	}

	public function testSearchFindsWordsAndOrdersByRelevance(): void
	{
		$this->authenticateAs('editor');

		foreach ([
			'first' => 'Apple pie recipe',
			'second' => 'Banana bread',
			'third' => 'Apple cider',
		] as $uid => $body) {
			$this->json($this->send('PUT', "/api/nodes/{$uid}", [
				'type' => 'fulltext-page',
				'published' => true,
				'content' => [
					'name' => ['value' => ['en' => ucfirst($uid)]],
					'body' => ['value' => ['en' => $body]],
				],
			]), 201);
		}

		$this->defaultAuthToken = null;
		$found = $this->json($this->makeRequest('GET', '/api/search', ['query' => ['q' => 'apple']]));

		$this->assertSame(2, $found['total']);
		$this->assertEqualsCanonicalizing(['first', 'third'], array_column($found['items'], 'uid'));
		$this->assertStringContainsString('Apple', $found['items'][0]['search']['snippet']);
		$this->problem($this->makeRequest('GET', '/api/search'), 400);
	}

	public function testSearchFindsRecordsForClientsThatMayChangeThem(): void
	{
		$this->authenticateAs('editor');
		$this->json($this->send('PUT', '/api/nodes/note', [
			'type' => 'fulltext-record',
			'content' => ['message' => ['value' => ['zxx' => 'A confidential complaint']]],
		]), 201);
		$this->json($this->send('PUT', '/api/nodes/draft', [
			'type' => 'fulltext-page',
			'published' => false,
			'content' => ['name' => ['value' => ['en' => 'Complaint form']]],
		]), 201);
		$search = fn(array $query): array => array_column(
			$this->json($this->makeRequest('GET', '/api/search', ['query' => $query]))['items'],
			'uid',
		);

		// Unpublished nodes need their state asked for; a record has no publication.
		$this->assertSame([], $search(['q' => 'complaint']));
		$this->assertEqualsCanonicalizing(['note', 'draft'], $search(['q' => 'complaint', 'published' => 'any']));

		$this->defaultAuthToken = null;

		$this->assertSame([], $search(['q' => 'complaint', 'published' => 'any']));
	}

	public function testCorsAllowsTheConfiguredOrigins(): void
	{
		$this->app = $this->createApp([
			'api.path' => '/api',
			'api.anonymous' => true,
			'api.origins' => ['https://front.example'],
		]);

		$preflight = $this->makeRequest('OPTIONS', '/api/nodes', ['headers' => [
			'Origin' => 'https://front.example',
			'Access-Control-Request-Method' => 'PATCH',
		]]);
		$read = $this->makeRequest('GET', '/api', ['headers' => ['Origin' => 'https://front.example']]);
		$foreign = $this->makeRequest('GET', '/api', ['headers' => ['Origin' => 'https://evil.example']]);
		$sameOrigin = $this->makeRequest('GET', '/api');

		$this->assertSame(204, $preflight->getStatusCode());
		$this->assertSame('https://front.example', $preflight->getHeaderLine('Access-Control-Allow-Origin'));
		$this->assertStringContainsString('PATCH', $preflight->getHeaderLine('Access-Control-Allow-Methods'));
		$this->assertStringContainsString('Authorization', $preflight->getHeaderLine('Access-Control-Allow-Headers'));
		$this->assertSame('https://front.example', $read->getHeaderLine('Access-Control-Allow-Origin'));
		$this->assertStringContainsString('ETag', $read->getHeaderLine('Access-Control-Expose-Headers'));
		$this->assertFalse($foreign->hasHeader('Access-Control-Allow-Origin'));

		foreach ([$preflight, $read, $foreign, $sameOrigin] as $response) {
			$this->assertContains('Origin', array_map(trim(...), explode(',', $response->getHeaderLine('Vary'))));
		}
	}

	public function testAnyOriginGetsTheSameAnswerWithoutVaryingOnIt(): void
	{
		$this->app = $this->createApp([
			'api.path' => '/api',
			'api.anonymous' => true,
			'api.origins' => ['*'],
			'api.max_age' => 60,
		]);

		$sameOrigin = $this->makeRequest('GET', '/api');
		$crossOrigin = $this->makeRequest('GET', '/api', ['headers' => ['Origin' => 'https://front.example']]);

		foreach ([$sameOrigin, $crossOrigin] as $response) {
			$this->assertSame('*', $response->getHeaderLine('Access-Control-Allow-Origin'));
			$this->assertNotContains('Origin', array_map(trim(...), explode(',', $response->getHeaderLine('Vary'))));
		}
	}

	public function testSharedCachesKeepOnlyAnonymousReads(): void
	{
		$this->app = $this->createApp(['api.path' => '/api', 'api.anonymous' => true, 'api.max_age' => 60]);

		$this->assertSame('public, max-age=60', $this->makeRequest('GET', '/api')->getHeaderLine('Cache-Control'));
		$this->assertSame('private, no-store', $this->makeRequest('GET', '/api/nope')->getHeaderLine('Cache-Control'));

		$this->authenticateAs('editor');
		$this->assertSame('private, no-store', $this->makeRequest('GET', '/api')->getHeaderLine('Cache-Control'));

		$this->app = $this->createApp(['api.path' => '/api', 'api.anonymous' => true]);
		$this->defaultAuthToken = null;
		$this->assertSame('no-cache', $this->makeRequest('GET', '/api')->getHeaderLine('Cache-Control'));
	}

	public function testASyncPagesThroughChangesAndRemovalsInChangeOrder(): void
	{
		$this->page('unchanged', ['en' => 'Unchanged'], '/unchanged');
		$this->page('updated', ['en' => 'Updated'], '/updated');
		$this->page('withdrawn', ['en' => 'Withdrawn'], '/withdrawn');
		$this->page('later', ['en' => 'Later'], '/later');
		$this->db()->execute("UPDATE cms.nodes SET changed = '2026-01-01T00:00:00Z' WHERE uid = 'unchanged'")->run();
		$this->db()->execute(
			"UPDATE cms.nodes SET changed = '2026-06-01T00:00:00.250Z' WHERE uid IN ('updated', 'withdrawn')",
		)->run();
		$this->db()->execute(
			"UPDATE cms.publications SET published = false WHERE node = (SELECT node FROM cms.nodes WHERE uid = 'withdrawn')",
		)->run();
		$this->db()->execute("UPDATE cms.nodes SET changed = '2026-06-01T00:00:00.750Z' WHERE uid = 'later'")->run();

		$pages = [];
		$query = ['type' => 'test-page', 'changedSince' => '2026-03-01T00:00:00Z', 'limit' => '1'];

		do {
			$page = $this->json($this->makeRequest('GET', '/api/nodes', ['query' => $query]));
			$pages[] = [array_column($page['items'], 'uid'), $page['removed'], $page['more']];
			$query = ['type' => 'test-page', 'cursor' => $page['cursor'], 'limit' => '1'];
		} while ($page['more']);

		$this->assertSame(
			[
				[['updated'], [], true],
				[[], [['uid' => 'withdrawn', 'type' => 'test-page', 'changed' => '2026-06-01T00:00:00Z']], true],
				[['later'], [], false],
			],
			$pages,
		);

		$caughtUp = $this->json($this->makeRequest('GET', '/api/nodes', ['query' => $query]));
		$this->assertSame([[], [], false, $query['cursor']], [
			$caughtUp['items'],
			$caughtUp['removed'],
			$caughtUp['more'],
			$caughtUp['cursor'],
		]);
	}

	public function testASyncRefusesWhatDoesNotFitTheChangeOrder(): void
	{
		$since = '2026-03-01T00:00:00Z';
		$cursor = $this->json($this->makeRequest('GET', '/api/nodes', ['query' => [
			'changedSince' => $since,
		]]))['cursor'];

		foreach ([
			['changedSince' => 'yesterday'],
			['cursor' => 'not-a-cursor'],
			['cursor' => rtrim(base64_encode('["2026-06-01T00:00:00.000000Z"]'), '=')],
			['cursor' => rtrim(base64_encode('["yesterday", null]'), '=')],
			['changedSince' => $since, 'cursor' => $cursor],
			['changedSince' => $since, 'offset' => '50'],
			['cursor' => $cursor, 'order' => 'title'],
		] as $query) {
			$this->problem($this->makeRequest('GET', '/api/nodes', ['query' => $query]), 400);
		}

		$this->problem($this->makeRequest('GET', '/api/search', ['query' => [
			'q' => 'x',
			'changedSince' => $since,
		]]), 400);
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$bootstrap = parent::createBootstrap($config);
		$bootstrap->node(FulltextPage::class);
		$bootstrap->node(FulltextRecord::class);
		$bootstrap->node(\Cosray\Tests\Fixtures\Node\TestPrivatePage::class);
		$bootstrap->node(\Cosray\Tests\Fixtures\Node\TestInternalDocument::class);

		return $bootstrap;
	}

	/** @param array<string, string> $title */
	private function page(string $uid, array $title, string $path, bool $published = true): int
	{
		$nodeId = $this->createTestNode([
			'uid' => $uid,
			'type' => $this->type('test-page'),
			'published' => $published,
			'content' => ['title' => ['type' => Text::class, 'value' => $title]],
			'title' => $title,
		]);
		$this->createTestPath($nodeId, $path);

		return $nodeId;
	}

	private function type(string $handle): int
	{
		return (int) $this->db()->execute('SELECT type FROM cms.types WHERE handle = :handle', [
			'handle' => $handle,
		])->one()['type'];
	}

	/** @param array<string, string> $fields */
	private function upload(array $fields = []): ResponseInterface
	{
		$png = (string) base64_decode(self::PNG, true);

		return $this->makeRequest('POST', '/api/assets', [
			'files' => ['file' => $this->file($png, 'a-pixel.png', 'image/png')],
			'form' => $fields,
		]);
	}

	private function file(string $contents, string $name, string $type): UploadedFileInterface
	{
		return $this->factory()->uploadedFile(
			$this->factory()->streamFactory()->createStream($contents),
			strlen($contents),
			UPLOAD_ERR_OK,
			$name,
			$type,
		);
	}

	/** @param array<array-key, mixed> $body */
	private function send(string $method, string $uri, array $body): ResponseInterface
	{
		return $this->makeRequest($method, $uri, [
			'body' => json_encode($body),
			'headers' => ['Content-Type' => 'application/json'],
		]);
	}

	/** @return array<string, mixed> */
	private function json(ResponseInterface $response, int $status = 200): array
	{
		$this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());

		return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
	}

	/** @return array<string, mixed> */
	private function problem(ResponseInterface $response, int $status): array
	{
		$this->assertSame($status, $response->getStatusCode(), (string) $response->getBody());
		$this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));

		return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
	}

	private function removeDir(string $dir): void
	{
		if (!is_dir($dir)) {
			return;
		}

		foreach (scandir($dir) ?: [] as $item) {
			if ($item === '.' || $item === '..') {
				continue;
			}

			$path = "{$dir}/{$item}";
			is_dir($path) && !is_link($path) ? $this->removeDir($path) : unlink($path);
		}

		rmdir($dir);
	}
}
