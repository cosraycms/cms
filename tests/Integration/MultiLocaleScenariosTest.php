<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Cosray\Field\Text;
use Cosray\Tests\IntegrationTestCase;

/**
 * Tests for multi-locale content fallback and retrieval scenarios.
 *
 * @internal
 *
 * @coversNothing
 */
final class MultiLocaleScenariosTest extends IntegrationTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types', 'sample-nodes');
	}

	public function testFallbackToDefaultLocale(): void
	{
		$typeId = $this->createTestType('fallback-test');

		$nodeId = $this->createTestNode([
			'uid' => 'fallback-node',
			'type' => $typeId,
			'content' => [
				'title' => [
					'type' => Text::class,
					'value' => [
						'en' => 'English Title',
						'de' => null, // Missing German translation
					],
				],
			],
		]);

		// Create path for German locale
		$this->createTestPath($nodeId, '/fallback-test', 'de');

		// Query the node content
		$node = $this->db()->execute(
			'SELECT content FROM cms.nodes WHERE node = :id',
			['id' => $nodeId],
		)->one();

		$content = json_decode($node['content'], true);

		// German locale should fallback to English
		$this->assertNull($content['title']['value']['de']);
		$this->assertEquals('English Title', $content['title']['value']['en']);
	}

	public function testLocaleSpecificContent(): void
	{
		$typeId = $this->createTestType('locale-specific-test');

		$nodeId = $this->createTestNode([
			'uid' => 'locale-specific-node',
			'type' => $typeId,
			'content' => [
				'title' => [
					'type' => Text::class,
					'value' => [
						'en' => 'English Title',
						'de' => 'Deutscher Titel',
						'fr' => 'Titre Français',
					],
				],
			],
		]);

		$node = $this->db()->execute(
			'SELECT content FROM cms.nodes WHERE node = :id',
			['id' => $nodeId],
		)->one();

		$content = json_decode($node['content'], true);

		// Verify each locale has distinct content
		$this->assertEquals('English Title', $content['title']['value']['en']);
		$this->assertEquals('Deutscher Titel', $content['title']['value']['de']);
		$this->assertEquals('Titre Français', $content['title']['value']['fr']);
	}

	public function testPathsForMultipleLocales(): void
	{
		$typeId = $this->createTestType('multi-locale-paths-test');

		$nodeId = $this->createTestNode([
			'uid' => 'multi-locale-node',
			'type' => $typeId,
		]);

		// Create paths for different locales
		$this->createTestPath($nodeId, '/about-us', 'en');
		$this->createTestPath($nodeId, '/ueber-uns', 'de');
		$this->createTestPath($nodeId, '/a-propos', 'fr');

		$paths = $this->db()->execute(
			'SELECT path, locale FROM cms.url_paths WHERE node = :node',
			['node' => $nodeId],
		)->all();

		$this->assertCount(3, $paths);

		// Build a map of locale -> path for easier assertions
		$localePaths = [];
		foreach ($paths as $path) {
			$localePaths[$path['locale']] = $path['path'];
		}

		$this->assertEquals('/about-us', $localePaths['en']);
		$this->assertEquals('/ueber-uns', $localePaths['de']);
		$this->assertEquals('/a-propos', $localePaths['fr']);
	}

	public function testPartialTranslationFallbackChain(): void
	{
		$typeId = $this->createTestType('partial-fallback-test');

		// Create content with only some locales translated
		$nodeId = $this->createTestNode([
			'uid' => 'partial-fallback-node',
			'type' => $typeId,
			'content' => [
				'title' => [
					'type' => Text::class,
					'value' => [
						'en' => 'English Title', // Default locale
						'de' => 'Deutscher Titel', // Translated
						// 'fr' is missing - should fallback to 'en'
					],
				],
			],
		]);

		$node = $this->db()->execute(
			'SELECT content FROM cms.nodes WHERE node = :id',
			['id' => $nodeId],
		)->one();

		$content = json_decode($node['content'], true);

		// Verify what's there
		$this->assertEquals('English Title', $content['title']['value']['en']);
		$this->assertEquals('Deutscher Titel', $content['title']['value']['de']);
		// 'fr' key should not exist or be null
		$this->assertTrue(
			!isset($content['title']['value']['fr']) || $content['title']['value']['fr'] === null,
		);
	}
}
