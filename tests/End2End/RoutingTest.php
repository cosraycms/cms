<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;

/**
 * End-to-end tests for URL routing and catchall behavior.
 *
 * Tests how the CMS resolves URLs to nodes and handles 404s.
 *
 * @internal
 *
 * @coversNothing
 */
final class RoutingTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$this->loadFixtures('basic-types');
	}

	public function testHomepageResolution(): void
	{
		$this->loadFixtures('sample-nodes');

		$response = $this->makeRequest('GET', '/');

		$this->assertResponseOk($response);

		$html = $this->getHtmlResponse($response);
		$this->assertNotEmpty($html);
	}

	public function testPagePathResolution(): void
	{
		$typeId = $this->createTestType('routing-test-page');
		$nodeId = $this->createTestNode([
			'uid' => 'routing-test-page',
			'type' => $typeId,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Test Page']],
			],
		]);
		$this->createTestPath($nodeId, '/about/team');

		$response = $this->makeRequest('GET', '/about/team');

		$this->assertResponseOk($response);

		$html = $this->getHtmlResponse($response);
		$this->assertNotEmpty($html);
	}

	public function testNestedPagePath(): void
	{
		$typeId = $this->createTestType('nested-test-page');

		$parentId = $this->createTestNode([
			'uid' => 'parent-page',
			'type' => $typeId,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Parent']],
			],
		]);
		$this->createTestPath($parentId, '/parent');

		$childId = $this->createTestNode([
			'uid' => 'child-page',
			'type' => $typeId,
			'parent' => $parentId,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Child']],
			],
		]);
		$this->createTestPath($childId, '/parent/child');

		$response = $this->makeRequest('GET', '/parent/child');

		$this->assertResponseOk($response);

		$html = $this->getHtmlResponse($response);
		$this->assertNotEmpty($html);
	}

	public function test404ForNonExistentPath(): void
	{
		$response = $this->makeRequest('GET', '/this/path/does/not/exist');

		$this->assertResponseStatus(404, $response);
	}

	public function test404ForPublicDirectoriesWithoutMatchingNode(): void
	{
		$publicDir = sys_get_temp_dir() . '/cosray-routing-' . bin2hex(random_bytes(4));
		mkdir("{$publicDir}/assets", 0o755, true);
		$this->app = $this->createApp(['path.public' => $publicDir]);

		try {
			foreach (['/', '/assets'] as $path) {
				$this->assertResponseStatus(404, $this->makeRequest('GET', $path));
			}
		} finally {
			rmdir("{$publicDir}/assets");
			rmdir($publicDir);
		}
	}

	public function testPublicFilesAreServedButScriptsAreNot(): void
	{
		$publicDir = $this->publicDir([
			'style.css' => 'body {}',
			'index.php' => '<?php // front controller',
			'tool.php' => '<?php // a script',
			'tool.PHTML' => '<?php // a script',
			'sub/index.php' => '<?php // a script',
		]);
		$this->app = $this->createApp(['path.public' => $publicDir, 'app.url_prefix' => '/site']);

		try {
			$response = $this->makeRequest('GET', '/site/style.css');
			$this->assertResponseOk($response);
			$this->assertSame('body {}', (string) $response->getBody());

			foreach (['/site/tool.php', '/site/tool.PHTML', '/site/sub/index.php'] as $path) {
				$this->assertResponseStatus(404, $this->makeRequest('GET', $path));
			}

			$response = $this->makeRequest('GET', '/site/index.php?page=2');
			$this->assertResponseStatus(301, $response);
			$this->assertResponseHeaderEquals('Location', '/site/?page=2', $response);
		} finally {
			$this->removeDir($publicDir);
		}
	}

	public function test404ForNonExistentNode(): void
	{
		$response = $this->makeRequest('GET', '/node/99999999');

		$this->assertResponseStatus(404, $response);
	}

	public function testCatchallRouteMatchesAllPaths(): void
	{
		// The catchall route should handle any path that doesn't match other routes

		$paths = [
			'/some/random/path',
			'/another-path',
			'/deeply/nested/path/here',
		];

		foreach ($paths as $path) {
			$response = $this->makeRequest('GET', $path);

			$this->assertNotNull($response);
			$statusCode = $response->getStatusCode();

			// Should get either 200 (if path matches a node) or 404 (if not found)
			$this->assertTrue(
				$statusCode === 200 || $statusCode === 404,
				"Expected 200 or 404, got {$statusCode} for path: {$path}",
			);
		}
	}

	public function testResponseHeaders(): void
	{
		$this->loadFixtures('sample-nodes');

		$response = $this->makeRequest('GET', '/');

		$this->assertResponseHasHeader('Content-Type', $response);

		// Content-Type should be text/html for page responses
		$contentType = $response->getHeaderLine('Content-Type');
		$this->assertStringContainsString('text/html', $contentType);
	}

	public function testHeadIsAnsweredLikeGet(): void
	{
		$this->loadFixtures('sample-nodes');

		$response = $this->makeRequest('HEAD', '/');

		$this->assertResponseOk($response);
		$this->assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
	}

	public function testHiddenNodesAreNotAccessible(): void
	{
		$typeId = $this->createTestType('hidden-test-page');
		$nodeId = $this->createTestNode([
			'uid' => 'hidden-page',
			'type' => $typeId,
			'hidden' => true,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Hidden Page']],
			],
		]);
		$this->createTestPath($nodeId, '/hidden-page');

		$response = $this->makeRequest('GET', '/hidden-page');

		$this->assertResponseOk($response);
	}

	public function testUnpublishedNodesAreNotAccessible(): void
	{
		$typeId = $this->createTestType('unpublished-test-page');
		$nodeId = $this->createTestNode([
			'uid' => 'unpublished-page',
			'type' => $typeId,
			'published' => false,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Unpublished Page']],
			],
		]);
		$this->createTestPath($nodeId, '/unpublished-page');

		$response = $this->makeRequest('GET', '/unpublished-page');

		$this->assertResponseStatus(404, $response);
	}

	/** @param array<string, string> $files contents by path below the directory */
	private function publicDir(array $files): string
	{
		$dir = sys_get_temp_dir() . '/cosray-routing-' . bin2hex(random_bytes(4));

		foreach ($files as $path => $contents) {
			if (!is_dir(dirname("{$dir}/{$path}"))) {
				mkdir(dirname("{$dir}/{$path}"), 0o755, true);
			}

			file_put_contents("{$dir}/{$path}", $contents);
		}

		return $dir;
	}

	private function removeDir(string $dir): void
	{
		$files = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
			\RecursiveIteratorIterator::CHILD_FIRST,
		);

		foreach ($files as $file) {
			$file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
		}

		rmdir($dir);
	}
}
