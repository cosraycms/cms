<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Override;
use Psr\Http\Message\ResponseInterface;

/**
 * The status tab's earlier versions and loading one into the editor as the
 * user's unsaved edits, which writes nothing to the node.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelEditorHistoryTest extends End2EndTestCase
{
	private const string ROWS = '//section[h3="History"]//li[@data-kind]';

	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->authenticateAs('editor');
	}

	#[Override]
	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->policy()->role('viewer', 'Viewer');
		$plugin->policy()->allow('role:viewer', 'panel');

		return $plugin;
	}

	public function testTheStatusTabListsEarlierVersionsNewestFirst(): void
	{
		$this->createPage('history-list', 'First', published: false);
		$this->save('history-list', 'Second');
		$saved = $this->save('history-list', 'Third');

		$editor = $this->editor('history-list');

		$this->assertHtmlNodeCount(2, self::ROWS, $editor);
		$this->assertHtmlNodeExists(self::ROWS . '[1][contains(., "Changed: Title")]', $editor);
		$this->assertHtmlNodeExists(self::ROWS . '[2][contains(., "Created")]', $editor);
		$this->assertHtmlNodeCount(
			2,
			self::ROWS
				. '//button[starts-with(@aria-label, "Compare the version of ")]'
				. '[starts-with(@data-history-open, "/panel/node/history-list/history?revision=")]'
				. '[contains(@data-history-open, "against=current")]',
			$editor,
		);
		$this->assertHtmlNodeCount(
			2,
			'//*[@id="editor-status-panel" and @hx-swap-oob="true"]' . self::ROWS,
			$this->getHtmlResponse($saved),
		);
	}

	public function testARowSaysWhatItsVersionChanged(): void
	{
		$this->createPage('history-words', 'First', published: false);
		$this->save('history-words', 'Second');
		// Versions from before events were kept, as an older history converted them.
		$this->db()->execute(
			"INSERT INTO cms.revisions (node, base, editor, created, content, settings)
				SELECT n.node, n.revision, 1, clock_timestamp(), n.content || jsonb_build_object(
					'teaser', n.content->'title', 'intro', n.content->'title',
					'summary', n.content->'title', 'body', n.content->'title'
				), r.settings || '{\"handle\": \"renamed\"}'
				FROM cms.nodes n JOIN cms.revisions r ON r.revision = n.revision WHERE n.uid = 'history-words'",
		)->run();
		$this->db()->execute(
			"INSERT INTO cms.revisions (node, base, editor, created, content, settings)
				SELECT node, revision, 1, clock_timestamp(), content, settings FROM cms.revisions
				WHERE revision = (SELECT max(r.revision) FROM cms.revisions r
					JOIN cms.nodes n ON n.node = r.node WHERE n.uid = 'history-words')",
		)->run();
		$this->save('history-words', 'Third');

		$editor = $this->editor('history-words');

		$this->assertHtmlNodeExists(self::ROWS . '[1][contains(., "No content changes")]', $editor);
		// Fields the type no longer has by their names, the handle among the rest.
		$this->assertHtmlNodeExists(
			self::ROWS . '[2][contains(., "Changed: body, intro, teaser and 2 more")]',
			$editor,
		);
	}

	public function testANodeWithoutEarlierVersionsListsNone(): void
	{
		$this->createPage('history-none', 'Only', published: false);

		$this->assertHtmlNodeMissing(self::ROWS, $this->editor('history-none'));
	}

	public function testTheLastOnlineVersionStaysAmongTheRows(): void
	{
		$this->createPage('history-online', 'Online', published: true);
		$this->save('history-online', 'Seen', publish: true);
		$this->assertResponseOk($this->makeRequest('POST', '/panel/node/history-online/visibility', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['offline' => '1', 'listed' => '1'],
		]));

		foreach (range(1, 6) as $n) {
			$this->save('history-online', "Offline {$n}");
		}

		$editor = $this->editor('history-online');

		$this->assertHtmlNodeCount(5, self::ROWS, $editor);
		$this->assertHtmlNodeCount(1, self::ROWS . '[contains(., "Last online")]', $editor);
		$this->assertHtmlNodeExists(self::ROWS . '[5][contains(., "Last online")]', $editor);
	}

	public function testADiscardedDraftIsLabelled(): void
	{
		$this->createPage('history-discarded', 'Live', published: true);
		$this->save('history-discarded', 'Drafted');
		$this->makeRequest('POST', '/panel/node/history-discarded/discard', ['headers' => ['HX-Request' => 'true']]);

		$this->assertHtmlNodeExists(
			self::ROWS . '[contains(., "Discarded draft")]',
			$this->editor('history-discarded'),
		);
	}

	public function testLoadingAVersionKeepsItAsTheUsersUnsavedEdits(): void
	{
		$this->createPage('history-load', 'First', published: false);
		$this->save('history-load', 'Second');
		$events = $this->rows('events', 'history-load');

		$response = $this->load('history-load', $this->revisions('history-load')[0]);

		$this->assertResponseOk($response);
		$this->assertHtmlNodeExists(
			'//*[@data-toast="success"][starts-with(., "Version of ")][contains(., "not saved yet")]',
			$this->getHtmlResponse($response),
		);
		$this->assertSame(
			'/panel/node/history-load',
			json_decode($response->getHeaderLine('HX-Location'), true)['path'],
		);
		$this->assertSame('First', $this->editedTitle('history-load'));
		$this->assertSame('Second', $this->liveTitle('history-load'));
		$this->assertSame($events, $this->rows('events', 'history-load'), 'loading records nothing');

		$editor = $this->editor('history-load');

		$this->assertHtmlNodeExists('//input[@name="content[title][value][en]"][@value="First"]', $editor);
		$this->assertHtmlNodeExists('//*[@data-field="title"]//*[@data-restored-mark]', $editor);
		$this->assertHtmlNodeExists(
			"//*[@id='editor-status-dots']/*[@data-stage='mine' and @data-state='present']",
			$editor,
		);
		// With unsaved edits, loading asks first.
		$this->assertHtmlNodeExists(
			'//button[@data-history-load][@type="button"][@popovertarget]',
			(string) $this->makeRequest('GET', '/panel/node/history-load/history', [
				'headers' => ['HX-Request' => 'true'],
			])->getBody(),
		);

		$this->makeRequest('POST', '/panel/node/history-load/autosave/discard', ['headers' => [
			'HX-Request' => 'true',
		]]);

		$this->assertSame(0, $this->rows('edits', 'history-load'), 'discarding undoes the load');
	}

	public function testLoadingReplacesTheUsersEarlierEdits(): void
	{
		$this->createPage('history-replace', 'First', published: false);
		$this->save('history-replace', 'Second');
		$this->autosave('history-replace', 'Mine');

		$this->assertResponseOk($this->load('history-replace', $this->revisions('history-replace')[0]));

		$this->assertSame('First', $this->editedTitle('history-replace'));
	}

	public function testAVersionEqualToTheWorkingStateLoadsNothing(): void
	{
		$this->createPage('history-same', 'Created', published: false);
		$this->save('history-same', 'Same');
		$this->save('history-same', 'Other');
		$this->save('history-same', 'Same');

		$response = $this->load('history-same', $this->revisions('history-same')[1]);

		$this->assertResponseOk($response);
		$this->assertHtmlNodeExists('//*[@data-toast="info"]', $this->getHtmlResponse($response));
		$this->assertSame('', $response->getHeaderLine('HX-Location'));
		$this->assertSame(0, $this->rows('edits', 'history-same'));
	}

	public function testARevisionOfAnotherNodeIsRefused(): void
	{
		$this->createPage('history-mine', 'Mine', published: false);
		$this->createPage('history-theirs', 'Theirs', published: false);

		$response = $this->load('history-mine', $this->revisions('history-theirs')[0]);

		$this->assertSame(400, $response->getStatusCode());
		$this->assertSame(0, $this->rows('edits', 'history-mine'));
	}

	public function testALockedNodeListsItsVersionsButLoadsNone(): void
	{
		$this->createPage('history-locked', 'First', published: false);
		$this->save('history-locked', 'Second');
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'history-locked'")->run();

		$editor = $this->editor('history-locked');
		$response = $this->load('history-locked', $this->revisions('history-locked')[0]);

		$this->assertHtmlNodeCount(1, self::ROWS . '//button[@data-history-open]', $editor);
		$this->assertSame(409, $response->getStatusCode());
		$this->assertSame(0, $this->rows('edits', 'history-locked'));
	}

	public function testAUserWhoMayNotChangeTheNodeLoadsNothing(): void
	{
		$this->createPage('history-forbidden', 'First', published: false);
		$this->save('history-forbidden', 'Second');
		$this->authenticateAs('viewer');

		$response = $this->load('history-forbidden', $this->revisions('history-forbidden')[0]);

		$this->assertSame(403, $response->getStatusCode());
		$this->assertSame(0, $this->rows('edits', 'history-forbidden'));
		$this->assertHtmlNodeCount(
			1,
			self::ROWS . '//button[@data-history-open]',
			$this->editor('history-forbidden'),
		);
	}

	public function testTheLastRowCountsTheEntriesOfTheWholeHistory(): void
	{
		$this->createPage('history-count', 'Live', published: true);
		$this->save('history-count', 'Drafted');
		$this->makeRequest('POST', '/panel/node/history-count/discard', ['headers' => ['HX-Request' => 'true']]);

		$dialog = (string) $this->makeRequest('GET', '/panel/node/history-count/history', [
			'headers' => ['HX-Request' => 'true'],
		])->getBody();

		$this->assertHtmlNodeCount(2, '//*[@role="tab"]', $dialog);
		$this->assertHtmlNodeExists(
			'//section[h3="History"]//li[not(@data-kind)][contains(., "2 entries in total")]',
			$this->editor('history-count'),
		);
	}

	private function load(string $uid, int $revision): ResponseInterface
	{
		return $this->makeRequest('POST', "/panel/node/{$uid}/history/{$revision}/load", [
			'headers' => ['HX-Request' => 'true'],
		]);
	}

	private function save(string $uid, string $title, bool $publish = false): ResponseInterface
	{
		$response = $this->makeRequest('POST', '/panel/node/' . $uid, [
			'headers' => ['HX-Request' => 'true'],
			'body' => [
				'content' => ['title' => ['value' => ['en' => $title]]],
				'_complete' => '1',
				...($publish ? ['apply' => 'publish'] : []),
			],
		]);
		$this->assertResponseOk($response);

		return $response;
	}

	private function autosave(string $uid, string $title): void
	{
		$this->assertResponseOk($this->makeRequest('POST', '/panel/node/' . $uid . '/autosave', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['content' => ['title' => ['value' => ['en' => $title]]], '_complete' => '1'],
		]));
	}

	private function editor(string $uid): string
	{
		return (string) $this->makeRequest('GET', '/panel/node/' . $uid)->getBody();
	}

	private function createPage(string $uid, string $title, bool $published): void
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => (int) $this->db()->execute(
				"SELECT type FROM cms.types WHERE handle = 'test-page'",
			)->one()['type'],
			'published' => $published,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		]);
	}

	/** @return list<int> oldest first */
	private function revisions(string $uid): array
	{
		return array_map(
			static fn(array $row): int => (int) $row['revision'],
			$this->db()->execute(
				'SELECT r.revision FROM cms.revisions r JOIN cms.nodes n ON n.node = r.node
					WHERE n.uid = :uid ORDER BY r.revision',
				['uid' => $uid],
			)->all(),
		);
	}

	private function liveTitle(string $uid): string
	{
		$row = $this->db()->execute('SELECT content FROM cms.nodes WHERE uid = :uid', ['uid' => $uid])->one();

		return json_decode((string) $row['content'], true)['title']['value']['en'];
	}

	private function editedTitle(string $uid): string
	{
		$row = $this->db()->execute(
			'SELECT e.content FROM cms.edits e JOIN cms.nodes n ON n.node = e.node WHERE n.uid = :uid',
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
}
