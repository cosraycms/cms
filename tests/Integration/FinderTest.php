<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Core\Exception\HttpError;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Option;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Node\Classes;
use Cosray\Node\Factory;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Renderer;
use Cosray\Tests\Fixtures\Node\NodeWithFailingTitle;
use Cosray\Tests\Fixtures\Node\NodeWithRenderAttribute;
use Cosray\Tests\IntegrationTestCase;
use Cosray\View\Boiler\Renderer as BoilerRenderer;
use Throwable;

final class FinderTest extends IntegrationTestCase
{
	private Types $types;

	protected function setUp(): void
	{
		parent::setUp();
		$this->types = new Types();

		$this->loadFixtures('basic-types', 'sample-nodes');
	}

	public function testFinderReturnsNodesOfSpecificType(): void
	{
		$finder = $this->createCms();
		$nodes = iterator_to_array($finder->nodes->types('test-article'));

		$this->assertGreaterThan(0, count($nodes));

		foreach ($nodes as $node) {
			$this->assertEquals('test-article', $this->types->get(Wrapper::unwrap($node)::class, 'handle'));
		}
	}

	public function testFinderLoadsNodeHandle(): void
	{
		$typeId = $this->createTestType('ordered-test-page');
		$this->createTestNode([
			'uid' => 'handled-node-uid',
			'handle' => 'handled-node',
			'type' => $typeId,
		]);

		$node = $this->createCms()->node->byUid('handled-node-uid');

		$this->assertNotNull($node);
		$this->assertSame('handled-node', $node->meta->handle);
		$this->assertSame('test-page', $node->meta->type->handle);
	}

	public function testFinderFindsNodeByHandle(): void
	{
		$typeId = $this->createTestType('ordered-test-page');
		$this->createTestNode([
			'uid' => 'by-handle-node-uid',
			'handle' => 'by-handle-node',
			'type' => $typeId,
		]);

		$node = $this->createCms()->node->byHandle('by-handle-node');

		$this->assertNotNull($node);
		$this->assertSame('by-handle-node-uid', $node->meta->uid);
		$this->assertSame('by-handle-node', $node->meta->handle);
	}

	public function testFinderFiltersByNodeHandleBuiltin(): void
	{
		$typeId = $this->createTestType('ordered-test-page');
		$this->createTestNode([
			'uid' => 'handle-filter-a',
			'handle' => 'handle-filter-target',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'handle-filter-b',
			'handle' => 'handle-filter-other',
			'type' => $typeId,
		]);

		$nodes = iterator_to_array(
			$this
				->createCms()
				->nodes()
				->published(null)
				->filter("handle = 'handle-filter-target'"),
		);

		$this->assertCount(1, $nodes);
		$this->assertSame('handle-filter-a', $nodes[0]->meta->uid);
	}

	public function testFinderFiltersByFieldEquality(): void
	{
		$nodes = iterator_to_array(
			$this
				->createCms()
				->nodes()
				->published(null)
				->filter("title = 'Test Article 1'"),
		);

		$this->assertCount(1, $nodes);
		$this->assertSame('test-article-1', $nodes[0]->meta->uid);
	}

	public function testRenderResolvesHandleBeforeUid(): void
	{
		$typeId = $this->createTestType('node-with-render-attribute');
		$this->createTestNode([
			'uid' => 'render-uid-target',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'render-handle-target',
			'handle' => 'render-uid-target',
			'type' => $typeId,
		]);

		$cms = $this->renderingCms('node-with-render-attribute', NodeWithRenderAttribute::class);

		$html = (string) $cms->render('render-uid-target', published: null);

		$this->assertSame('with render:render-handle-target:render-uid-target', trim($html));
	}

	public function testFailingRenderReachesTheErrorHandlerAsServerError(): void
	{
		$this->createTestNode([
			'uid' => 'failing-render',
			'type' => $this->createTestType('node-with-failing-title'),
		]);
		$cms = $this->renderingCms('node-with-failing-title', NodeWithFailingTitle::class);

		try {
			(string) $cms->render('failing-render', published: null);
			$this->fail('The failing render must throw.');
		} catch (Throwable $e) {
			// A client error status would also keep it out of the error log.
			$this->assertNotInstanceOf(HttpError::class, $e);
			$messages = [];

			for ($current = $e; $current !== null; $current = $current->getPrevious()) {
				$messages[] = $current->getMessage();
			}

			$this->assertContains('Title failed', $messages);
		}
	}

	public function testFinderFiltersPublishedNodes(): void
	{
		$finder = $this->createCms();
		$publishedNodes = iterator_to_array($finder->nodes->types('test-article')->published(true));
		$allNodes = iterator_to_array($finder->nodes->types('test-article')->published(null));

		$this->assertNotEmpty($publishedNodes);
		$this->assertGreaterThan(count($publishedNodes), count($allNodes));

		foreach ($publishedNodes as $node) {
			$this->assertTrue(Factory::dataFor($node)['published']);
		}
	}

	public function testFinderFiltersUnpublishedNodes(): void
	{
		$finder = $this->createCms();
		$unpublishedNodes = iterator_to_array(
			$finder
				->nodes()
				->types('test-article')
				->published(false),
		);

		$this->assertNotEmpty($unpublishedNodes);

		foreach ($unpublishedNodes as $node) {
			$this->assertFalse(Factory::dataFor($node)['published']);
		}
	}

	public function testFinderFiltersByRoutableBuiltin(): void
	{
		$typeId = $this->createTestType('routing-test-page');
		$this->createTestNode([
			'uid' => 'finder-routable-node',
			'type' => $typeId,
		]);

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('routing-test-page', 'test-article')
				->published(null)
				->filter('routable = true'),
		);

		$this->assertNotEmpty($nodes);

		foreach ($nodes as $node) {
			$this->assertTrue((bool) $this->types->get(Wrapper::unwrap($node)::class, 'routable', false));
		}
	}

	public function testFinderFiltersByRenderableBuiltin(): void
	{
		$typeId = $this->createTestType('renderable-test-page');
		$this->createTestNode([
			'uid' => 'finder-renderable-node',
			'type' => $typeId,
		]);

		$finder = $this->createCms();
		$renderable = iterator_to_array(
			$finder
				->nodes()
				->types('renderable-test-page', 'test-article')
				->published(null)
				->filter('renderable = true'),
		);
		$notRenderable = iterator_to_array(
			$finder
				->nodes()
				->types('test-article')
				->published(null)
				->filter('renderable = false'),
		);

		$this->assertNotEmpty($renderable);
		$this->assertNotEmpty($notRenderable);
	}

	public function testFinderSupportsMultipleTypes(): void
	{
		$finder = $this->createCms();
		$nodes = iterator_to_array($finder->nodes()
			->types('test-home', 'test-article'));

		$this->assertNotEmpty($nodes);

		$typeHandles = [];

		foreach ($nodes as $node) {
			$typeHandles[] = $this->types->get(Wrapper::unwrap($node)::class, 'handle');
		}

		$uniqueTypes = array_unique($typeHandles);
		$this->assertContains('test-home', $uniqueTypes);
		$this->assertContains('test-article', $uniqueTypes);
	}

	public function testFinderOrdersByField(): void
	{
		$typeId = $this->createTestType('ordered-test-page');

		// Create nodes with specific UIDs to ensure predictable ordering
		$this->createTestNode([
			'uid' => 'ordered-c',
			'type' => $typeId,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'C Title']]],
		]);
		$this->createTestNode([
			'uid' => 'ordered-a',
			'type' => $typeId,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'A Title']]],
		]);
		$this->createTestNode([
			'uid' => 'ordered-b',
			'type' => $typeId,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'B Title']]],
		]);

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('ordered-test-page')
				->order('uid ASC'),
		);

		$this->assertCount(3, $nodes);
		$this->assertEquals('ordered-a', Factory::meta($nodes[0], 'uid'));
		$this->assertEquals('ordered-b', Factory::meta($nodes[1], 'uid'));
		$this->assertEquals('ordered-c', Factory::meta($nodes[2], 'uid'));
	}

	public function testFinderLimitsResults(): void
	{
		$typeId = $this->createTestType('limit-test-page');

		for ($i = 1; $i <= 5; $i++) {
			$this->createTestNode([
				'uid' => "limit-node-{$i}",
				'type' => $typeId,
			]);
		}

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('limit-test-page')
				->limit(3),
		);

		$this->assertCount(3, $nodes);
	}

	public function testCmsNodeShortcutReturnsFilteredNodes(): void
	{
		$typeId = $this->createTestType('ordered-test-page');

		$this->createTestNode([
			'uid' => 'cms-node-shortcut-b',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'cms-node-shortcut-a',
			'type' => $typeId,
		]);

		$cms = $this->createCms();
		$nodes = $cms->node(
			"uid ~~ 'cms-node-shortcut-%'",
			types: ['ordered-test-page'],
			limit: 1,
			order: 'uid ASC',
		);

		$this->assertCount(1, $nodes);
		$this->assertSame('cms-node-shortcut-a', Factory::meta($nodes[0], 'uid'));
	}

	public function testFinderAppliesOffset(): void
	{
		$typeId = $this->createTestType('limit-test-page');

		for ($i = 1; $i <= 5; $i++) {
			$this->createTestNode([
				'uid' => "offset-node-{$i}",
				'type' => $typeId,
			]);
		}

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('limit-test-page')
				->order('uid ASC')
				->limit(2)
				->offset(2),
		);

		$this->assertCount(2, $nodes);
		$this->assertEquals('offset-node-3', Factory::meta($nodes[0], 'uid'));
		$this->assertEquals('offset-node-4', Factory::meta($nodes[1], 'uid'));
	}

	public function testFinderCountIgnoresOffsetAndLimit(): void
	{
		$typeId = $this->createTestType('ordered-test-page');

		for ($i = 1; $i <= 4; $i++) {
			$this->createTestNode([
				'uid' => "count-node-{$i}",
				'type' => $typeId,
			]);
		}

		$finder = $this
			->createCms()
			->nodes()
			->types('ordered-test-page')
			->order('uid ASC')
			->limit(1)
			->offset(2);

		$this->assertSame(4, $finder->count());
		$this->assertCount(1, iterator_to_array($finder));
	}

	public function testFinderSearchesAcrossFields(): void
	{
		$typeId = $this->createTestType('ordered-test-page');

		$this->createTestNode([
			'uid' => 'search-node-alpha',
			'type' => $typeId,
			'title' => ['en' => 'Alpha story'],
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Alpha story']],
			],
		]);
		$this->createTestNode([
			'uid' => 'search-node-beta',
			'type' => $typeId,
			'title' => ['en' => 'Beta story'],
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => 'Beta story']],
			],
		]);

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('ordered-test-page')
				->order('uid ASC')
				->search('search ALPHA', ['uid', 'title']),
		);

		$this->assertCount(1, $nodes);
		$this->assertSame('search-node-alpha', Factory::meta($nodes[0], 'uid'));
	}

	public function testFinderSearchesAnOptionFieldByValueAndLabel(): void
	{
		$labelled = $this->createTestType('test-labelled-options');
		$other = $this->createTestType('ordered-test-page');
		$option = static fn(string $value): array => ['type' => Option::class, 'value' => ['zxx' => $value]];

		foreach ([
			'room-single' => [$labelled, ['room' => $option('single'), 'size' => $option('s')]],
			'room-double' => [$labelled, ['room' => $option('double'), 'size' => $option('l')]],
			'room-other' => [$other, ['room' => $option('l')]],
		] as $uid => [$type, $content]) {
			$this->createTestNode(['uid' => $uid, 'type' => $type, 'content' => $content]);
		}

		$search = fn(string $query, string ...$types): array => array_map(
			static fn(object $node): string => Factory::meta($node, 'uid'),
			iterator_to_array(
				$this->createCms()->nodes()->types(...$types)->search($query, ['room', 'size'])->order('uid'),
			),
		);

		$this->assertSame(['room-double'], $search('large', 'test-labelled-options', 'ordered-test-page'));
		$this->assertSame(['room-double'], $search('double room', 'test-labelled-options'));
		$this->assertSame(['room-single'], $search('single', 'test-labelled-options'));
		// Labels belong to the type that declares them.
		$this->assertSame([], $search('large', 'ordered-test-page'));
	}

	public function testFinderSearchesMaterializedTitleValues(): void
	{
		$typeId = $this->createTestType('ordered-test-page');

		// Computed titles exist only in the materialized column, not as a content field.
		foreach ([
			'computed-a' => ['en' => 'Frost · Station Fürstenberg', 'de' => 'Frost · Station Fürstenberg'],
			'computed-b' => ['en' => 'Frost · Station Bruchsal'],
		] as $uid => $title) {
			$this->createTestNode(['uid' => $uid, 'type' => $typeId]);
			$this->db()->execute(
				'UPDATE cms.nodes SET title = :title::jsonb WHERE uid = :uid',
				['uid' => $uid, 'title' => json_encode($title)],
			)->run();
		}

		$nodes = iterator_to_array(
			$this
				->createCms()
				->nodes()
				->types('ordered-test-page')
				->search('station fürstenberg', ['uid', 'title']),
		);

		$this->assertCount(1, $nodes);
		$this->assertSame('computed-a', Factory::meta($nodes[0], 'uid'));
		$this->assertSame(0, $this->createCms()->nodes()->types('ordered-test-page')->searchTitle('de')->count());
	}

	public function testFinderFiltersHiddenNodes(): void
	{
		$typeId = $this->createTestType('hidden-test-page');

		$this->createTestNode([
			'uid' => 'visible-node',
			'type' => $typeId,
			'hidden' => false,
		]);

		$this->createTestNode([
			'uid' => 'hidden-node',
			'type' => $typeId,
			'hidden' => true,
		]);

		$finder = $this->createCms();
		$visibleNodes = iterator_to_array(
			$finder
				->nodes()
				->types('hidden-test-page')
				->hidden(false),
		);

		$this->assertCount(1, $visibleNodes);
		$this->assertEquals('visible-node', Factory::meta($visibleNodes[0], 'uid'));
	}

	public function testFinderRootsReturnsOnlyRootNodes(): void
	{
		$typeId = $this->createTestType('nested-test-page');

		$this->createTestNode([
			'uid' => 'roots-root-a',
			'type' => $typeId,
		]);
		$parentId = $this->createTestNode([
			'uid' => 'roots-parent',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'roots-child',
			'type' => $typeId,
			'parent' => $parentId,
		]);

		$finder = $this->createCms();
		$nodes = iterator_to_array(
			$finder
				->nodes()
				->types('nested-test-page')
				->published(null)
				->roots()
				->order('uid ASC'),
		);

		$uids = [];

		foreach ($nodes as $node) {
			$uids[] = (string) Factory::meta($node, 'uid');
		}

		$this->assertContains('roots-parent', $uids);
		$this->assertContains('roots-root-a', $uids);
		$this->assertNotContains('roots-child', $uids);
	}

	public function testFinderChildrenOfReturnsOnlyDirectChildren(): void
	{
		$typeId = $this->createTestType('nested-test-page');

		$parentId = $this->createTestNode([
			'uid' => 'children-parent',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'children-a',
			'type' => $typeId,
			'parent' => $parentId,
		]);
		$childParentId = $this->createTestNode([
			'uid' => 'children-b',
			'type' => $typeId,
			'parent' => $parentId,
		]);
		$this->createTestNode([
			'uid' => 'children-grandchild',
			'type' => $typeId,
			'parent' => $childParentId,
		]);

		$finder = $this->createCms();
		$directChildren = iterator_to_array(
			$finder
				->nodes()
				->types('nested-test-page')
				->published(null)
				->childrenOf('children-parent')
				->order('uid ASC'),
		);

		$uids = [];

		foreach ($directChildren as $node) {
			$uids[] = (string) Factory::meta($node, 'uid');
		}

		$this->assertSame(['children-a', 'children-b'], $uids);

		$filtered = iterator_to_array(
			$finder
				->nodes()
				->types('nested-test-page')
				->published(null)
				->filter("parent = 'children-parent'")
				->order('uid ASC'),
		);

		$filteredUids = [];

		foreach ($filtered as $node) {
			$filteredUids[] = (string) Factory::meta($node, 'uid');
		}

		$this->assertSame(['children-a', 'children-b'], $filteredUids);
	}

	public function testNodeChildrenReturnsDirectChildren(): void
	{
		$typeId = $this->createTestType('nested-test-page');

		$parentId = $this->createTestNode([
			'uid' => 'node-children-parent',
			'type' => $typeId,
		]);
		$childA = $this->createTestNode([
			'uid' => 'node-children-a',
			'type' => $typeId,
			'parent' => $parentId,
		]);
		$this->createTestNode([
			'uid' => 'node-children-b',
			'type' => $typeId,
			'parent' => $parentId,
			'published' => false,
		]);
		$this->createTestNode([
			'uid' => 'node-children-c',
			'type' => $typeId,
			'parent' => $childA,
		]);

		$cms = $this->createCms();
		$parent = $cms->node->byUid('node-children-parent', published: null);

		$this->assertNotNull($parent);

		$children = iterator_to_array($parent->children()->order('uid ASC'));

		$uids = [];

		foreach ($children as $child) {
			$uids[] = (string) Factory::meta($child, 'uid');
		}

		$this->assertSame(['node-children-a', 'node-children-b'], $uids);
	}

	public function testNodeChildrenAppliesDslQuery(): void
	{
		$typeId = $this->createTestType('nested-test-page');

		$parentId = $this->createTestNode([
			'uid' => 'node-dsl-parent',
			'type' => $typeId,
		]);
		$this->createTestNode([
			'uid' => 'node-dsl-alpha',
			'type' => $typeId,
			'parent' => $parentId,
			'published' => true,
		]);
		$this->createTestNode([
			'uid' => 'node-dsl-beta',
			'type' => $typeId,
			'parent' => $parentId,
			'published' => false,
		]);
		$this->createTestNode([
			'uid' => 'node-other-gamma',
			'type' => $typeId,
			'parent' => $parentId,
			'published' => true,
		]);

		$cms = $this->createCms();
		$parent = $cms->node->byUid('node-dsl-parent', published: null);

		$this->assertNotNull($parent);

		$children = iterator_to_array(
			$parent
				->children("published = true & uid ~~ 'node-dsl-%'")
				->order('uid ASC'),
		);

		$this->assertCount(1, $children);
		$this->assertSame('node-dsl-alpha', Factory::meta($children[0], 'uid'));
	}

	public function testFinderReturnsEmptyArrayWhenNoResults(): void
	{
		$finder = $this->createCms();
		$nodes = iterator_to_array($finder->nodes()->types('non-existent-type'));

		$this->assertIsArray($nodes);
		$this->assertEmpty($nodes);
	}

	public function testFinderWithFixtureData(): void
	{
		$finder = $this->createCms();
		$homepage = iterator_to_array($finder->nodes()->types('test-home'));

		$this->assertNotEmpty($homepage);

		$homepageNode = null;

		foreach ($homepage as $node) {
			if (Factory::meta($node, 'uid') !== 'test-homepage') {
				continue;
			}

			$homepageNode = $node;
			break;
		}

		$this->assertNotNull($homepageNode, 'test-homepage node should exist');
		$this->assertTrue(Factory::dataFor($homepageNode)['published']);

		$content = Factory::dataFor($homepageNode)['content'];
		$this->assertArrayHasKey('title', $content);
		$this->assertEquals('Testhomepage', $content['title']['value']['de']);
		$this->assertEquals('Test Homepage', $content['title']['value']['en']);
	}

	public function testWorkingCopyOverlaysDraftContentHandleAndPaths(): void
	{
		$typeId = $this->createTestType('renderable-test-page');
		$nodeId = $this->createTestNode([
			'uid' => 'finder-working-node',
			'type' => $typeId,
			'published' => true,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);
		$this->createTestPath($nodeId, '/finder-live');
		$this->createTestDraft(
			$nodeId,
			['title' => ['type' => Text::class, 'value' => ['en' => 'Working']]],
			['handle' => 'drafted', 'paths' => ['en' => '/finder-drafted']],
		);
		$cms = $this->createCms();

		$live = $cms->node->byUid('finder-working-node');
		$working = $cms->node->working('finder-working-node');

		$this->assertNotNull($live);
		$this->assertNotNull($working);
		$this->assertSame('Live', $live->title());
		$this->assertSame('/finder-live', $live->path());
		$this->assertNull($live->meta->get('handle'));
		$this->assertSame('Working', $working->title());
		$this->assertSame('/finder-drafted', $working->path());
		$this->assertSame('drafted', $working->meta->get('handle'));
		$this->assertSame(1, $working->meta->get('draft')['editor']);
		$this->assertSame(1, $live->meta->get('draft')['editor']);
	}

	public function testChangesBuiltinFiltersNodesWithAWorkingCopy(): void
	{
		$typeId = $this->createTestType('renderable-test-page');
		$this->createTestNode(['uid' => 'finder-changes-clean', 'type' => $typeId]);
		$nodeId = $this->createTestNode(['uid' => 'finder-changes-dirty', 'type' => $typeId]);
		$this->createTestDraft($nodeId, []);
		$finder = $this->createCms();

		$dirty = $finder->nodes()->types('renderable-test-page')->filter('changes = true');
		$clean = $finder->nodes()->types('renderable-test-page')->filter('changes = false');

		$this->assertSame(1, $dirty->count());
		$this->assertSame(['finder-changes-dirty'], array_map(
			static fn(Wrapper $node): string => $node->meta->uid,
			iterator_to_array($dirty),
		));
		$this->assertNull(iterator_to_array($clean)[0]->meta->get('draft'));
	}

	/** @param class-string $class */
	private function renderingCms(string $handle, string $class): Cms
	{
		$container = $this->container();
		$container->instance(Classes::class)->add($handle, $class);
		$container
			->tag(Renderer::class)
			->add('view', BoilerRenderer::class)
			->args(
				dirs: self::root() . '/tests/Fixtures/templates',
				autoescape: false,
			);
		$context = new Context(
			$this->db(),
			$this->request(),
			$this->config(['path.views' => '/tests/Fixtures/templates']),
			$container,
			$this->factory(),
		);

		return new Cms($context, Services::withDefaults());
	}
}
