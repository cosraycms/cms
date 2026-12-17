<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Block as Builtin;
use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Blocks;
use Cosray\Field\Image;
use Cosray\Field\Textarea;
use Cosray\Panel\Client;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Block\TextBlock;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;
use Cosray\Tests\Fixtures\Node\TestConditionalDocument;
use Cosray\Tests\Fixtures\Node\TestEmbeddedDocument;
use Cosray\Tests\Fixtures\Node\TestEntry;
use Cosray\Tests\Fixtures\Node\TestNodeWithEntries;

final class PanelEditorRouteTest extends End2EndTestCase
{
	private ?int $articleTypeId = null;

	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->section('Inhalt')->collection(TestArticlesCollection::class);
		$plugin->node(TestConditionalDocument::class);
		$plugin->node(TestEmbeddedDocument::class);
		$plugin->node(TestNodeWithEntries::class);

		return $plugin;
	}

	public function testEntriesRenderAsServerRenderedTypedRepeater(): void
	{
		$this->authenticateAs('editor');
		$entriesType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-node-with-entries'",
		)->first();
		$typeId = $entriesType
			? (int) $entriesType['type']
			: $this->createTestType('test-node-with-entries');
		$this->createTestNode([
			'uid' => 'panel-editor-entries',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['zxx' => 'With entries']],
				'entries' => [
					'type' => \Cosray\Field\Entries::class,
					'value' => [
						'zxx' => [
							[
								'uid' => 'entry-a',
								'type' => TestEntry::class,
								'fields' => [
									'title' => [
										'type' => \Cosray\Field\Text::class,
										'value' => ['en' => 'First entry'],
									],
								],
							],
						],
					],
				],
			],
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-entries');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);

		$base = 'content[entries][value][zxx]';
		$this->assertStringContainsString('class="cms-entries"', $html);
		$this->assertStringContainsString('data-name="' . $base . '"', $html);
		$this->assertStringContainsString('name="' . $base . '[0][uid]"', $html);
		$this->assertStringContainsString('value="entry-a"', $html);
		// Sub-fields render through the regular wrapper at the row's root.
		$this->assertStringContainsString('name="' . $base . '[0][fields][title][value][en]"', $html);
		// Element controls inside rows go through the form host at a deep name.
		$this->assertStringContainsString('name="' . $base . '[0][fields][content][json]"', $html);
		// Nested translated fields still enable the one node-wide control.
		$this->assertHtmlNodeExists(
			'//*[@data-content-locale-control]/*[@data-content-locale-option="de"]',
			$html,
		);
		// The server renders the entry title from the first text value.
		$this->assertStringContainsString('First entry', $html);
		// One inert template per allowed type with the stamp placeholder.
		$this->assertStringContainsString(
			'data-repeater-template="' . TestEntry::class . '"',
			$html,
		);
		$this->assertStringContainsString('name="' . $base . '[__i__][uid]"', $html);
		$this->assertStringContainsString('data-repeater-add="' . TestEntry::class . '"', $html);
	}

	public function testBlocksRenderAsServerRenderedTypedRepeaterWithAGrid(): void
	{
		$this->authenticateAs('editor');
		$mediaType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-media-document'",
		)->first();
		$typeId = $mediaType ? (int) $mediaType['type'] : $this->createTestType('test-media-document');
		// Encoded up front: the helper's legacy normalizer would rewrite typed rows.
		$this->createTestNode([
			'uid' => 'panel-editor-blocks',
			'type' => $typeId,
			'published' => true,
			'content' => json_encode([
				'contentBlocks' => [
					'type' => Blocks::class,
					'value' => [
						'en' => [
							[
								'uid' => 'block-a',
								'type' => TextBlock::class,
								'layout' => ['colspan' => 6, 'rowspan' => 2, 'col' => 4, 'row' => 1],
								'fields' => [
									'text' => ['type' => Textarea::class, 'value' => ['zxx' => 'First block']],
								],
								'meta' => ['class' => ['zxx' => 'wide']],
							],
							[
								'uid' => 'block-gone',
								'type' => 'Acme\\Gone',
								'layout' => ['colspan' => 12, 'rowspan' => 1, 'col' => 1, 'row' => 3],
								'fields' => [],
							],
						],
						'de' => [],
					],
				],
			]),
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-blocks');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);

		// Asymmetric: one list per locale, switched by the node control.
		$en = 'content[contentBlocks][value][en]';
		$this->assertHtmlNodeExists(
			'//*[@data-content-locale-control]/*[@data-content-locale-option="de"]',
			$html,
		);
		$this->assertStringContainsString('data-name="' . $en . '"', $html);
		$this->assertStringContainsString('data-name="content[contentBlocks][value][de]"', $html);
		$this->assertSame(2, substr_count($html, 'data-blocks-locale'));
		$this->assertSame(2, substr_count($html, 'data-blocks-fallback-source'));
		$this->assertStringContainsString(
			'class="cms-blocks-editor is-grid" data-repeater data-name="'
				. $en
				. '" data-id="field-contentBlocks-en" data-columns="12" data-min="2" data-ghost-label="Add block here"'
				. ' style="--columns: 12"',
			preg_replace('/\s+/', ' ', $html) ?? '',
		);
		// The row: uid, type and layout as hidden inputs, the layout on the
		// row as custom properties, the block meta in the row's own dialog.
		$this->assertStringContainsString('name="' . $en . '[0][uid]"', $html);
		$this->assertStringContainsString('value="block-a"', $html);
		$this->assertStringContainsString('value="' . TextBlock::class . '"', $html);
		$this->assertStringContainsString('name="' . $en . '[0][layout][colspan]"', $html);
		$this->assertStringContainsString('data-layout="col"', $html);
		$this->assertStringContainsString('style="--colspan: 6; --rowspan: 2; --col: 4; --row: 1"', $html);
		// The grid the value was placed on is saved with it, the default for a value without one.
		$this->assertHtmlNodeExists(
			'//input[@type="hidden"][@name="content[contentBlocks][columns]"][@value="12"]',
			$html,
		);
		$this->assertStringContainsString('name="' . $en . '[0][fields][text][value][zxx]"', $html);
		$this->assertStringContainsString('First block', $html);
		$this->assertStringContainsString('name="' . $en . '[0][meta][class][zxx]"', $html);
		$this->assertStringContainsString('value="wide"', $html);
		$this->assertStringContainsString('name="' . $en . '[0][meta][id][zxx]"', $html);
		// A block with one field hides that field's label. A field's own meta
		// group moves into the block's settings dialog, so no meta button
		// sits in the content and the label row goes with it.
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="'
				. TextBlock::class
				. '"]'
				. '//div[contains(@class, "cms-field")]/label[contains(@class, "cms-sr-only")]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\Youtube"]'
				. '//div[contains(@class, "cms-field")]/label[contains(@class, "cms-sr-only")]',
			$html,
		);
		$this->assertHtmlNodeMissing(
			'//template[@data-repeater-template="Cosray\\Block\\Youtube"]//div[contains(@class, "cms-field")]//*[@data-dialog-open="meta"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\Youtube"]//div[@data-youtube][@style="--ratio: 16 / 9"]'
				. '[iframe[@data-youtube-player][@hidden]][div[@data-youtube-entry]/input[@type="text"][@placeholder]]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\Youtube"]/div/dialog[@data-dialog="meta"]'
				. '//input[@name="'
				. $en
				. '[__i__][fields][video][meta][aspectRatioX][zxx]"]',
			$html,
		);
		// An element sub-field gets a slot in the block's dialog for the
		// controls it keeps out of the content.
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\RichText"]/div/dialog[@data-dialog="meta"]'
				. '//*[@data-settings-slot="text"]',
			$html,
		);
		// A row of a type no longer offered renders without inputs.
		$this->assertStringContainsString('Unknown block type: Acme\Gone', $html);
		$this->assertStringNotContainsString('value="block-gone"', $html);
		// Templates per offered type, the picker in the footer and one
		// inserter per row offering before and after; the row's action
		// menu inserts nothing.
		$this->assertStringContainsString('data-repeater-template="' . Builtin\Heading::class . '"', $html);
		$this->assertStringContainsString('name="' . $en . '[__i__][layout][colspan]"', $html);
		$this->assertStringContainsString(
			'data-repeater-add="' . Builtin\RichText::class . '" data-repeater-insert="append"',
			preg_replace('/\s+/', ' ', $html) ?? '',
		);
		$this->assertHtmlNodeExists(
			'//div[@data-repeater-row]//div[@data-action-menu]//button[@data-repeater-add][@data-repeater-insert="before"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//div[@data-repeater-row]//div[@data-action-menu]//button[@data-repeater-add][@data-repeater-insert="after"]',
			$html,
		);
		$this->assertHtmlNodeExists('//*[@data-action-menu]/button[@data-repeater-duplicate]', $html);
		$this->assertHtmlNodeMissing(
			'//*[@data-action-menu][button[@data-repeater-duplicate]]//*[@data-repeater-insert]',
			$html,
		);
		$this->assertHtmlNodeExists('//span[@data-repeater-grip][@tabindex="0"][@aria-keyshortcuts]', $html);
		// A single-field block is bare: its control renders as content.
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="' . TextBlock::class . '"]/div[contains(@class, "is-bare")]',
			$html,
		);
		// The heading has two fields but an editor view of its own: the level
		// beside the text, both labels for screen readers only.
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\Heading"]/div[contains(@class, "is-bare")]'
				. '//div[@class="cms-block-heading"]/div[@class="cms-block-heading-text"]//input/following::div[@class="cms-block-heading-level"]//button[@popovertarget]',
			$html,
		);
		$this->assertHtmlNodeMissing(
			'//template[@data-repeater-template="Cosray\\Block\\Heading"]'
				. '//div[@class="cms-block-heading"]//label[not(contains(@class, "cms-sr-only"))]',
			$html,
		);
		// A block field says what belongs into it while empty.
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-template="Cosray\\Block\\Heading"]//input[@placeholder="Heading..."]',
			$html,
		);
		// The layout numbers in the settings dialog, each capped by the room
		// the others leave: span 6 from column 4 in twelve columns.
		$this->assertStringContainsString(
			'data-layout-input="colspan" value="6" min="2" max="9"',
			preg_replace('/\s+/', ' ', $html) ?? '',
		);
		$this->assertStringContainsString(
			'data-layout-input="col" value="4" min="1" max="7"',
			preg_replace('/\s+/', ' ', $html) ?? '',
		);
		$this->assertStringNotContainsString('data-layout-step', $html);
	}

	public function testSplitsRenderTheirPartsInANestedRepeater(): void
	{
		$this->authenticateAs('editor');
		$mediaType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-media-document'",
		)->first();
		$typeId = $mediaType ? (int) $mediaType['type'] : $this->createTestType('test-media-document');
		$text = static fn(string $uid, string $value, array $layout): array => [
			'uid' => $uid,
			'type' => TextBlock::class,
			'layout' => $layout,
			'fields' => ['text' => ['type' => Textarea::class, 'value' => ['zxx' => $value]]],
		];
		$this->createTestNode([
			'uid' => 'panel-editor-splits',
			'type' => $typeId,
			'published' => true,
			'content' => json_encode([
				'contentBlocks' => [
					'type' => Blocks::class,
					'value' => [
						'en' => [
							[
								'uid' => 'split-a',
								'layout' => ['colspan' => 6, 'rowspan' => 2, 'col' => 3, 'row' => 1],
								'blocks' => [
									$text('part-a', 'Left part', ['colspan' => 3, 'rowspan' => 2]),
									// Taller than its split: shown clamped, as the save stores it.
									$text('part-b', 'Right part', ['colspan' => 3, 'rowspan' => 4]),
									['uid' => 'part-gone', 'type' => 'Acme\\Gone', 'fields' => []],
								],
							],
							[
								'uid' => 'split-b',
								'layout' => ['colspan' => 4, 'rowspan' => 2],
								'blocks' => [
									$text('part-c', 'Upper part', ['colspan' => 4, 'rowspan' => 1]),
									$text('part-d', 'Lower part', ['colspan' => 4, 'rowspan' => 1]),
								],
							],
						],
						'de' => [],
					],
				],
			]),
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-splits');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$split = 'content[contentBlocks][value][en][0]';
		$parts = "{$split}[blocks]";

		// The split carries uid and layout but no type; its direction is read off its parts.
		$this->assertHtmlNodeExists(
			'//div[@data-repeater-row][@data-split="columns"]/input[@name="' . $split . '[uid]"][@value="split-a"]',
			$html,
		);
		$this->assertHtmlNodeExists('//input[@name="' . $split . '[layout][col]"][@value="3"]', $html);
		// One stored without a position is placed below the others.
		$this->assertHtmlNodeExists(
			'//input[@name="content[contentBlocks][value][en][1][layout][row]"][@value="3"]',
			$html,
		);
		$this->assertHtmlNodeMissing('//input[@name="' . $split . '[type]"]', $html);
		$this->assertHtmlNodeExists(
			'//div[@data-repeater-row][@data-split="rows"]/input[@name="content[contentBlocks][value][en][1][uid]"]',
			$html,
		);
		// Its parts form a repeater of their own, bounded by the split's width.
		$this->assertHtmlNodeExists(
			'//div[@data-repeater-row][@data-split="columns"]/div[@data-repeater][@data-repeater-list]'
				. '[@data-name="'
				. $parts
				. '"][@data-id="field-contentBlocks-en-0-blocks"][@data-columns="6"][@data-min="2"]'
				. '/div[@data-repeater-row]/input[@name="'
				. $parts
				. '[0][uid]"][@value="part-a"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//input[@name="' . $parts . '[1][type]"][@value="' . TextBlock::class . '"]',
			$html,
		);
		$this->assertHtmlNodeExists('//textarea[@name="' . $parts . '[0][fields][text][value][zxx]"]', $html);
		$this->assertHtmlNodeExists('//input[@name="' . $parts . '[1][layout][rowspan]"][@value="2"]', $html);
		$this->assertStringContainsString(
			'data-layout-input="colspan" value="3" min="2" max="6"',
			preg_replace('/\s+/', ' ', $html) ?? '',
		);
		// A part of a type no longer offered renders without inputs.
		$this->assertStringContainsString('Unknown block type: Acme\Gone', $html);
		$this->assertStringNotContainsString('value="part-gone"', $html);
		// The split behavior stamps new splits from one template per list.
		$this->assertSame(2, substr_count($html, '<template data-repeater-container>'));
		$this->assertHtmlNodeExists(
			'//template[@data-repeater-container]/div[@data-repeater-row][contains(@class, "is-split")]'
				. '/div[@data-repeater][@data-name="content[contentBlocks][value][en][__i__][blocks]"]',
			$html,
		);
	}

	public function testPanelEditorRouteRendersShellForAuthenticatedUsers(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-a', 'Panel Editor A');
		$response = $this->makeRequest('GET', '/panel/node/panel-editor-a', [
			'query' => [
				'from' => 'collection:test-articles',
				'list' => [
					'q' => 'Panel Editor',
					'offset' => '20',
					'limit' => '10',
					'sort' => 'title',
					'dir' => 'asc',
				],
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('<!DOCTYPE html>', $html);
		$this->assertStringContainsString(
			'<style>@layer tokens, reset, panel, plugin, theme;</style>',
			$html,
		);
		$this->assertStringContainsString('class="cms-page cms-node"', $html);
		$this->assertStringNotContainsString('Back to list', $html);
		$this->assertStringNotContainsString('topbar-editor', $html);
		$this->assertPanelAssetsAreRendered($html);
		$this->assertEditorAssetStateIsRendered($html);
	}

	public function testAnElementControlGetsTheFilesItsContentLinksTo(): void
	{
		$this->authenticateAs('editor');
		$mediaType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-media-document'",
		)->first();
		$mediaTypeId = $mediaType
			? (int) $mediaType['type']
			: $this->createTestType('test-media-document');

		foreach (['imgpayload01', 'docpayload01'] as $uid) {
			$this->db()->execute(
				"INSERT INTO cms.assets (uid, disk, key, filename, creator)
				VALUES (:uid, 'local', :key, :filename, 1)",
				['uid' => $uid, 'key' => "ab/{$uid}/{$uid}.pdf", 'filename' => "{$uid}.pdf"],
			)->run();
		}

		$this->createTestNode([
			'uid' => 'panel-editor-linked',
			'type' => $mediaTypeId,
			'published' => true,
			'content' => json_encode([
				'gallery' => [
					'type' => Image::class,
					'value' => ['en' => [['uid' => 'imgpayload01', 'meta' => ['link' => ['asset' => 'docpayload01']]]]],
				],
			]),
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-linked');

		$this->assertResponseOk($response);
		$matched = preg_match(
			'#<cosray-host\s[^>]*?name="content\[gallery\]\[json\]".*?<script type="application/json">(.*?)</script>#s',
			$this->getHtmlResponse($response),
			$match,
		);
		$this->assertSame(1, $matched);
		$payload = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
		$this->assertSame('docpayload01.pdf', $payload['assets']['docpayload01']['filename'] ?? null);
		// The field's label names the host, which hands focus to its control.
		$this->assertHtmlNodeExists('//cosray-host[@id = //label/@for]', $this->getHtmlResponse($response));
	}

	public function testElementControlsRenderThroughTheFormHost(): void
	{
		$this->authenticateAs('editor');
		$mediaType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-media-document'",
		)->first();
		$mediaTypeId = $mediaType
			? (int) $mediaType['type']
			: $this->createTestType('test-media-document');
		$this->createTestNode([
			'uid' => 'panel-editor-media',
			'type' => $mediaTypeId,
			'published' => true,
			'content' => [],
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-media');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('<cosray-host', $html);
		$this->assertStringContainsString('name="content[gallery][json]"', $html);
		$this->assertStringContainsString('tag="cosray-image"', $html);
		$this->assertStringContainsString('module="cosray:media"', $html);
		// An empty blocks field renders its editor with templates and picker:
		// an empty row list and the add bar, nothing else.
		$this->assertStringContainsString('class="cms-blocks-editor is-grid"', $html);
		$this->assertHtmlNodeExists(
			'//div[contains(@class, "cms-blocks-editor")]/div[@data-repeater-list][not(*)]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//div[contains(@class, "cms-blocks-editor")]/div[@data-repeater-footer]//*[@popovertarget]',
			$html,
		);
		$this->assertStringContainsString('node="panel-editor-media"', $html);
		$this->assertStringContainsString('id="cosray-system-data"', $html);
		$this->assertStringContainsString('"allowedFiles"', $html);
	}

	public function testElementHostCarriesTheReferencedAssetsWithTheirSize(): void
	{
		$this->authenticateAs('editor');
		$this->db()->execute(
			"INSERT INTO cms.assets (uid, disk, key, filename, mime, bytes, creator)
			VALUES ('editor-asset-size', 'local', 'ed/editor-asset-size/flyer.pdf', 'flyer.pdf', 'application/pdf', 917290, 1)",
		)->run();
		$mediaType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-media-document'",
		)->first();
		$mediaTypeId = $mediaType
			? (int) $mediaType['type']
			: $this->createTestType('test-media-document');
		$this->createTestNode([
			'uid' => 'panel-editor-asset-size',
			'type' => $mediaTypeId,
			'published' => true,
			// Pre-encoded to bypass createTestNode's legacy content
			// normalization, which rewrites {uid} items to {file}.
			'content' => json_encode([
				'gallery' => [
					'type' => Image::class,
					'value' => ['zxx' => [['uid' => 'editor-asset-size']]],
				],
			]),
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-asset-size');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('"filename":"flyer.pdf"', $html);
		$this->assertStringContainsString('"mime":"application/pdf","bytes":917290', $html);
	}

	public function testSidebarKeepsTheCollectionCurrentWhileANodeIsOpen(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-current', 'Panel Editor Current');

		$collection = $this->navLink(
			$this->getHtmlResponse(
				$this->makeRequest('GET', '/panel/collection/test-articles'),
			),
			'/panel/collection/test-articles',
		);
		$this->assertStringContainsString('aria-current="page"', $collection);

		$node = $this->getHtmlResponse(
			$this->makeRequest('GET', '/panel/node/panel-editor-current', [
				'query' => ['from' => 'collection:test-articles'],
			]),
		);
		$link = $this->navLink($node, '/panel/collection/test-articles');

		$this->assertStringContainsString('aria-current="page"', $link);
		$this->assertStringNotContainsString(
			'aria-current="page"',
			$this->navLink($node, '/panel', 'cms-masthead-area'),
		);

		// The editor belongs to content, so the masthead says so while the
		// node is open — the rail entry alone is not the whole answer.
		$this->assertStringContainsString(
			'aria-current="page"',
			$this->navLink($node, '/panel/collection/all-content', 'cms-masthead-area'),
		);
	}

	public function testBareNodeUrlWorksWithoutSelectingACollectionAcrossRenderLayers(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('direct-node', 'Direct node');

		foreach ([
			[],
			['HX-Request' => 'true', 'HX-Target' => 'main#main'],
			['HX-Request' => 'true', 'HX-Target' => 'div#frame'],
			['HX-History-Restore-Request' => 'true'],
		] as $headers) {
			$response = $this->makeRequest('GET', '/panel/node/direct-node', ['headers' => $headers]);
			$this->assertResponseOk($response);
			$html = $this->getHtmlResponse($response);
			$this->assertHtmlNodeExists('//form[@id="node-editor-form"][@action="/panel/node/direct-node"]', $html);
			$this->assertHtmlNodeExists(
				'//nav[@class="cms-page-breadcrumb"]/a[@href="/panel"][@hx-target="#frame"]',
				$html,
			);
			$this->assertStringNotContainsString(
				'aria-current="page"',
				$this->navLink($html, '/panel/collection/test-articles'),
			);
		}
	}

	public function testConditionalFieldsCarryTheirConditionIntoTheMarkup(): void
	{
		$this->authenticateAs('editor');
		$conditionalType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-conditional-document'",
		)->first();
		$typeId = $conditionalType
			? (int) $conditionalType['type']
			: $this->createTestType('test-conditional-document');
		$this->createTestNode([
			'uid' => 'panel-editor-when',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'multiDay' => ['type' => 'checkbox', 'value' => ['zxx' => false]],
			],
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-when');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString(
			'data-when=\'{"field":"multiDay","op":"truthy","value":null}\'',
			$html,
		);
		$this->assertStringContainsString(
			'data-when=\'{"field":"title","op":"eq","value":"hero"}\'',
			$html,
		);

		// Date/time controls render through the shared input view without
		// extra attrs — the path the attrs regression hid in.
		$this->assertStringContainsString('name="content[eventDate][value][zxx]"', $html);
		$this->assertStringContainsString('type="date"', $html);
		$this->assertStringContainsString('name="content[eventTime][value][zxx]"', $html);
		$this->assertStringContainsString('type="time"', $html);

		// The styled fixture field exposes meta editing through a dialog.
		$this->assertStringContainsString('data-dialog-open="meta"', $html);
		$this->assertHtmlNodeExists('//dialog[@data-dialog="meta"]', $html);
		$this->assertStringContainsString('name="content[styled][meta][cssClass][zxx]"', $html);
		$this->assertStringContainsString('name="content[styled][meta][tone][zxx]"', $html);
	}

	public function testTextareaOpensAtItsConfiguredLines(): void
	{
		$this->authenticateAs('editor');
		$documentType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-document'",
		)->first();
		$typeId = $documentType ? (int) $documentType['type'] : $this->createTestType('test-document');
		$this->createTestNode([
			'uid' => 'panel-editor-lines',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['zxx' => 'Lines']],
			],
		]);

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-lines');

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		// The fixture declares #[Lines(8)] on its translated intro textarea.
		$this->assertHtmlNodeExists('//textarea[@name="content[intro][value][en]"][@rows="8"]', $html);
		$this->assertHtmlNodeExists('//textarea[@name="content[intro][value][de]"][@rows="8"]', $html);
	}

	public function testEveryLocaleVariantIsInTheLanguageOfItsText(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-lang', 'Panel Editor Lang');
		$documentType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-document'",
		)->first();
		$typeId = $documentType ? (int) $documentType['type'] : $this->createTestType('test-document');
		$this->createTestNode([
			'uid' => 'panel-editor-lang-doc',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['zxx' => 'Lang']],
			],
		]);

		$article = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/panel-editor-lang'));
		$document = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/panel-editor-lang-doc'));

		foreach (['en', 'de'] as $locale) {
			$this->assertHtmlNodeExists(
				"//input[@name=\"content[title][value][{$locale}]\"][@lang=\"{$locale}\"]",
				$article,
			);
			$this->assertHtmlNodeExists(
				"//textarea[@name=\"content[intro][value][{$locale}]\"][@lang=\"{$locale}\"]",
				$document,
			);
		}
	}

	public function testEveryLocaleVariantIsDescribedByTheFieldDescription(): void
	{
		$this->authenticateAs('editor');
		$documentType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-document'",
		)->first();
		$typeId = $documentType ? (int) $documentType['type'] : $this->createTestType('test-document');
		$this->createTestNode([
			'uid' => 'panel-editor-described',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['zxx' => 'Described']],
			],
		]);

		$html = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/panel-editor-described'));

		foreach (['en', 'de'] as $locale) {
			$this->assertHtmlNodeExists(
				"//textarea[@name=\"content[intro][value][{$locale}]\"]"
					. '[@aria-describedby = //div[@class="cms-field-description"]'
					. '[normalize-space() = "A brief introduction to the document"]/@id]',
				$html,
			);
		}
	}

	public function testEmbeddedFieldsRenderInsideConfiguredFieldset(): void
	{
		$this->authenticateAs('editor');
		$embeddedType = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-embedded-document'",
		)->first();
		$typeId = $embeddedType
			? (int) $embeddedType['type']
			: $this->createTestType('test-embedded-document');
		$this->createTestNode([
			'uid' => 'panel-editor-fieldset',
			'type' => $typeId,
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['en' => 'Embedded title']],
				'body' => ['type' => 'text', 'value' => ['zxx' => 'Embedded body']],
			],
		]);

		$response = $this->makeRequest(
			'GET',
			'/panel/node/panel-editor-fieldset',
		);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('class="cms-fieldset"', $html);
		$this->assertStringContainsString('data-fieldset="baseFields"', $html);
		$this->assertStringContainsString('Document fields</legend>', $html);
		$this->assertStringContainsString('Reusable document fields', $html);
		$this->assertStringContainsString('name="content[title][value][en]"', $html);
		$this->assertStringContainsString('name="content[body][value][zxx]"', $html);
		$this->assertStringNotContainsString('content[baseFields]', $html);
	}

	public function testSettingsPaneScopesPathPreviewToRouteInputs(): void
	{
		$this->authenticateAs('editor');
		$uid = 'panel-editor-page';
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->pageTypeId(),
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['en' => 'A Page']],
			],
		]);
		$response = $this->makeRequest('GET', '/panel/node/' . $uid);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);

		// Handle and path inputs carry the cms-path-source hook so the preview
		// only recomputes when a route-determining input changes.
		$this->assertStringContainsString('id="cms-node-handle"', $html);
		$this->assertHtmlNodeExists(
			'//input[@id="cms-node-handle"][contains(concat(" ", normalize-space(@class), " "), " cms-path-source ")]',
			$html,
		);
		$this->assertStringContainsString('name="paths[en]"', $html);

		// The inspector arrives with its first tab selected and the other
		// panels hidden, the handle among them, so nothing flashes before the
		// tabs behavior runs.
		$this->assertHtmlNodeExists(
			'//aside[@data-tabs]//*[@role="tablist"]/button[@role="tab"][@aria-selected="true"][@aria-controls="cms-inspector-panel-status"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//div[@id="cms-inspector-panel-advanced"][@role="tabpanel"][@hidden]//input[@id="cms-node-handle"]',
			$html,
		);

		// The preview trigger is scoped to those inputs, not the whole form,
		// so editing content fields no longer fires the paths POST.
		$this->assertStringContainsString('id="generated-paths"', $html);
		$this->assertStringContainsString('from:.cms-path-source', $html);
		$this->assertStringNotContainsString('from:#node-editor-form', $html);

		// The initial preview renders server-side (route is /test/{uid}).
		$this->assertHtmlNodeExists(
			'//div[@id="generated-paths"][contains(@data-paths, "/test/' . $uid . '")]',
			$html,
		);

		// The /test/{uid} route references no content field, so no field
		// wrapper is marked (only the handle input carries cms-path-source).
		$this->assertHtmlNodeMissing(
			'//div[contains(concat(" ", normalize-space(@class), " "), " cms-path-source ")]'
				. '//input[starts-with(@name, "content[")]',
			$html,
		);

		// The inspector lists the node's fact rows for an existing node.
		$this->assertStringContainsString('class="cms-inspector-facts"', $html);
		$this->assertStringContainsString('<dt>Created</dt>', $html);
		$this->assertStringContainsString('<code>' . $uid . '</code>', $html);
	}

	public function testInspectorArrivesInTheStateTheCookieRemembers(): void
	{
		$this->authenticateAs('editor');
		$uid = 'panel-editor-inspector';
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->pageTypeId(),
			'content' => [
				'title' => ['type' => 'text', 'value' => ['en' => 'A Page']],
			],
		]);
		$uri = '/panel/node/' . $uid;

		$this->assertHtmlNodeMissing(
			'//aside[@data-inspector][@data-collapsed]',
			$this->getHtmlResponse($this->makeRequest('GET', $uri)),
		);
		$this->assertHtmlNodeExists(
			'//aside[@data-inspector][@data-collapsed]',
			$this->getHtmlResponse($this->makeRequest('GET', $uri, [
				'cookies' => ['cosray_panel' => 'inspector=collapsed'],
			])),
		);
	}

	public function testRouteReferencedContentFieldsAreMarkedAsPathSources(): void
	{
		$this->authenticateAs('editor');
		$uid = 'panel-editor-titled';
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->createTestType('parent-path-route-page'),
			'published' => true,
			'content' => [
				'title' => ['type' => 'text', 'value' => ['en' => 'Titled Page']],
			],
		]);
		$response = $this->makeRequest('GET', '/panel/node/' . $uid);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);

		// The route /{parent}/{title} references the title content field, so
		// its wrapper is marked cms-path-source and edits to it live-refresh
		// the preview; the referenced input stays inside that wrapper.
		$this->assertHtmlNodeExists(
			'//div[contains(concat(" ", normalize-space(@class), " "), " cms-path-source ")]//input[starts-with(@name, "content[title][value]")]',
			$html,
		);
	}

	public function testBoostedPanelEditorRouteRendersPartial(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-boosted', 'Panel Editor Boosted');
		$response = $this->makeRequest('GET', '/panel/node/panel-editor-boosted', [
			'headers' => [
				'HX-Request' => 'true',
				'HX-Boosted' => 'true',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString('class="cms-page cms-node"', $html);
		$this->assertStringNotContainsString('<!DOCTYPE html>', $html);
		$this->assertStringNotContainsString('class="panel"', $html);
	}

	public function testCollectionRowsLinkToPanelEditorRoute(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-link', 'Panel Editor Link');
		$response = $this->makeRequest('GET', '/panel/collection/test-articles', [
			'query' => [
				'q' => 'Panel Editor',
				'sort' => 'title',
				'dir' => 'asc',
				'limit' => '10',
			],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertStringContainsString(
			'href="/panel/node/panel-editor-link?from=collection%3Atest-articles&amp;list%5Bq%5D=Panel%20Editor&amp;list%5Bsort%5D=title&amp;list%5Bdir%5D=asc&amp;list%5Blimit%5D=10"',
			$html,
		);
		$this->assertStringContainsString('class="cms-list-value"', $html);
	}

	public function testStaleCollectionOriginDoesNotPreventEditing(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-stale', 'Still editable');

		$response = $this->makeRequest('GET', '/panel/node/panel-editor-stale', [
			'query' => ['from' => 'collection:removed'],
		]);

		$this->assertResponseOk($response);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists('//form[@id="node-editor-form"][@action="/panel/node/panel-editor-stale"]', $html);
		$this->assertHtmlNodeExists('//nav[@class="cms-page-breadcrumb"]/a[@href="/panel"]', $html);
	}

	public function testEditorReturnStateRejectsUnknownCollectionSorts(): void
	{
		$this->authenticateAs('editor');
		$this->createArticle('panel-editor-sort', 'Editor sort');
		$response = $this->makeRequest('GET', '/panel/node/panel-editor-sort', [
			'query' => ['from' => 'collection:test-articles', 'list' => ['sort' => 'not-allowed']],
		]);
		$this->assertResponseStatus(400, $response);
	}

	public function testPanelEditorRouteRedirectsGuestToLogin(): void
	{
		$response = $this->makeRequest('GET', '/panel/node/panel-editor-a');

		$this->assertResponseStatus(303, $response);
		$this->assertSame(
			'/panel/login?next=%2Fpanel%2Fnode%2Fpanel-editor-a',
			$response->getHeaderLine('Location'),
		);
	}

	private function assertEditorAssetStateIsRendered(string $html): void
	{
		// The editor is a server-rendered form regardless of the panel static assets.
		// The form wraps both panes, so the inspector's settings submit with the
		// content fields.
		$this->assertStringContainsString('id="node-editor-form"', $html);
		$this->assertStringContainsString('class="cms-node-panes"', $html);
		$this->assertStringContainsString(
			'action="/panel/node/panel-editor-a?from=collection%3Atest-articles&amp;list%5Bq%5D=Panel%20Editor&amp;list%5Bsort%5D=title&amp;list%5Bdir%5D=asc&amp;list%5Boffset%5D=20&amp;list%5Blimit%5D=10"',
			$html,
		);
		$this->assertStringContainsString('name="content[title][value][en]"', $html);
		$this->assertStringContainsString('value="Panel Editor A"', $html);
		$this->assertStringContainsString('name="content[content][value][en]"', $html);
		$this->assertStringContainsString('data-locale="de"', $html);
		// One selector, rendered in the inspector and again in its collapsed strip.
		$this->assertSame(2, substr_count($html, 'data-content-locale-control'));
		$this->assertSame(4, substr_count($html, 'data-content-locale-option'));
		$this->assertStringNotContainsString('data-content-locale-select', $html);
		$this->assertStringContainsString('data-content-locale-scope', $html);
		$this->assertStringContainsString('data-content-locales=', $html);
		$this->assertStringContainsString('data-fallback-input', $html);
		$this->assertStringContainsString('data-fallback-source', $html);
		$this->assertHtmlNodeExists('//input[@name="content[title][value][de]" and @value=""]', $html);
		$this->assertStringContainsString(
			'action="/panel/node/panel-editor-a/delete?from=collection%3Atest-articles&amp;list%5Bq%5D=Panel%20Editor&amp;list%5Bsort%5D=title&amp;list%5Bdir%5D=asc&amp;list%5Boffset%5D=20&amp;list%5Blimit%5D=10"',
			$html,
		);
		// Native validation cannot handle legitimately hidden controls
		// (locale variants, panes) — the server validates.
		$this->assertHtmlNodeExists('//form[@id="node-editor-form" and @novalidate]', $html);
		// The title lives in the header beside the status pill, outside the
		// scrolling panes.
		$this->assertStringContainsString('<div class="cms-page-line">', $html);
		$this->assertStringNotContainsString('id="cosray-node-editor"', $html);
		$this->assertStringNotContainsString('cosray-node-editor-data', $html);
		$this->assertStringNotContainsString('Panel bundle missing', $html);
	}

	private function assertPanelAssetsAreRendered(string $html): void
	{
		$client = new Client($this->config());

		$this->assertHtmlNodeExists("//link[@rel='stylesheet'][@href='{$client->url('styles/panel.css')}']", $html);
		$this->assertHtmlNodeExists("//script[@src='{$client->url('modules/htmx.org/dist/htmx.js')}']", $html);
		$this->assertHtmlNodeExists("//script[@type='module'][@src='{$client->url('src/panel.js')}']", $html);
		$this->assertHtmlNodeExists("//link[@rel='modulepreload'][@href='{$client->url('src/lib/host.js')}']", $html);
	}

	/**
	 * The opening tag of the navigation link pointing at `$href`. The class
	 * picks the region: the masthead's content area and the rail entry for the
	 * first collection share an href, so the href alone is ambiguous.
	 */
	private function navLink(string $html, string $href, string $class = 'cms-sidebar-link'): string
	{
		$found = preg_match(
			'/<a\s[^>]*class="'
				. preg_quote($class, '/')
				. '"[^>]*href="'
				. preg_quote($href, '/')
				. '"[^>]*>/',
			$html,
			$matches,
		);
		$this->assertSame(1, $found, "No {$class} navigation link for {$href}");

		return $matches[0];
	}

	private function createArticle(
		string $uid,
		string $title,
		string $changed = 'now()',
	): void {
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->articleTypeId(),
			'changed' => $changed,
			'published' => true,
			'title' => ['en' => $title],
			'content' => [
				'title' => [
					'type' => 'text',
					'value' => ['en' => $title],
				],
			],
		]);
	}

	private function articleTypeId(): int
	{
		if ($this->articleTypeId !== null) {
			return $this->articleTypeId;
		}

		$type = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-article'",
		)->one();
		$this->assertNotEmpty($type);
		$this->articleTypeId = (int) $type['type'];

		return $this->articleTypeId;
	}

	private function pageTypeId(): int
	{
		$type = $this->db()->execute(
			"SELECT type FROM cms.types WHERE handle = 'test-page'",
		)->one();
		$this->assertNotEmpty($type);

		return (int) $type['type'];
	}
}
