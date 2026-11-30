<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Plugin\TestPlugin;
use Dom\HTMLDocument;
use Dom\XPath;
use Override;

/**
 * The history dialog: every entry of a node, worded from its actions, a
 * page at a time, with the chosen entry's detail and its load action.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelEditorHistoryDialogTest extends End2EndTestCase
{
	private const string TABS = '//*[@role="tablist"]//*[@role="tab"]';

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
		$plugin->plugin(TestPlugin::class);

		return $plugin;
	}

	public function testEveryEntryIsWordedFromItsActionsNewestFirst(): void
	{
		$this->createPage('dialog-words', 'First', published: false);
		$this->save('dialog-words', 'Online', publish: true);
		$this->save('dialog-words', 'Drafted');
		$this->visibility('dialog-words', ['offline' => '1', 'listed' => '1']);
		$this->visibility('dialog-words', []);

		$dialog = $this->dialog('dialog-words');

		$this->assertSame(
			['Removed from listings', 'Taken offline, with draft', 'Draft saved', 'Published', 'Created'],
			$this->texts(self::TABS . '/*[@class="cms-history-what"]', $dialog),
		);
		$this->assertHtmlNodeExists('(' . self::TABS . ')[1][@aria-disabled="true"]', $dialog);
		$this->assertHtmlNodeCount(4, '//*[@role="tabpanel"]', $dialog);
		$this->assertHtmlNodeExists('(' . self::TABS . ')[2][@aria-selected="true"]', $dialog);
		$this->assertHtmlNodeExists(
			'//*[@role="tabpanel"][not(@hidden)][.//h3="Taken offline, with draft"]//li[.="Title"]',
			$dialog,
		);
		$this->assertHtmlNodeExists(
			'//*[@role="tabpanel"][.//h3="Published"]//li[starts-with(., "Online from ")]',
			$dialog,
		);
		$this->assertHtmlNodeCount(
			4,
			'//*[@role="tabpanel"]//button[starts-with(@aria-label, "Load the version of ")]',
			$dialog,
		);
		$this->assertHtmlNodeMissing('//*[contains(@class, "cms-history-incomplete")]', $dialog);
	}

	public function testAMoveNamesBothParents(): void
	{
		$this->createPage('dialog-parent', 'Parent page', published: false);
		$this->createPage('dialog-moved', 'Child', published: false);
		$this->db()->execute(
			"INSERT INTO cms.events (node, actor, action, data)
				SELECT node, 1, 'moved', '{\"from\": null, \"to\": \"dialog-parent\"}'::jsonb
				FROM cms.nodes WHERE uid = 'dialog-moved'",
		)->run();

		$this->assertSame(
			['Moved: Top level → Parent page', 'Created'],
			$this->texts(self::TABS . '/*[@class="cms-history-what"]', $this->dialog('dialog-moved')),
		);
	}

	public function testAnUnknownNodeHasNoHistory(): void
	{
		$this->assertSame(404, $this->makeRequest('GET', '/panel/node/dialog-unknown/history', [
			'headers' => ['HX-Request' => 'true'],
		])->getStatusCode());
		$this->assertSame(404, $this->makeRequest('POST', '/panel/node/dialog-unknown/history/1/load', [
			'headers' => ['HX-Request' => 'true'],
		])->getStatusCode());
	}

	public function testTheVersionOnlineNowSaysSo(): void
	{
		$this->createPage('dialog-now', 'First', published: false);
		$this->save('dialog-now', 'Online', publish: true);
		$this->save('dialog-now', 'Drafted');

		$dialog = $this->dialog('dialog-now');

		$this->assertHtmlNodeCount(
			1,
			'//*[contains(@class, "cms-history-label")][.="Online now"]/parent::*[@role="tab"]',
			$dialog,
		);
		$this->assertHtmlNodeExists(
			'//*[@role="tab"][*[contains(@class, "cms-history-label")][.="Online now"]][contains(., "Published")]',
			$dialog,
		);
	}

	public function testADiscardedDraftIsOneEntryThatTellsItsLastSave(): void
	{
		$this->createPage('dialog-dropped', 'Live', published: true);
		$this->save('dialog-dropped', 'First draft');
		$this->save('dialog-dropped', 'Second draft');
		$this->makeRequest('POST', '/panel/node/dialog-dropped/discard', ['headers' => ['HX-Request' => 'true']]);

		$dialog = $this->dialog('dialog-dropped');

		$this->assertSame(
			['Draft discarded', 'Draft saved', 'Created'],
			$this->texts(self::TABS . '/*[@class="cms-history-what"]', $dialog),
		);
		$this->assertHtmlNodeExists(
			'//*[@role="tabpanel"][not(@hidden)][.//h3="Draft discarded"]//p[starts-with(., "Last saved: ")]',
			$dialog,
		);
		$this->assertHtmlNodeMissing(
			'//*[contains(., "Discarded draft")][contains(@class, "cms-history-label")]',
			$dialog,
		);
	}

	public function testADiscardedDraftStaysOneEntryAcrossPages(): void
	{
		$this->createPage('dialog-split', 'Live', published: true);
		$this->save('dialog-split', 'Dropped');
		$this->makeRequest('POST', '/panel/node/dialog-split/discard', ['headers' => ['HX-Request' => 'true']]);

		// The discard ends the first page; the save it stands for would begin the next.
		foreach (range(1, 49) as $n) {
			$this->visibility('dialog-split', ($n % 2) === 1 ? [] : ['listed' => '1']);
		}

		$dialog = $this->dialog('dialog-split');
		$more = $this->attribute('//*[@id="cms-history-more"]/*[@hx-get]/@hx-get', $dialog);
		$page = (string) $this->makeRequest('GET', $more, ['headers' => ['HX-Request' => 'true']])->getBody();

		$this->assertHtmlNodeCount(50, self::TABS, $dialog);
		$this->assertSame('Draft discarded', $this->texts(self::TABS . '/*[@class="cms-history-what"]', $dialog)[49]);
		$this->assertSame(['Created'], $this->texts('//*[@role="tab"]/*[@class="cms-history-what"]', $page));
		$this->assertHtmlNodeExists('//*[@id="cms-history-more"][not(*[@hx-get])]', $page);
	}

	public function testAHistoryWhoseEventsBeganLaterSaysSo(): void
	{
		$this->createPage('dialog-incomplete', 'Online', published: true);

		$this->assertHtmlNodeExists(
			'//p[@class="cms-history-incomplete"][contains(., "not recorded")]',
			$this->dialog('dialog-incomplete'),
		);
	}

	public function testACauseFollowsWhatHappened(): void
	{
		$this->createPage('dialog-cause', 'First', published: false);
		$this->save('dialog-cause', 'Second');
		$this->save('dialog-cause', 'First again');
		$this->save('dialog-cause', 'Planned');
		$this->save('dialog-cause', 'Plugged');
		[$first] = $this->revisions('dialog-cause');
		$this->cause('dialog-cause', 'First again', ['source' => 'revert', 'of' => $first]);
		$this->cause('dialog-cause', 'Second', ['source' => 'migration']);
		$this->cause('dialog-cause', 'Planned', ['source' => 'scheduler']);
		$this->cause('dialog-cause', 'Plugged', ['source' => 'test-plugin']);

		$words = $this->texts(self::TABS . '/*[@class="cms-history-what"]', $this->dialog('dialog-cause'));

		$this->assertSame('Saved, planned by the test plugin', $words[0], 'worded in its source\'s catalog');
		$this->assertSame('Saved, scheduler', $words[1], 'a source without its own wording names itself');
		$this->assertStringStartsWith('Saved, from the version of ', $words[2]);
		$this->assertSame('Saved, by a content migration', $words[3]);
	}

	public function testEntriesComeFiftyAtATime(): void
	{
		$this->createPage('dialog-pages', 'First', published: false);

		foreach (range(1, 30) as $n) {
			$this->visibility('dialog-pages', []);
			$this->visibility('dialog-pages', ['listed' => '1']);
		}

		$dialog = $this->dialog('dialog-pages');
		$more = $this->attribute('//*[@id="cms-history-more"]/*[@hx-get]/@hx-get', $dialog);

		$this->assertHtmlNodeCount(50, self::TABS, $dialog);
		$this->assertStringContainsString('before=', $more);

		$page = (string) $this->makeRequest('GET', $more, ['headers' => ['HX-Request' => 'true']])->getBody();

		$this->assertHtmlNodeCount(11, '//*[@hx-swap-oob="beforeend:#cms-history-list"]//*[@role="tab"]', $page);
		$this->assertHtmlNodeExists('//*[@hx-swap-oob="beforeend:#cms-history-details"]/*[@role="tabpanel"]', $page);
		$this->assertHtmlNodeExists('//*[@id="cms-history-more"][@hx-swap-oob="true"][not(button)]', $page);
		$this->assertHtmlNodeMissing('//*[@aria-selected="true"]', $page);
	}

	public function testTheDialogOpensAtAGivenVersionHoweverFarBack(): void
	{
		$this->createPage('dialog-deep', 'First', published: false);
		[$first] = $this->revisions('dialog-deep');

		foreach (range(1, 30) as $n) {
			$this->visibility('dialog-deep', []);
			$this->visibility('dialog-deep', ['listed' => '1']);
		}

		$this->save('dialog-deep', 'Second');

		$dialog = $this->dialog('dialog-deep', ['revision' => (string) $first]);

		$this->assertHtmlNodeCount(1, self::TABS . '[@aria-selected="true"]', $dialog);
		$this->assertHtmlNodeExists(self::TABS . '[@aria-selected="true"][contains(., "Created")]', $dialog);
		$this->assertHtmlNodeCount(62, self::TABS, $dialog);
	}

	public function testALockedNodeOrAUserWhoMayNotChangeItLoadsNothing(): void
	{
		$this->createPage('dialog-locked', 'First', published: false);
		$this->save('dialog-locked', 'Second');
		$this->createPage('dialog-forbidden', 'First', published: false);
		$this->save('dialog-forbidden', 'Second');
		$this->db()->execute("UPDATE cms.nodes SET locked = true WHERE uid = 'dialog-locked'")->run();

		$locked = $this->dialog('dialog-locked');
		$this->authenticateAs('viewer');
		$forbidden = $this->dialog('dialog-forbidden');

		$this->assertHtmlNodeCount(2, '//*[@role="tabpanel"]', $locked);
		$this->assertHtmlNodeMissing('//button[@data-history-load]', $locked);
		$this->assertHtmlNodeCount(2, '//*[@role="tabpanel"]', $forbidden);
		$this->assertHtmlNodeMissing('//button[@data-history-load]', $forbidden);
	}

	public function testTheEditorOpensTheDialogFromTheStatusTabAndItsMenu(): void
	{
		$this->createPage('dialog-ways', 'Only', published: false);

		$editor = (string) $this->makeRequest('GET', '/panel/node/dialog-ways')->getBody();

		$this->assertHtmlNodeExists(
			'//section[h3="History"]//li[contains(., "1 entry in total")]/button[@data-history-open="/panel/node/dialog-ways/history"][normalize-space()="Full history…"]',
			$editor,
		);
		$this->assertHtmlNodeExists(
			'//*[@id="editor-more"]/button[@data-history-open="/panel/node/dialog-ways/history"][contains(., "History…")]',
			$editor,
		);
	}

	/** @param array<string, string> $query */
	private function dialog(string $uid, array $query = []): string
	{
		$response = $this->makeRequest('GET', "/panel/node/{$uid}/history", [
			'headers' => ['HX-Request' => 'true'],
			'query' => $query,
		]);
		$this->assertResponseOk($response);

		return (string) $response->getBody();
	}

	/** @param array<string, string> $body */
	private function visibility(string $uid, array $body): void
	{
		$this->assertResponseOk($this->makeRequest('POST', "/panel/node/{$uid}/visibility", [
			'headers' => ['HX-Request' => 'true'],
			'body' => $body,
		]));
	}

	private function save(string $uid, string $title, bool $publish = false): void
	{
		$this->assertResponseOk($this->makeRequest('POST', '/panel/node/' . $uid, [
			'headers' => ['HX-Request' => 'true'],
			'body' => [
				'content' => ['title' => ['value' => ['en' => $title]]],
				'_complete' => '1',
				...($publish ? ['apply' => 'publish'] : []),
			],
		]));
	}

	/**
	 * Names a cause on the write that saved the title, as a caller would.
	 *
	 * @param array<string, mixed> $cause
	 */
	private function cause(string $uid, string $title, array $cause): void
	{
		$this->db()->execute(
			"UPDATE cms.events e SET data = :data::jsonb FROM cms.nodes n, cms.revisions r
				WHERE n.uid = :uid AND e.node = n.node AND r.revision = e.revision
				AND r.content->'title'->'value'->>'en' = :title",
			['uid' => $uid, 'title' => $title, 'data' => json_encode($cause)],
		)->run();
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

	/** @return list<string> */
	private function texts(string $expression, string $html): array
	{
		$document = HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$texts = [];

		foreach (new XPath($document)->query($expression) as $node) {
			$texts[] = trim((string) $node->textContent);
		}

		return $texts;
	}

	private function attribute(string $expression, string $html): string
	{
		return $this->texts($expression, $html)[0] ?? '';
	}
}
