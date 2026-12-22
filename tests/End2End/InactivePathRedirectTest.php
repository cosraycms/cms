<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class InactivePathRedirectTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();

		$this->loadFixtures('basic-types');
	}

	public function testInactivePathRedirectsToActivePath(): void
	{
		[$initialPath, $updatedPath] = $this->movedNode();

		$response = $this->makeRequest('GET', $initialPath);

		$this->assertResponseStatus(301, $response);
		$this->assertResponseHeaderEquals('Location', $updatedPath, $response);
		// The app keeps serving: the redirect is a response, not an exit.
		$this->assertResponseStatus(404, $this->makeRequest('GET', '/test/never-existed-' . uniqid()));
	}

	public function testRedirectKeepsQueryString(): void
	{
		[$initialPath, $updatedPath] = $this->movedNode();

		$response = $this->makeRequest('GET', $initialPath, [
			'query' => ['mode' => 'year', 'year' => '2024'],
		]);

		$this->assertResponseStatus(301, $response);
		$this->assertResponseHeaderEquals('Location', $updatedPath . '?mode=year&year=2024', $response);
	}

	public function testRedirectKeepsUrlPrefix(): void
	{
		$this->app = $this->createApp(['app.url_prefix' => '/site']);
		[$initialPath, $updatedPath] = $this->movedNode();

		$response = $this->makeRequest('GET', '/site' . $initialPath);

		$this->assertResponseStatus(301, $response);
		$this->assertResponseHeaderEquals('Location', '/site' . $updatedPath, $response);
	}

	/** @return array{string, string} the node's former path and its active one */
	private function movedNode(): array
	{
		$this->authenticateAs('editor');

		$typeHandle = 'inactive-path-page-' . uniqid();
		$typeId = $this->createTestType($typeHandle);
		$uid = 'inactive-path-node-' . uniqid();
		$nodeId = $this->createTestNode([
			'uid' => $uid,
			'type' => $typeId,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Inactive Path Node']],
			],
		]);
		$initialPath = '/test/inactive-path-initial-' . uniqid();
		$updatedPath = '/test/inactive-path-updated-' . uniqid();
		$this->createTestPath($nodeId, $initialPath);

		$updateData = [
			'uid' => $uid,
			'published' => true,
			'locked' => false,
			'hidden' => false,
			'paths' => [
				'en' => $updatedPath,
			],
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Inactive Path Node']],
			],
		];

		$db = $this->db();
		$oldPathRow = $db->execute(
			'SELECT path, locale FROM cms.url_paths WHERE node = :node ORDER BY created DESC LIMIT 1',
			['node' => $nodeId],
		)->one();
		$this->assertNotEmpty($oldPathRow);
		$db->execute(
			'UPDATE cms.url_paths SET inactive = now(), editor = :editor WHERE path = :path AND locale = :locale',
			[
				'editor' => 1,
				'path' => $oldPathRow['path'],
				'locale' => $oldPathRow['locale'],
			],
		)->run();
		$db->execute(
			'INSERT INTO cms.url_paths (node, path, locale, creator, editor) VALUES (:node, :path, :locale, :creator, :editor)',
			[
				'node' => $nodeId,
				'path' => $updatedPath,
				'locale' => 'en',
				'creator' => 1,
				'editor' => 1,
			],
		)->run();

		$pathRow = $db->execute(
			'SELECT path, inactive FROM cms.url_paths WHERE path = :path',
			['path' => $initialPath],
		)->one();
		$this->assertNotEmpty($pathRow);
		$this->assertNotNull($pathRow['inactive']);
		$activePathRow = $db->execute(
			'SELECT path FROM cms.url_paths WHERE node = :node AND inactive IS NULL',
			['node' => $nodeId],
		)->one();
		$this->assertSame($updatedPath, $activePathRow['path'] ?? null);

		return [$initialPath, $updatedPath];
	}
}
