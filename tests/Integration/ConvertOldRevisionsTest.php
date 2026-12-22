<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Quma\Environment;
use Cosray\Block;
use Cosray\Field;
use Cosray\LegacyRichtext\Converter;
use Cosray\Node\Classes;
use Cosray\Tests\Fixtures\Node\TestMediaDocument;
use Cosray\Tests\IntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class ConvertOldRevisionsTest extends IntegrationTestCase
{
	private int $node;

	protected function setUp(): void
	{
		parent::setUp();
		$this->node = $this->createTestNode([
			'uid' => 'old-revisions',
			'type' => $this->createTestType('test-media-document'),
			'content' => ['category' => ['type' => Field\Option::class, 'value' => ['zxx' => 'news']]],
		]);
	}

	public function testOldRevisionsTakeTheCurrentShape(): void
	{
		$target = $this->createTestNode(['uid' => 'old-link-target', 'type' => $this->createTestType('test-page')]);
		$this->createTestPath($target, '/target');
		$current = $this->revisions();
		$old = $this->oldRevision([
			'body' => [
				'type' => 'richtext',
				'value' => [
					'en' =>
						'<p class="MsoNormal" style="text-align: start">One <a href="/target">two</a> '
							. '<a href="javascript:alert(1)">three</a></p>',
					'de' => '',
				],
			],
			'gallery' => [
				'type' => 'image',
				'files' => [['uid' => 'asset-a', 'alt' => 'Alt text', 'title' => '']],
			],
			'category' => ['type' => 'option', 'value' => 'blog'],
			'contentBlocks' => [
				'type' => 'blocks',
				'columns' => 12,
				'minCellWidth' => 1,
				'value' => [
					'en' => [[
						'uid' => 'typed-row',
						'type' => Block\RichText::class,
						'layout' => ['colspan' => 6, 'rowspan' => 1, 'colstart' => null],
						'fields' => [
							'text' => ['type' => Field\RichText::class, 'value' => ['zxx' => '<p>Block text</p>']],
						],
					]],
				],
			],
		]);

		$this->expectOutputRegex('/^Converted 1 old revisions, linked 0 /');
		$this->migrate();

		$content = $this->revisions()[$old];
		$this->assertEquals(
			[
				'type' => 'doc',
				'content' => [[
					'type' => 'paragraph',
					'content' => [
						['type' => 'text', 'text' => 'One '],
						[
							'type' => 'text',
							'text' => 'two',
							'marks' => [['type' => 'link', 'attrs' => ['node' => 'old-link-target']]],
						],
						['type' => 'text', 'text' => ' three'],
					],
				]],
			],
			$content['body']['value']['en'],
		);
		$this->assertNull($content['body']['value']['de']);
		$this->assertSame('cosray-richtext', $content['body']['format']);
		$this->assertSame(
			['zxx' => [['uid' => 'asset-a', 'meta' => ['alt' => ['zxx' => 'Alt text']]]]],
			$content['gallery']['value'],
		);
		$this->assertSame(Field\Option::class, $content['category']['type']);
		$this->assertSame(['zxx' => 'blog'], $content['category']['value']);
		$row = $content['contentBlocks']['value']['en'][0];
		$this->assertSame('typed-row', $row['uid']);
		$this->assertSame(6, $row['layout']['colspan']);
		$this->assertSame('doc', $row['fields']['text']['value']['zxx']['type']);

		$this->assertSame($current, array_diff_key($this->revisions(), [$old => true]));
	}

	public function testMenuItemsAreLinkedToTheNodeOfTheirAddress(): void
	{
		$this->createTestPath($this->node, '/page');
		$this->db()->execute("INSERT INTO cms.menus (menu, description) VALUES ('old-menu', '{}')")->run();
		$this->menuItem('old-item-page', ['type' => 'node', 'node' => 0, 'path' => ['en' => '/page']]);
		$this->menuItem('old-item-file', ['type' => 'node', 'node' => 0, 'path' => ['en' => '/assets/a.pdf']]);
		$this->menuItem('new-item', ['type' => 'node', 'node' => 'old-revisions']);

		$this->expectOutputString(
			"Converted 0 old revisions, linked 1 menu items to their node, turned 1 into addresses\n",
		);
		$this->migrate();

		$this->assertEquals(
			['node' => 'old-revisions', 'path' => ['en' => '/page'], 'type' => 'node'],
			$this->menuData('old-item-page'),
		);
		$this->assertEquals(
			['path' => ['en' => '/assets/a.pdf'], 'type' => 'url'],
			$this->menuData('old-item-file'),
		);
		$this->assertEquals(['node' => 'old-revisions', 'type' => 'node'], $this->menuData('new-item'));
	}

	public function testCurrentContentStaysAsItIs(): void
	{
		$before = $this->revisions();

		$this->expectOutputString('');
		$this->migrate();

		$this->assertSame($before, $this->revisions());
	}

	private function migrate(): void
	{
		$class = 'Quma\\Migrations\\M261222_184000_ConvertOldRevisions\\Migration';

		if (!class_exists($class)) {
			require self::root() . '/db/migrations/update/261222-184000-convert-old-revisions.php';
		}

		$classes = new Classes();
		$classes->add('test-media-document', TestMediaDocument::class);
		new $class($this->db(), $this->config(), $classes, new Converter())->run(new Environment($this->conn()));
	}

	/** @param array<string, mixed> $content */
	private function oldRevision(array $content): int
	{
		return (int) $this->db()->execute(
			'INSERT INTO cms.revisions (node, editor, content, settings)
			VALUES (:node, 1, :content::jsonb, :settings::jsonb) RETURNING revision',
			['node' => $this->node, 'content' => json_encode($content), 'settings' => '{}'],
		)->one()['revision'];
	}

	/** @return array<int, array<string, mixed>> */
	private function revisions(): array
	{
		$rows = $this->db()->execute('SELECT revision, content FROM cms.revisions ORDER BY revision')->all();

		return array_map(
			static fn(string $content): array => json_decode($content, true),
			array_column($rows, 'content', 'revision'),
		);
	}

	/** @param array<string, mixed> $data */
	private function menuItem(string $item, array $data): void
	{
		$this->db()->execute(
			"INSERT INTO cms.menu_items (item, menu, position, data) VALUES (:item, 'old-menu', 1, :data::jsonb)",
			['item' => $item, 'data' => json_encode($data)],
		)->run();
	}

	/** @return array<string, mixed> */
	private function menuData(string $item): array
	{
		$row = $this->db()->execute('SELECT data FROM cms.menu_items WHERE item = :item', ['item' => $item])->one();

		return json_decode((string) $row['data'], true);
	}
}
