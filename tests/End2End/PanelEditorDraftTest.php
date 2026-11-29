<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;

/**
 * The editor's save routing around working copies: which saves land in
 * the draft row, which write the live row, and what the save response
 * tells the editor afterwards.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelEditorDraftTest extends End2EndTestCase
{
	private int $pageTypeId;
	private int $articleTypeId;

	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->authenticateAs('editor');
		$this->pageTypeId = $this->typeId('test-page');
		$this->articleTypeId = $this->typeId('test-article');
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->section('Inhalt')->collection(TestArticlesCollection::class);

		return $plugin;
	}

	public function testPlainSaveOfAPublishedNodeLandsInTheWorkingCopy(): void
	{
		$this->createPage('draft-plain', 'Live', published: true);

		$response = $this->save('draft-plain', ['content' => ['title' => ['value' => ['en' => 'Changed']]]]);

		$this->assertResponseOk($response);
		$this->assertSame('Live', $this->liveTitle('draft-plain'));
		$this->assertSame('Changed', $this->draftTitle('draft-plain'));

		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists($this->stage('draft', 'present'), $html);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-status-panel" and @hx-swap-oob="true"]//button[@form="node-editor-discard"]',
			$html,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-discard" and @hx-swap-oob="true"]//button[@form="node-editor-discard"]',
			$html,
		);
		$this->assertHtmlNodeExists('//*[@data-toast="success"][contains(., "Draft saved")]', $html);
	}

	public function testASaveWithoutChangesLeavesNoWorkingCopy(): void
	{
		$this->createPage('draft-unchanged', 'Live', published: true);

		$response = $this->save('draft-unchanged', [
			'content' => ['title' => ['value' => ['en' => 'Live', 'de' => '']]],
		]);

		$this->assertResponseOk($response);
		$this->assertNull($this->draftRow('draft-unchanged'));
		$this->assertHtmlNodeExists($this->stage('draft', 'none'), $this->getHtmlResponse($response));
	}

	public function testSavingTheLiveStateAgainDropsTheWorkingCopy(): void
	{
		$this->createPage('draft-reverted', 'Live', published: true);
		$this->save('draft-reverted', ['content' => ['title' => ['value' => ['en' => 'Changed']]]]);

		$response = $this->save('draft-reverted', ['content' => ['title' => ['value' => ['en' => 'Live']]]]);

		$this->assertResponseOk($response);
		$this->assertNull($this->draftRow('draft-reverted'));
		$this->assertSame('Live', $this->liveTitle('draft-reverted'));
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists($this->stage('draft', 'none'), $html);
		$this->assertHtmlNodeMissing('//*[@id="editor-status-panel"]//button[@form="node-editor-discard"]', $html);
	}

	public function testTheEditorShowsTheWorkingCopy(): void
	{
		$this->createPage('draft-shown', 'Live', published: true);
		$this->save('draft-shown', ['content' => ['title' => ['value' => ['en' => 'Working']]]]);

		$html = (string) $this->makeRequest('GET', '/panel/node/draft-shown')->getBody();

		$this->assertHtmlNodeExists('//input[@name="content[title][value][en]"][@value="Working"]', $html);
		$this->assertHtmlNodeExists($this->stage('draft', 'present'), $html);
		$this->assertHtmlNodeExists('//form[@id="node-editor-discard"][@data-dirty-bypass]', $html);
	}

	public function testASecondSavePatchesTheWorkingCopyNotTheLiveRow(): void
	{
		$this->createPage('draft-merge', 'Live', published: true);
		$this->save('draft-merge', ['content' => ['title' => ['value' => ['en' => 'First']]]]);

		$this->save('draft-merge', ['content' => ['title' => ['value' => ['de' => 'Zweiter']]]]);

		$draft = $this->draftContent('draft-merge');
		$this->assertSame('First', $draft['title']['value']['en']);
		$this->assertSame('Zweiter', $draft['title']['value']['de']);
		$this->assertSame('Live', $this->liveTitle('draft-merge'));
	}

	public function testPublishingTakesTheWorkingCopyAndTheEditsOnline(): void
	{
		$this->createPage('draft-apply', 'Main', published: true);
		$this->save('draft-apply', ['content' => ['title' => ['value' => ['en' => 'Drafted']]]]);

		$response = $this->save('draft-apply', [
			'apply' => 'publish',
			'content' => ['title' => ['value' => ['en' => 'Published']]],
		]);

		$this->assertResponseOk($response);
		$this->assertSame('Published', $this->liveTitle('draft-apply'));
		$this->assertNull($this->draftRow('draft-apply'));
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists($this->stage('draft', 'none'), $html);
		$this->assertHtmlNodeExists($this->stage('main', 'published'), $html);
		$this->assertHtmlNodeExists('//*[@data-toast="success"][contains(., "Changes published")]', $html);
		$this->assertHtmlNodeExists('//*[@id="editor-actions" and @hx-swap-oob="true"]', $html);
	}

	public function testAnUnpublishedNodeStaysOfflineUntilPublished(): void
	{
		$this->createPage('draft-private', 'Created', published: false);

		$saved = $this->save('draft-private', ['content' => ['title' => ['value' => ['en' => 'Saved']]]]);

		$this->assertSame('Saved', $this->liveTitle('draft-private'));
		$this->assertFalse((bool) $this->nodeRow('draft-private')['published']);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-actions"]//button[@data-publish and not(@disabled)]',
			$this->getHtmlResponse($saved),
		);

		$response = $this->save('draft-private', ['apply' => 'publish']);

		$this->assertSame('Saved', $this->liveTitle('draft-private'));
		$this->assertTrue((bool) $this->nodeRow('draft-private')['published']);
		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists('//*[@data-toast="success"][contains(., "Published")]', $html);
		$this->assertHtmlNodeMissing('//*[@data-toast]/button', $html);
		$this->assertHtmlNodeExists('//*[@id="editor-actions" and @data-published="true"]', $html);
	}

	public function testPublishedChangesLeadToTheVersionTheyReplaced(): void
	{
		$this->createPage('draft-replaced', 'Live', published: true);
		$live = (int) $this->nodeRow('draft-replaced')['revision'];

		$response = $this->save('draft-replaced', [
			'content' => ['title' => ['value' => ['en' => 'Changed']]],
			'apply' => 'publish',
		]);

		$this->assertHtmlNodeExists(
			'//*[@data-toast="success"]/button[.="Previous version"]'
				. "[@data-history-open='/panel/node/draft-replaced/history?revision={$live}']",
			$this->getHtmlResponse($response),
		);
	}

	public function testTakingANodeOfflineMakesItsWorkingCopyMain(): void
	{
		$this->createPage('draft-withdrawn', 'Main', published: true);
		$this->save('draft-withdrawn', ['content' => ['title' => ['value' => ['en' => 'Pending']]]]);

		$editor = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/draft-withdrawn'));

		// It asks nothing: the history keeps the version visitors saw.
		$this->assertHtmlNodeExists(
			'//*[@id="editor-offline-item"]/button[@type="submit"][@form="node-editor-visibility"][@name="offline"]',
			$editor,
		);
		$this->assertHtmlNodeMissing('//*[@popovertarget="editor-offline-confirm"]', $editor);

		$response = $this->visibility('draft-withdrawn', ['offline' => '1', 'listed' => '1']);
		$lastOnline = (int) $this->db()->execute(
			"SELECT r.revision FROM cms.revisions r JOIN cms.nodes n ON n.node = r.node
				WHERE n.uid = 'draft-withdrawn' AND r.content->'title'->'value'->>'en' = 'Main'",
		)->one()['revision'];

		$this->assertResponseOk($response);
		$this->assertHtmlNodeExists(
			'//*[@data-toast="success"][contains(., "the draft is now the version")]'
				. '/button[.="Last online version"][@data-history-open="/panel/node/draft-withdrawn/history?revision='
				. $lastOnline
				. '"]',
			$this->getHtmlResponse($response),
		);
		$this->assertFalse((bool) $this->nodeRow('draft-withdrawn')['published']);
		$this->assertSame('Pending', $this->liveTitle('draft-withdrawn'));
		$this->assertFalse($this->hasDraft('draft-withdrawn'));
	}

	public function testALockedNodeWithADraftStaysOnline(): void
	{
		$this->createPage('draft-locked', 'Main', published: true);
		$this->save('draft-locked', ['content' => ['title' => ['value' => ['en' => 'Pending']]]]);
		$this->db()->execute('UPDATE cms.nodes SET locked = true WHERE uid = :uid', ['uid' => 'draft-locked'])->run();

		$response = $this->visibility('draft-locked', ['offline' => '1', 'listed' => '1']);

		$this->assertHtmlNodeExists('//*[@data-toast="error"]', $this->getHtmlResponse($response));
		$this->assertTrue((bool) $this->nodeRow('draft-locked')['published']);
		$this->assertTrue($this->hasDraft('draft-locked'));
	}

	public function testTheSwitchFormNoLongerPublishes(): void
	{
		$this->createPage('draft-new', 'New', published: false);

		$this->visibility('draft-new', ['published' => '1', 'publish' => '1', 'listed' => '1']);

		$this->assertFalse((bool) $this->nodeRow('draft-new')['published']);
	}

	public function testAReservedPathNeverReachesTheWorkingCopy(): void
	{
		$this->createPage('draft-reserved', 'Live', published: true);

		$response = $this->save('draft-reserved', ['paths' => ['en' => '/panel/about']]);

		$this->assertResponseOk($response);
		$this->assertStringContainsString(
			'The URL path /panel/about is reserved by the system; choose another one',
			$this->getHtmlResponse($response),
		);
		$this->assertNull($this->draftRow('draft-reserved'));
	}

	public function testAReservedPathIsRefusedWhenSavedInPlace(): void
	{
		$this->createPage('draft-reserved-live', 'Offline', published: false);

		$response = $this->save('draft-reserved-live', ['paths' => ['en' => '/assets']]);

		$this->assertStringContainsString(
			'The URL path /assets is reserved by the system; choose another one',
			$this->getHtmlResponse($response),
		);
		$this->assertNull(
			$this->db()->execute(
				"SELECT path FROM cms.url_paths WHERE path = '/assets'",
			)->first(),
		);
	}

	public function testAnUnpublishedNodeSavesItsMainVersion(): void
	{
		$this->createPage('draft-unpublished', 'Created', published: false);

		$this->save('draft-unpublished', ['content' => ['title' => ['value' => ['en' => 'Written']]]]);

		$this->assertSame('Written', $this->liveTitle('draft-unpublished'));
		$this->assertFalse($this->hasDraft('draft-unpublished'));
	}

	public function testANodeWithoutATemplateHoldsAWorkingCopyToo(): void
	{
		$this->createTestNode([
			'uid' => 'draft-article',
			'type' => $this->articleTypeId,
			'published' => true,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 'Live']]],
		]);

		$this->save('draft-article', ['content' => ['title' => ['value' => ['en' => 'Pending']]]]);

		$this->assertSame('Live', $this->liveTitle('draft-article'));
		$this->assertSame('Pending', $this->draftTitle('draft-article'));
	}

	public function testARecordIsSavedInPlaceAndHasNoVisibility(): void
	{
		$this->createTestNode([
			'uid' => 'draft-record',
			'type' => $this->createTestType('test-submission'),
			'published' => null,
			'content' => ['title' => ['type' => Text::class, 'value' => ['zxx' => 'Entry']]],
		]);

		$this->save('draft-record', ['content' => ['title' => ['value' => ['zxx' => 'Edited']]]]);

		$this->assertNull($this->draftRow('draft-record'));
		$this->assertStringContainsString('Edited', (string) $this->nodeRow('draft-record')['content']);
		$this->assertResponseStatus(400, $this->visibility('draft-record', ['listed' => '1']));
	}

	public function testTheListingSwitchActsAtOnceWhileTheContentWaits(): void
	{
		$this->createPage('draft-hidden', 'Live', published: true);
		$this->save('draft-hidden', ['content' => ['title' => ['value' => ['en' => 'Pending']]]]);

		$this->visibility('draft-hidden', ['published' => '1']);

		$row = $this->nodeRow('draft-hidden');
		$this->assertTrue((bool) $row['hidden']);
		$this->assertTrue((bool) $row['published']);
		$this->assertSame('Live', $this->liveTitle('draft-hidden'));
		$this->assertSame('Pending', $this->draftTitle('draft-hidden'));
	}

	public function testDiscardDropsTheWorkingCopyAndReturnsToTheEditor(): void
	{
		$this->createPage('draft-discard', 'Live', published: true);
		$this->save('draft-discard', ['content' => ['title' => ['value' => ['en' => 'Pending']]]]);

		$response = $this->makeRequest('POST', '/panel/node/draft-discard/discard', [
			'headers' => ['HX-Request' => 'true'],
			'query' => ['from' => 'collection:test-articles', 'list' => ['q' => 'Live', 'offset' => 50]],
		]);

		$this->assertResponseOk($response);
		$location = json_decode($response->getHeaderLine('HX-Location'), true);
		$this->assertSame(
			'/panel/node/draft-discard?from=collection%3Atest-articles&list%5Bq%5D=Live&list%5Boffset%5D=50',
			$location['path'] ?? null,
		);
		$this->assertSame('#main', $location['target'] ?? null);
		$this->assertHtmlNodeExists(
			'//*[@data-toast="success"][starts-with(., "Draft discarded")]'
				. '/button[.="Discarded draft"][contains(@data-history-open, "/panel/node/draft-discard/history?")]',
			$this->getHtmlResponse($response),
		);
		$this->assertNull($this->draftRow('draft-discard'));
		$this->assertSame('Live', $this->liveTitle('draft-discard'));

		$plain = $this->makeRequest('POST', '/panel/node/draft-discard/discard');

		$this->assertResponseStatus(303, $plain);
		$this->assertStringEndsWith('/panel/node/draft-discard', $plain->getHeaderLine('Location'));
	}

	public function testPreviewShowsTheEditsWithoutSavingThem(): void
	{
		$this->createPage('draft-preview', 'Live', published: true);

		$response = $this->makeRequest('POST', '/panel/node/draft-preview/preview', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['_complete' => '1', 'content' => ['title' => ['value' => ['en' => 'Pending']]]],
		]);

		$html = $this->getHtmlResponse($response);
		$this->assertHtmlNodeExists('//*[@id="editor-preview"]//iframe[@src="/preview/draft-preview"]', $html);
		$this->assertHtmlNodeExists($this->stage('mine', 'present'), $html);
		$this->assertNull($this->draftRow('draft-preview'));
		$this->assertSame('Live', $this->liveTitle('draft-preview'));
	}

	private function save(string $uid, array $body): object
	{
		return $this->makeRequest('POST', '/panel/node/' . $uid, [
			'headers' => ['HX-Request' => 'true'],
			'body' => $body + ['_complete' => '1'],
		]);
	}

	public function testARecordShowsTheStoredStateAndOnlySaves(): void
	{
		$this->createTestNode([
			'uid' => 'draft-record-head',
			'type' => $this->createTestType('test-submission'),
			'published' => null,
			'content' => ['title' => ['type' => Text::class, 'value' => ['zxx' => 'Entry']]],
		]);

		$html = (string) $this->makeRequest('GET', '/panel/node/draft-record-head')->getBody();

		$this->assertHtmlNodeExists($this->stage('saved', 'saved'), $html);
		$this->assertHtmlNodeMissing("//*[@id='editor-status-dots']/*[@data-stage='website']", $html);
		$this->assertHtmlNodeMissing('//button[@name="publish"]', $html);
		$this->assertHtmlNodeMissing('//form[@id="node-editor-visibility"]', $html);
	}

	public function testDuplicatingOpensTheCopy(): void
	{
		$this->createPage('draft-original', 'Original', published: true);

		$response = $this->makeRequest('POST', '/panel/node/draft-original/duplicate', [
			'headers' => ['HX-Request' => 'true'],
		]);

		$location = json_decode($response->getHeaderLine('HX-Location'), true);
		$this->assertIsArray($location);
		$this->assertStringStartsWith('/panel/node/', $location['path']);
		$this->assertNotSame('/panel/node/draft-original', $location['path']);
		$copy = $this->nodeRow(substr($location['path'], strlen('/panel/node/')));
		$this->assertFalse((bool) $copy['published']);
	}

	public function testATypeWithoutDraftsSavesToItsMainVersion(): void
	{
		$nodeId = $this->createTestNode([
			'uid' => 'draft-setting',
			'type' => $this->createTestType('test-setting'),
			'published' => false,
			'content' => ['title' => ['type' => Text::class, 'value' => ['zxx' => 'Stored']]],
		]);
		// A working copy from before the type dropped its drafts.
		$this->createTestDraft($nodeId, ['title' => ['type' => Text::class, 'value' => ['zxx' => 'Left over']]]);

		$editor = $this->getHtmlResponse($this->makeRequest('GET', '/panel/node/draft-setting'));

		$this->assertHtmlNodeExists('//input[@name="content[title][value][zxx]"][@value="Stored"]', $editor);
		$this->assertHtmlNodeExists($this->stage('main', 'unpublished'), $editor);
		$this->assertHtmlNodeMissing("//*[@id='editor-status-dots']/*[@data-stage='draft']", $editor);
		$this->assertHtmlNodeExists('//*[@id="editor-actions"]//button[@data-publish]', $editor);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-status-panel"]//*[@class="cms-status-summary-name"][normalize-space()="Offline"]',
			$editor,
		);

		$saved = $this->save('draft-setting', ['content' => ['title' => ['value' => ['zxx' => 'Edited']]]]);

		$this->assertHtmlNodeExists('//*[@data-toast="success"]', $this->getHtmlResponse($saved));
		$this->assertNull($this->draftRow('draft-setting'));
		$this->assertStringContainsString('Edited', (string) $this->nodeRow('draft-setting')['content']);

		$published = $this->getHtmlResponse($this->save('draft-setting', ['apply' => 'publish']));

		$this->assertTrue((bool) $this->nodeRow('draft-setting')['published']);
		$this->assertHtmlNodeMissing('//*[@id="editor-actions"]//button[@data-publish]', $published);

		$online = $this->getHtmlResponse($this->save('draft-setting', [
			'content' => ['title' => ['value' => ['zxx' => 'Live']]],
		]));

		$this->assertHtmlNodeExists('//*[@data-toast="success"][contains(., "online now")]', $online);
		$this->assertStringContainsString('Live', (string) $this->nodeRow('draft-setting')['content']);
	}

	/** The head's dot of a stage in a state. */
	private function stage(string $stage, string $state): string
	{
		return "//*[@id='editor-status-dots']/*[@data-stage='{$stage}' and @data-state='{$state}']";
	}

	/** @param array<string, string> $states the switches' form, unchecked ones left out */
	private function visibility(string $uid, array $states): object
	{
		return $this->makeRequest('POST', '/panel/node/' . $uid . '/visibility', [
			'headers' => ['HX-Request' => 'true'],
			'body' => $states,
		]);
	}

	private function createPage(string $uid, string $title, bool $published): void
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->pageTypeId,
			'published' => $published,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		]);
	}

	private function typeId(string $handle): int
	{
		return (int) $this->db()->execute('SELECT type FROM cms.types WHERE handle = :handle', [
			'handle' => $handle,
		])->one()['type'];
	}

	/** @return array<string, mixed> */
	private function nodeRow(string $uid): array
	{
		$row = $this->db()->execute(
			'SELECT n.*, p.published, p.hidden FROM cms.nodes n
				LEFT JOIN cms.publications p ON p.node = n.node WHERE n.uid = :uid',
			['uid' => $uid],
		)->first();
		$this->assertNotNull($row);

		return $row;
	}

	/** @return ?array<string, mixed> */
	private function draftRow(string $uid): ?array
	{
		return (
			$this->db()->execute(
				'SELECT d.*, r.content, r.settings, r.editor, r.created AS changed FROM cms.drafts d
					JOIN cms.nodes n ON n.node = d.node JOIN cms.revisions r ON r.revision = d.revision
					WHERE n.uid = :uid',
				['uid' => $uid],
			)->first() ?: null
		);
	}

	private function liveTitle(string $uid): string
	{
		return json_decode((string) $this->nodeRow($uid)['content'], true)['title']['value']['en'];
	}

	/** @return array<string, mixed> */
	private function draftContent(string $uid): array
	{
		$row = $this->draftRow($uid);
		$this->assertNotNull($row);

		return json_decode((string) $row['content'], true);
	}

	private function hasDraft(string $uid): bool
	{
		return $this->draftRow($uid) !== null;
	}

	private function draftTitle(string $uid): string
	{
		return $this->draftContent($uid)['title']['value']['en'];
	}
}
