<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Collection\TestHierarchyCollection;
use Cosray\Tests\Fixtures\Collection\TestNarrowHierarchyCollection;
use Cosray\Tests\Fixtures\Node\TestHierarchyChild;
use Cosray\Tests\Fixtures\Node\TestHierarchyParent;
use Cosray\Tests\Fixtures\Node\TestSortableParent;

final class PanelCollectionHierarchyTest extends End2EndTestCase
{
	private int $parentTypeId;
	private int $childTypeId;

	protected function setUp(): void
	{
		parent::setUp();

		$this->authenticateAs('editor');
		$this->parentTypeId = $this->createTestType('test-hierarchy-parent');
		$this->childTypeId = $this->createTestType('test-hierarchy-child');
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->node(TestHierarchyParent::class);
		$plugin->node(TestHierarchyChild::class);
		$plugin->node(TestSortableParent::class);
		$plugin->collection(TestHierarchyCollection::class);
		$plugin->collection(TestNarrowHierarchyCollection::class);

		return $plugin;
	}

	public function testHierarchyCollectionRendersRootRowsWithTreeControls(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-hierarchy-root',
			type: $this->parentTypeId,
			title: 'Panel Hierarchy Root',
		);
		$this->createHierarchyNode(
			uid: 'panel-hierarchy-child',
			type: $this->childTypeId,
			title: 'Panel Hierarchy Child',
			parent: $rootId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Hierarchy Root', $html);
		$this->assertStringNotContainsString('Panel Hierarchy Child', $html);
		$this->assertStringNotContainsString('class="col-children"', $html);
		$this->assertStringContainsString(
			'aria-label="Expand children of Panel Hierarchy Root"',
			$html,
		);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc&amp;open=panel-hierarchy-root"',
			$html,
		);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc&amp;view=list"',
			$html,
		);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc&amp;parent=panel-hierarchy-root"',
			$html,
		);
	}

	public function testExpandedAndFocusedChildrenUseTheSelectedOrder(): void
	{
		$root = $this->createHierarchyNode('sort-root', $this->parentTypeId, 'Root');
		$this->createHierarchyNode('sort-child-a', $this->childTypeId, 'Zulu', $root);
		$this->createHierarchyNode('sort-child-z', $this->childTypeId, 'Alpha', $root);
		foreach ([
			'asc' => ['sort-child-z', 'sort-child-a'],
			'desc' => ['sort-child-a', 'sort-child-z'],
		] as $direction => $children) {
			foreach ([['open' => 'sort-root'], ['parent' => 'sort-root']] as $scope) {
				$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
					'query' => [...$scope, 'sort' => 'title', 'dir' => $direction],
				]);
				$this->assertResponseOk($response);
				$this->assertHtmlNodeExists(
					'//tbody/tr[@data-uid="'
						. $children[0]
						. '"]/following-sibling::tr[1][@data-uid="'
						. $children[1]
						. '"]',
					$this->getHtmlResponse($response),
				);
			}
		}
	}

	public function testHierarchyListViewDoesNotRenderOpenedChildren(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-list-root',
			type: $this->parentTypeId,
			title: 'Panel List Root',
		);
		$this->createHierarchyNode(
			uid: 'panel-list-child',
			type: $this->childTypeId,
			title: 'Panel List Child',
			parent: $rootId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => [
				'view' => 'list',
				'open' => 'panel-list-root',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel List Root', $html);
		$this->assertStringNotContainsString('Panel List Child', $html);
		$this->assertStringNotContainsString('aria-label="Expand children of Panel List Root"', $html);
	}

	public function testHierarchyTreeRendersOpenedDirectChildren(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-tree-root',
			type: $this->parentTypeId,
			title: 'Panel Tree Root',
		);
		$childId = $this->createHierarchyNode(
			uid: 'panel-tree-child',
			type: $this->parentTypeId,
			title: 'Panel Tree Child',
			parent: $rootId,
		);
		$this->createHierarchyNode(
			uid: 'panel-tree-grandchild',
			type: $this->childTypeId,
			title: 'Panel Tree Grandchild',
			parent: $childId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => [
				'open' => 'panel-tree-root',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Tree Root', $html);
		$this->assertStringContainsString('Panel Tree Child', $html);
		$this->assertStringNotContainsString('Panel Tree Grandchild', $html);
		$this->assertStringContainsString(
			'aria-label="Collapse children of Panel Tree Root"',
			$html,
		);
	}

	public function testHierarchyTreeExpandLinksPreserveQueryState(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-tree-query-root',
			type: $this->parentTypeId,
			title: 'Panel Tree Query Root',
		);
		$this->createHierarchyNode(
			uid: 'panel-tree-query-child',
			type: $this->childTypeId,
			title: 'Panel Tree Query Child',
			parent: $rootId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => [
				'sort' => 'title',
				'dir' => 'asc',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc&amp;open=panel-tree-query-root"',
			$html,
		);
	}

	public function testHierarchySearchFindsEveryLevelWithItsPath(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-search-root',
			type: $this->parentTypeId,
			title: 'Panel Search Root',
		);
		$middleId = $this->createHierarchyNode(
			uid: 'panel-search-middle',
			type: $this->parentTypeId,
			title: 'Panel Search Middle',
			parent: $rootId,
		);
		$this->createHierarchyNode(
			uid: 'panel-search-leaf',
			type: $this->childTypeId,
			title: 'Panel Search Needle',
			parent: $middleId,
		);

		foreach (['tree', 'list'] as $view) {
			$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
				'query' => ['q' => 'Needle', 'view' => $view],
			]);

			$this->assertResponseOk($response);
			$html = $this->getHtmlResponse($response);
			$this->assertHtmlNodeCount(1, '//tbody//tr[@data-uid]', $html);
			$this->assertHtmlNodeExists(
				'//tr[@data-uid="panel-search-leaf"]//*[contains(@class, "cms-list-path")]'
					. '[normalize-space(span[1])="Panel Search Root" and normalize-space(span[3])="Panel Search Middle"]',
				$html,
			);
			// The hits list flat: no branch to open within a search.
			$this->assertHtmlNodeMissing('//tbody//*[@data-collection-toggle]', $html);
		}
	}

	public function testHierarchyTreeFiltersByStatusAcrossLevels(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-stage-root',
			type: $this->parentTypeId,
			title: 'Panel Stage Root',
		);
		$this->createTestNode([
			'uid' => 'panel-stage-draft',
			'type' => $this->childTypeId,
			'parent' => $rootId,
			'published' => false,
			'title' => ['en' => 'Panel Stage Unpublished'],
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Panel Stage Unpublished']]],
		]);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => ['stage' => 'unpublished', 'view' => 'tree'],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists(
			'//tr[@data-uid="panel-stage-draft"]//*[contains(@class, "cms-list-path")][normalize-space(span[1])="Panel Stage Root"]',
			$html,
		);
		$this->assertHtmlNodeMissing('//tr[@data-uid="panel-stage-root"]', $html);
	}

	public function testTypeFilterNarrowsEveryLevelToOneType(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-type-root',
			type: $this->parentTypeId,
			title: 'Panel Type Root',
		);
		$this->createHierarchyNode(
			uid: 'panel-type-leaf',
			type: $this->childTypeId,
			title: 'Panel Type Leaf',
			parent: $rootId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy');
		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		// A collection of several types shows each entry's type by default.
		$this->assertHtmlNodeExists('//thead//th[normalize-space()="Type"]', $html);
		$this->assertHtmlNodeExists(
			'//*[contains(@class, "cms-collection-type-menu")]//a[contains(@href, "type=test-hierarchy-child")]'
				. '[normalize-space(span[1])="Hierarchy Child" and normalize-space(span[2])="1"]',
			$html,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => ['type' => 'test-hierarchy-child', 'stage' => 'mine'],
		]);
		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		// A search keeps the chosen filters.
		$this->assertHtmlNodeExists(
			'//form[@data-live-search]/input[@name="type"][@value="test-hierarchy-child"]',
			$html,
		);
		$this->assertHtmlNodeExists('//form[@data-live-search]/input[@name="stage"][@value="mine"]', $html);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => ['type' => 'test-hierarchy-child'],
		]);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeCount(1, '//tbody//tr[@data-uid]', $html);
		$this->assertHtmlNodeExists(
			'//tr[@data-uid="panel-type-leaf"]//*[contains(@class, "cms-list-path")][normalize-space(span[1])="Panel Type Root"]',
			$html,
		);
	}

	public function testTypeFilterStaysWithinTheCollection(): void
	{
		$article = $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-article'")->first();
		$this->createTestNode([
			'uid' => 'panel-type-outsider',
			'type' => $article ? (int) $article['type'] : $this->createTestType('test-article'),
			'title' => ['en' => 'Panel Type Outsider'],
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Panel Type Outsider']]],
		]);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => ['type' => 'test-article'],
		]);
		$this->assertResponseOk($response);
		$this->assertStringNotContainsString('Panel Type Outsider', $this->getHtmlResponse($response));

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => ['type' => 'no-such-type'],
		]);
		$this->assertResponseStatus(400, $response);
	}

	public function testHierarchyTreeDoesNotRenderFakeExpandControls(): void
	{
		$this->createHierarchyNode(
			uid: 'panel-tree-leaf',
			type: $this->childTypeId,
			title: 'Panel Tree Leaf',
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Tree Leaf', $html);
		$this->assertStringNotContainsString(
			'aria-label="Expand children of Panel Tree Leaf"',
			$html,
		);
	}

	public function testHierarchyTreeOffersNoExpandControlForChildrenOutsideTheCollection(): void
	{
		$parent = $this->createHierarchyNode(
			uid: 'panel-tree-outsider-parent',
			type: $this->parentTypeId,
			title: 'Panel Tree Outsider Parent',
		);
		$article = $this->db()->execute("SELECT type FROM cms.types WHERE handle = 'test-article'")->first();
		$this->createHierarchyNode(
			uid: 'panel-tree-outsider-child',
			type: $article ? (int) $article['type'] : $this->createTestType('test-article'),
			title: 'Panel Tree Outsider Child',
			parent: $parent,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Tree Outsider Parent', $html);
		$this->assertStringNotContainsString(
			'aria-label="Expand children of Panel Tree Outsider Parent"',
			$html,
		);
	}

	public function testAListingOffersOnlyTheChildTypesItLists(): void
	{
		$this->createHierarchyNode('narrow-parent', $this->parentTypeId, 'Narrow Parent');
		$this->createHierarchyNode(
			'narrow-leaf',
			$this->createTestType('test-sortable-parent'),
			'Narrow Leaf',
		);
		$create = static fn(
			string $uid,
			string $type,
		): string => "//tr[@data-uid='{$uid}']//a[starts-with(@href, '/panel/node/create/{$type}?')]";
		$children =
			static fn(string $uid): string => "//tr[@data-uid='{$uid}']//a[contains(@href, 'parent={$uid}') and normalize-space()='Children']";

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/collection/test-hierarchy'));
		$this->assertHtmlNodeExists($create('narrow-parent', 'test-hierarchy-parent'), $html);
		$this->assertHtmlNodeExists($create('narrow-parent', 'test-hierarchy-child'), $html);

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/collection/test-narrow-hierarchy'));
		$this->assertHtmlNodeExists($create('narrow-parent', 'test-hierarchy-parent'), $html);
		$this->assertHtmlNodeMissing($create('narrow-parent', 'test-hierarchy-child'), $html);
		$this->assertHtmlNodeExists($children('narrow-parent'), $html);
		// Its only child type is not listed: nothing to create here, and no empty list to open.
		$this->assertHtmlNodeExists("//tr[@data-uid='narrow-leaf']", $html);
		$this->assertHtmlNodeMissing($create('narrow-leaf', 'test-hierarchy-child'), $html);
		$this->assertHtmlNodeMissing($children('narrow-leaf'), $html);

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/collection/test-narrow-hierarchy', [
			'query' => ['parent' => 'narrow-parent'],
		]));
		$this->assertStringContainsString('/panel/node/create/test-hierarchy-parent?', $html);
		$this->assertStringNotContainsString('/panel/node/create/test-hierarchy-child?', $html);
	}

	public function testHierarchyTreeRendersOpenedGrandchildren(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-tree-root-deep',
			type: $this->parentTypeId,
			title: 'Panel Tree Root Deep',
		);
		$childId = $this->createHierarchyNode(
			uid: 'panel-tree-child-deep',
			type: $this->parentTypeId,
			title: 'Panel Tree Child Deep',
			parent: $rootId,
		);
		$this->createHierarchyNode(
			uid: 'panel-tree-grandchild-deep',
			type: $this->childTypeId,
			title: 'Panel Tree Grandchild Deep',
			parent: $childId,
		);
		$this->createHierarchyNode(
			uid: 'panel-tree-child-deep-two',
			type: $this->childTypeId,
			title: 'Panel Tree Child Deep Two',
			parent: $rootId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => [
				'open' => 'panel-tree-root-deep,panel-tree-child-deep',
				'sort' => 'title',
				'dir' => 'asc',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Tree Root Deep', $html);
		$this->assertStringContainsString('Panel Tree Child Deep', $html);
		$this->assertStringContainsString('Panel Tree Grandchild Deep', $html);

		// The first child's sibling line runs on past its grandchild to the
		// second child, which closes the branch.
		$this->assertMatchesRegularExpression(
			'/data-uid="panel-tree-grandchild-deep"[^>]*data-last="true".*?<span class="cms-list-guide" style="--guide-depth: 1"/s',
			$html,
		);
		$this->assertMatchesRegularExpression(
			'/data-uid="panel-tree-child-deep-two"\s+data-depth="1"\s+data-last="true"/',
			$html,
		);
	}

	public function testHierarchyCollectionRendersDirectChildrenByParent(): void
	{
		$rootId = $this->createHierarchyNode(
			uid: 'panel-parent-filter',
			type: $this->parentTypeId,
			title: 'Panel Parent Filter',
		);
		$childId = $this->createHierarchyNode(
			uid: 'panel-direct-child',
			type: $this->childTypeId,
			title: 'Panel Direct Child',
			parent: $rootId,
		);
		$this->createHierarchyNode(
			uid: 'panel-grandchild',
			type: $this->childTypeId,
			title: 'Panel Grandchild',
			parent: $childId,
		);

		$response = $this->makeRequest('GET', '/panel/collection/test-hierarchy', [
			'query' => [
				'parent' => 'panel-parent-filter',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('Panel Direct Child', $html);
		$this->assertStringContainsString('<h1>Panel Parent Filter</h1>', $html);
		$this->assertStringContainsString('<span>Panel Parent Filter</span>', $html);
		$this->assertStringNotContainsString('<span>panel-parent-filter</span>', $html);
		$this->assertStringNotContainsString('Panel Grandchild', $html);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc"',
			$html,
		);
		$this->assertStringContainsString(
			'href="/panel/node/create/test-hierarchy-child?from=collection%3Atest-hierarchy&amp;list%5Bsort%5D=title&amp;list%5Bdir%5D=asc&amp;list%5Bparent%5D=panel-parent-filter&amp;parent=panel-parent-filter"',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="collection-create"]//a[starts-with(@href, "/panel/node/create/test-hierarchy-child") and normalize-space() = "Hierarchy Child"]',
			$html,
		);
		$this->assertStringContainsString('Hierarchy Parent', $html);
		$this->assertStringContainsString('Edit parent', $html);
		$this->assertStringContainsString('Show in tree', $html);
		$this->assertStringContainsString(
			'href="/panel/collection/test-hierarchy?sort=title&amp;dir=asc&amp;view=tree&amp;open=panel-parent-filter"',
			$html,
		);
	}

	private function createHierarchyNode(
		string $uid,
		int $type,
		string $title,
		?int $parent = null,
	): int {
		$data = [
			'uid' => $uid,
			'type' => $type,
			'title' => ['en' => $title],
			'content' => [
				'title' => [
					'type' => Text::class,
					'value' => ['en' => $title],
				],
			],
		];

		if ($parent !== null) {
			$data['parent'] = $parent;
		}

		return $this->createTestNode($data);
	}
}
