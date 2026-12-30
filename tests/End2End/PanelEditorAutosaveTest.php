<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Actor;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Locales;
use Cosray\Tests\End2EndTestCase;
use Cosray\Text\Edits;

/**
 * The editor's autosave: kept beside the node, back in the editor when it
 * opens again, and gone once the edits are saved or discarded.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelEditorAutosaveTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->authenticateAs('editor');
	}

	public function testAnAutosaveKeepsTheEditsWithoutTouchingTheNode(): void
	{
		$this->createPage('autosave-kept', 'Live');

		$response = $this->autosave('autosave-kept', 'Edited');

		$this->assertResponseOk($response);
		$this->assertSame('Edited', $this->autosavedTitle('autosave-kept'));
		$this->assertSame('Live', $this->liveTitle('autosave-kept'));
		$this->assertSame(0, $this->rows('drafts', 'autosave-kept'));
		$this->assertSame(1, $this->rows('events', 'autosave-kept'), 'only its creation');
	}

	public function testEditsBackToTheStoredStateLeaveNoAutosave(): void
	{
		$this->createPage('autosave-undone', 'Live');
		$this->autosave('autosave-undone', 'Edited');

		$this->assertResponseOk($this->autosave('autosave-undone', 'Live'));

		$this->assertSame(0, $this->rows('edits', 'autosave-undone'));
	}

	public function testAnIncompleteFormIsNotKept(): void
	{
		$this->createPage('autosave-incomplete', 'Live');

		$response = $this->makeRequest('POST', '/panel/node/autosave-incomplete/autosave', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['content' => ['title' => ['value' => ['en' => 'Edited']]]],
		]);

		$this->assertSame(422, $response->getStatusCode());
		$this->assertSame(0, $this->rows('edits', 'autosave-incomplete'));
	}

	public function testTheEditorOpensWithTheAutosave(): void
	{
		$this->createPage('autosave-restored', 'Live');
		$this->autosave('autosave-restored', 'Edited');

		$editor = $this->editor('autosave-restored');

		$this->assertHtmlNodeExists('//input[@name="content[title][value][en]"][@value="Edited"]', $editor);
		$this->assertHtmlNodeExists('//*[@id="editor-autosave"][@data-restored]', $editor);
		$this->assertHtmlNodeExists(
			"//*[@id='editor-status-dots']/*[@data-stage='mine' and @data-state='present']",
			$editor,
		);
		$this->assertHtmlNodeExists('//*[@id="editor-conflict"][@hidden]', $editor);
		$this->assertSame('Live', $this->liveTitle('autosave-restored'));
	}

	public function testTheRestoredEditorMarksWhatTheAutosaveChanges(): void
	{
		$this->createPage('autosave-marked', 'Live');
		$this->autosave('autosave-marked', 'Edited');

		$restored = $this->editor('autosave-marked');

		$this->assertHtmlNodeExists(
			'//form[@id="editor-autosave-discard"][contains(@action, "/autosave/discard")]',
			$restored,
		);
		$this->assertHtmlNodeExists('//*[@data-field="title"]//*[@data-restored-mark]', $restored);
		$this->assertSame(1, substr_count($restored, 'data-restored-mark'));
	}

	public function testTheRestoredEditorMarksChangedSettingsAndTheirTab(): void
	{
		$this->createPage('autosave-settings', 'Live');
		$this->autosave('autosave-settings', 'Live', settings: ['handle' => 'renamed']);

		$restored = $this->editor('autosave-settings');

		$this->assertHtmlNodeExists('//label[@for="cms-node-handle"]/*[@data-restored-mark]', $restored);
		$this->assertHtmlNodeExists('//*[@id="cms-inspector-tab-advanced"]/*[@data-restored-mark]', $restored);
		$this->assertSame(2, substr_count($restored, 'data-restored-mark'));
	}

	public function testAnAutosaveFromBeforeTheLastSaveIsAConflict(): void
	{
		$this->createPage('autosave-stale', 'Live');
		$this->autosave('autosave-stale', 'Edited', base: 'none');

		$editor = $this->editor('autosave-stale');

		$this->assertHtmlNodeExists(
			"//*[@id='editor-status-dots']/*[@data-stage='mine' and @data-state='conflict']",
			$editor,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-conflict"][not(@hidden)]//button[@popovertarget="editor-discard-mine"]',
			$editor,
		);
		$this->assertHtmlNodeExists('//*[@id="editor-discard-mine"]//button[@form="editor-autosave-discard"]', $editor);
		$this->assertHtmlNodeExists('//*[@data-save-label][contains(., "Save anyway")]', $editor);
		$this->assertHtmlNodeExists('//input[@name="_base"][@value="none"]', $editor);
	}

	public function testTheConflictBannerShowsWhatSavingAnywayWouldChange(): void
	{
		$this->createPage('autosave-differs', 'Live');
		$this->autosave('autosave-differs', 'Mine', base: 'none', settings: ['handle' => 'renamed']);

		$this->assertHtmlNodeExists(
			'//*[@id="editor-conflict"]//button[contains(@data-edits-diff, "/node/autosave-differs/autosave/diff")]',
			$this->editor('autosave-differs'),
		);

		$diff = $this->editsDiff('autosave-differs');
		$this->assertHtmlNodeExists('//section[h3="Title"]//del[contains(., "Live")]', $diff);
		$this->assertHtmlNodeExists('//section[h3="Title"]//ins[contains(., "Mine")]', $diff);
		$this->assertHtmlNodeExists('//section[h3="Handle"]//ins[contains(., "renamed")]', $diff);
	}

	public function testTheComparisonOfEditsIsTheUsersOwn(): void
	{
		$this->createPage('autosave-differs-own', 'Live');
		$this->autosave('autosave-differs-own', 'Mine');
		$this->authenticateAs('editor');

		$diff = $this->editsDiff('autosave-differs-own');

		$this->assertStringContainsString('No differences', $diff);
		$this->assertStringNotContainsString('Mine', $diff);
		$this->assertSame(404, $this->makeRequest('GET', '/panel/node/unknown-node/autosave/diff')->getStatusCode());
	}

	public function testTheUsersOwnSwitchLeavesCurrentEditsNoConflict(): void
	{
		$this->createPage('autosave-switched', 'Live');
		$this->autosave('autosave-switched', 'Edited');

		$response = $this->makeRequest('POST', '/panel/node/autosave-switched/visibility', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['listed' => '1'],
		]);

		$this->assertHtmlNodeExists(
			"//*[@id='editor-status-dots']/*[@data-stage='mine' and @data-state='present']",
			$this->getHtmlResponse($response),
		);
		$this->assertHtmlNodeMissing("//*[@data-state='conflict']", $this->editor('autosave-switched'));
	}

	public function testOnlyAContentChangeOfSomeoneElseMakesCurrentEditsAConflict(): void
	{
		$this->createPage('autosave-foreign', 'Live');
		$this->autosave('autosave-foreign', 'Edited');

		$this->db()->execute(
			"UPDATE cms.publications SET published = false, hidden = true
				WHERE node = (SELECT node FROM cms.nodes WHERE uid = 'autosave-foreign')",
		)->run();
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'autosave-foreign'")->run();
		$this->db()->execute("UPDATE cms.nodes SET locked = false WHERE uid = 'autosave-foreign'")->run();

		$this->assertHtmlNodeMissing("//*[@data-state='conflict']", $this->editor('autosave-foreign'));

		$this->db()->execute(
			"WITH theirs AS (
				INSERT INTO cms.revisions (node, base, editor, content)
				SELECT node, revision, 1, jsonb_set(content, '{title,value,en}', '\"Theirs\"')
				FROM cms.nodes WHERE uid = 'autosave-foreign'
				RETURNING revision, node, content
			)
			UPDATE cms.nodes n SET content = theirs.content, revision = theirs.revision
			FROM theirs WHERE n.node = theirs.node",
		)->run();

		$this->assertHtmlNodeExists("//*[@data-state='conflict']", $this->editor('autosave-foreign'));
	}

	public function testATextEditSavedMeanwhileMakesCurrentEditsAConflict(): void
	{
		$this->createPage('autosave-text-edit', 'Live');
		$this->autosave('autosave-text-edit', 'Edited');
		$this->assertHtmlNodeMissing("//*[@data-state='conflict']", $this->editor('autosave-text-edit'));

		$container = $this->app->container();
		$context = Context::console(
			$this->db(),
			$container->get(Config::class),
			$container,
			$this->factory(),
			$container->get(Locales::class),
		);
		$services = Services::withDefaults();
		$edit = new Edits($context, new Cms($context, $services), $services->types)->open('autosave-text-edit');
		$this->assertNotNull($edit);
		$edit->replace('/title/value/en', 0, 4, 'Golden');
		$edit->save(new Actor(1), ['source' => 'test']);

		// As after another editor's save: the edits stay and the editor reports the conflict.
		$this->assertSame('Edited', $this->autosavedTitle('autosave-text-edit'));
		$this->assertHtmlNodeExists("//*[@data-state='conflict']", $this->editor('autosave-text-edit'));
	}

	public function testASaveOnAnOutdatedStateIsRefusedUnlessForced(): void
	{
		$this->createPage('autosave-locked', 'Live');
		$body = [
			'content' => ['title' => ['value' => ['en' => 'Mine']]],
			'_complete' => '1',
			'_base' => '2000-01-01T00:00:00Z',
		];

		$refused = $this->makeRequest('POST', '/panel/node/autosave-locked', [
			'headers' => ['HX-Request' => 'true'],
			'body' => $body,
		]);
		$published = $this->makeRequest('POST', '/panel/node/autosave-locked', [
			'headers' => ['HX-Request' => 'true'],
			'body' => [...$body, 'force' => '1', 'apply' => 'publish'],
		]);

		$this->assertHtmlNodeExists('//*[@data-toast="error"]', $this->getHtmlResponse($refused));
		$this->assertHtmlNodeExists(
			'//*[@id="editor-conflict" and @hx-swap-oob="true" and not(@hidden)]',
			$this->getHtmlResponse($refused),
		);
		$this->assertSame('Mine', $this->autosavedTitle('autosave-locked'));
		$this->assertHtmlNodeExists('//*[@data-toast="error"]', $this->getHtmlResponse($published));
		$this->assertSame('Live', $this->liveTitle('autosave-locked'));

		$forced = $this->makeRequest('POST', '/panel/node/autosave-locked', [
			'headers' => ['HX-Request' => 'true'],
			'body' => [...$body, 'force' => '1'],
		]);

		$this->assertHtmlNodeExists('//*[@data-toast="success"]', $this->getHtmlResponse($forced));
		$this->assertSame(0, $this->rows('edits', 'autosave-locked'));
	}

	public function testSavingDropsTheAutosaveAndRenewsTheBase(): void
	{
		$this->createPage('autosave-saved', 'Live');
		$this->autosave('autosave-saved', 'Edited');

		$response = $this->makeRequest('POST', '/panel/node/autosave-saved', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['content' => ['title' => ['value' => ['en' => 'Edited']]], '_complete' => '1'],
		]);

		$this->assertResponseOk($response);
		$this->assertSame(0, $this->rows('edits', 'autosave-saved'));
		$this->assertHtmlNodeExists(
			'//*[@id="editor-autosave"][@hx-swap-oob="true"][@data-saved][@data-base!=""]',
			$this->getHtmlResponse($response),
		);
	}

	public function testDiscardingTheAutosaveKeepsTheNode(): void
	{
		$this->createPage('autosave-dropped', 'Live');
		$this->autosave('autosave-dropped', 'Edited');

		$response = $this->makeRequest('POST', '/panel/node/autosave-dropped/autosave/discard', [
			'headers' => ['Accept' => 'application/json', 'X-Requested-With' => 'xmlhttprequest'],
		]);

		$this->assertResponseOk($response);
		$this->assertSame(0, $this->rows('edits', 'autosave-dropped'));
		$this->assertSame('Live', $this->liveTitle('autosave-dropped'));
	}

	public function testDiscardingTheRestoredEditsLoadsTheStoredState(): void
	{
		$this->createPage('autosave-reloaded', 'Live');
		$this->autosave('autosave-reloaded', 'Edited');

		$response = $this->makeRequest('POST', '/panel/node/autosave-reloaded/autosave/discard', [
			'headers' => ['HX-Request' => 'true'],
		]);

		$this->assertSame(0, $this->rows('edits', 'autosave-reloaded'));
		$location = json_decode($response->getHeaderLine('HX-Location'), true);
		$this->assertSame('/panel/node/autosave-reloaded', $location['path']);
		$this->assertSame('#editor-leave', $location['source']);
	}

	/** @param array<string, mixed> $settings */
	public function testDiscardingTheDraftDropsMyChangesOnlyWhenAsked(): void
	{
		$this->createPage('autosave-discard-kept', 'Live');
		$this->createPage('autosave-discard-dropped', 'Live');

		foreach (['autosave-discard-kept', 'autosave-discard-dropped'] as $uid) {
			$this->assertResponseOk($this->makeRequest('POST', '/panel/node/' . $uid, [
				'headers' => ['HX-Request' => 'true'],
				'body' => ['content' => ['title' => ['value' => ['en' => 'Draft']]], '_complete' => '1'],
			]));
			$this->autosave($uid, 'Mine');
		}

		$this->makeRequest('POST', '/panel/node/autosave-discard-kept/discard', ['headers' => [
			'HX-Request' => 'true',
		]]);
		$this->makeRequest('POST', '/panel/node/autosave-discard-dropped/discard', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['mine' => 'discard'],
		]);

		$this->assertSame(0, $this->rows('drafts', 'autosave-discard-kept'));
		$this->assertSame('Mine', $this->autosavedTitle('autosave-discard-kept'));
		$this->assertSame(0, $this->rows('drafts', 'autosave-discard-dropped'));
		$this->assertSame(0, $this->rows('edits', 'autosave-discard-dropped'));
	}

	private function autosave(string $uid, string $title, string $base = '', array $settings = []): object
	{
		return $this->makeRequest('POST', '/panel/node/' . $uid . '/autosave', [
			'headers' => ['HX-Request' => 'true'],
			'body' => [
				'content' => ['title' => ['value' => ['en' => $title]]],
				...$settings,
				'_complete' => '1',
				'_base' => $base,
			],
		]);
	}

	private function editor(string $uid, string $query = ''): string
	{
		return (string) $this->makeRequest('GET', '/panel/node/' . $uid . $query)->getBody();
	}

	private function createPage(string $uid, string $title): void
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => (int) $this->db()->execute(
				"SELECT type FROM cms.types WHERE handle = 'test-page'",
			)->one()['type'],
			'published' => true,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		]);
	}

	private function liveTitle(string $uid): string
	{
		$row = $this->db()->execute('SELECT content FROM cms.nodes WHERE uid = :uid', ['uid' => $uid])->one();

		return json_decode((string) $row['content'], true)['title']['value']['en'];
	}

	private function autosavedTitle(string $uid): string
	{
		$row = $this->db()->execute(
			'SELECT a.content FROM cms.edits a JOIN cms.nodes n ON n.node = a.node WHERE n.uid = :uid',
			['uid' => $uid],
		)->one();

		return json_decode((string) $row['content'], true)['title']['value']['en'];
	}

	private function rows(string $table, string $uid): int
	{
		return (int) $this->db()->execute(
			"SELECT count(*) AS n FROM cms.{$table} t JOIN cms.nodes n ON n.node = t.node WHERE n.uid = :uid",
			['uid' => $uid],
		)->one()['n'];
	}

	private function editsDiff(string $uid): string
	{
		$response = $this->makeRequest('GET', "/panel/node/{$uid}/autosave/diff", [
			'headers' => ['HX-Request' => 'true'],
		]);
		$this->assertResponseOk($response);

		return (string) $response->getBody();
	}
}
