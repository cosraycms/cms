<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Block\Heading;
use Cosray\Block\RichText as RichTextBlock;
use Cosray\Bootstrap;
use Cosray\Config;
use Cosray\Field\Blocks;
use Cosray\Field\Checkbox;
use Cosray\Field\Image;
use Cosray\Field\Option;
use Cosray\Field\Reference;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Field\TestGrade;
use Cosray\Tests\Fixtures\Node\TestComparedPage;
use Override;

/**
 * The history dialog's comparison of a version with a baseline, worded as
 * the editor shows its fields, and the baselines it offers.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelEditorHistoryDiffTest extends End2EndTestCase
{
	protected function setUp(): void
	{
		parent::setUp();
		$this->loadFixtures('basic-types');
		$this->db()->execute("INSERT INTO cms.types (handle) VALUES ('test-compared-page')")->run();
		$this->authenticateAs('editor');
	}

	#[Override]
	protected function createBootstrap(Config $config): Bootstrap
	{
		$plugin = parent::createBootstrap($config);
		$plugin->node(TestComparedPage::class);

		return $plugin;
	}

	public function testEachKindOfFieldIsShownAsTheEditorWordsIt(): void
	{
		$this->page('diff-other', 'Other page');
		$this->page('diff-second', 'Second page');
		$this->page('diff-kinds', 'Summer fest');
		$first = $this->version('diff-kinds', $this->content(
			category: 'news',
			featured: false,
			body: ['Intro one.', 'Intro two.', 'Food by the club.'],
			related: 'diff-other',
			block: 'We welcome many guests.',
		));
		$second = $this->version('diff-kinds', $this->content(
			title: 'Summer fest 2026 in the park',
			category: 'event',
			featured: true,
			body: ['Intro one.', 'Intro two.', 'Food by the parents.', 'Rain moves it inside.'],
			related: 'diff-second',
			block: 'We welcome all guests.',
			heading: true,
		));

		$diff = $this->diff('diff-kinds', $second, $first);

		$this->assertHtmlNodeExists('//section[h4="Category"]//del[contains(., "News")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Category"]//ins[contains(., "Event")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Featured"]//ins[contains(., "Yes")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Title"]//del[contains(., "2025")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Title"]//ins[contains(., "2026")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Body"]//*[contains(., "2 unchanged paragraphs")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Body"]//del[contains(., "club")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Body"]//ins[contains(., "Rain moves it inside.")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Related"]//del[contains(., "Other page")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Related"]//ins[contains(., "Second page")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Cover"]//del[contains(., "no longer exists")]', $diff);
		$this->assertHtmlNodeExists(
			'//section[h4="Sections"]//li[contains(., "changed")]//section//ins[contains(., "all")]',
			$diff,
		);
		$this->assertHtmlNodeExists(
			'//section[h4="Sections"]//li[contains(., "Heading")][contains(., "added")]',
			$diff,
		);
		$this->assertHtmlNodeExists('//section[h4="Grade"]//del[contains(., "Grade 2")]', $diff);
		$this->assertHtmlNodeExists('//section[h4="Grade"]//ins[contains(., "Grade 3")]', $diff);
		$this->assertSame(
			['Title', 'Category', 'Featured', 'Body', 'Cover', 'Related', 'Sections', 'Grade'],
			$this->labels($diff),
			'in the order of the form',
		);
	}

	public function testABaselineEqualToTheVersionSaysSo(): void
	{
		$first = $this->page('diff-same', 'Same');

		$this->assertHtmlNodeExists('//p[.="No differences"]', $this->diff('diff-same', $first, $first));
	}

	public function testARevisionOfAnotherNodeIsRefused(): void
	{
		$mine = $this->page('diff-mine', 'Mine');
		$theirs = $this->page('diff-theirs', 'Theirs');

		$this->assertSame(400, $this->fetch('diff-mine', $mine, $theirs)->getStatusCode());
		$this->assertSame(400, $this->fetch('diff-mine', $theirs, $mine)->getStatusCode());
	}

	public function testTheDialogOffersTheBaselinesThatApply(): void
	{
		$first = $this->page('diff-baselines', 'First', published: true);
		$second = $this->version('diff-baselines', $this->content(title: 'Second'));
		$this->assertResponseOk($this->makeRequest('POST', '/panel/node/diff-baselines', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['content' => ['title' => ['value' => ['en' => 'Drafted']]], '_complete' => '1'],
		]));
		$draft = (int) $this->db()->execute(
			"SELECT d.revision FROM cms.drafts d JOIN cms.nodes n ON n.node = d.node WHERE n.uid = 'diff-baselines'",
		)->one()['revision'];

		$dialog = $this->dialog('diff-baselines');
		$saved = $this->panel($dialog, 'Saved');
		$created = $this->panel($dialog, 'Created');

		$this->assertSame(
			['previous' => (string) $first, 'online' => (string) $second, 'current' => (string) $draft],
			$this->baselines($dialog, $saved),
		);
		$this->assertSame(['online', 'current'], array_keys($this->baselines($dialog, $created)), 'nothing before it');
		$this->assertHtmlNodeExists(
			"//*[@id='{$saved}']//*[@data-diff][contains(@data-diff, '/panel/node/diff-baselines/history/{$second}/diff')]",
			$dialog,
		);
	}

	public function testTheStatusTabComparesADraftOnly(): void
	{
		$this->page('diff-status', 'Live', published: true);
		$this->version('diff-status', $this->content(title: 'Live'));
		$compare = '//*[@id="editor-status-panel"]//button[@data-history-open][normalize-space()="Compare"]';

		$this->assertHtmlNodeMissing($compare, $this->editor('diff-status'));

		$this->assertResponseOk($this->makeRequest('POST', '/panel/node/diff-status', [
			'headers' => ['HX-Request' => 'true'],
			'body' => ['content' => ['title' => ['value' => ['en' => 'Drafted']]], '_complete' => '1'],
		]));

		$this->assertHtmlNodeExists(
			$compare
				. '[contains(@data-history-open, "against=online")][@aria-label="Compare the draft with the online version"]',
			$this->editor('diff-status'),
		);
	}

	/**
	 * @param list<string> $body
	 * @return array<string, mixed>
	 */
	private function content(
		string $title = 'Summer fest 2025 in the park',
		string $category = 'news',
		bool $featured = false,
		array $body = [],
		?string $related = null,
		?string $block = null,
		bool $heading = false,
	): array {
		$doc = static fn(array $paragraphs): array => [
			'type' => 'doc',
			'content' => array_map(
				static fn(string $text): array => [
					'type' => 'paragraph',
					'content' => [['type' => 'text', 'text' => $text]],
				],
				$paragraphs,
			),
		];
		$rows = $block === null
			? []
			: [[
				'uid' => 'row-text',
				'type' => RichTextBlock::class,
				'fields' => [
					'text' => [
						'type' => RichText::class,
						'format' => 'cosray-richtext',
						'version' => 1,
						'value' => ['en' => $doc([$block])],
					],
				],
				'layout' => ['col' => 1, 'row' => 1, 'colspan' => 12, 'rowspan' => 1],
			]];

		if ($heading) {
			$rows[] = [
				'uid' => 'row-heading',
				'type' => Heading::class,
				'fields' => ['text' => ['type' => Text::class, 'value' => ['en' => 'Directions']]],
				'layout' => ['col' => 1, 'row' => 2, 'colspan' => 12, 'rowspan' => 1],
			];
		}

		return [
			'title' => ['type' => Text::class, 'value' => ['en' => $title]],
			'category' => ['type' => Option::class, 'value' => ['zxx' => $category]],
			'featured' => ['type' => Checkbox::class, 'value' => ['zxx' => $featured]],
			'body' => $body === []
				? ['type' => RichText::class, 'value' => ['en' => null]]
				: [
					'type' => RichText::class,
					'format' => 'cosray-richtext',
					'version' => 1,
					'value' => ['en' => $doc($body)],
				],
			'cover' => [
				'type' => Image::class,
				'value' => ['zxx' => [['uid' => $related === 'diff-second' ? 'asset-new' : 'asset-old']]],
			],
			'related' => [
				'type' => Reference::class,
				'value' => ['zxx' => $related === null ? [] : [['uid' => $related]]],
			],
			'sections' => ['type' => Blocks::class, 'value' => ['zxx' => $rows]],
			'grade' => ['type' => TestGrade::class, 'value' => ['zxx' => $heading ? 3 : 2]],
		];
	}

	/** Creates the node with its first revision, the title alone, and returns it. */
	private function page(string $uid, string $title, bool $published = false): int
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => (int) $this->db()->execute(
				"SELECT type FROM cms.types WHERE handle = 'test-compared-page'",
			)->one()['type'],
			'published' => $published,
			'title' => ['en' => $title],
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		]);

		return $this->main($uid);
	}

	/**
	 * Saves a later state as the main version, as the store would, and
	 * returns its revision.
	 *
	 * @param array<string, mixed> $content
	 */
	private function version(string $uid, array $content): int
	{
		$revision = (int) $this->db()->execute(
			"INSERT INTO cms.revisions (node, base, editor, created, content, settings)
				SELECT node, revision, 1, clock_timestamp(), :content::jsonb, '{}'::jsonb FROM cms.nodes WHERE uid = :uid
				RETURNING revision",
			['uid' => $uid, 'content' => json_encode($content)],
		)->one()['revision'];
		$this->db()->execute(
			'UPDATE cms.nodes n SET revision = r.revision, content = r.content
				FROM cms.revisions r WHERE r.revision = :revision AND n.node = r.node',
			['revision' => $revision],
		)->run();
		$this->db()->execute(
			"INSERT INTO cms.events (node, actor, action, revision)
				SELECT node, 1, 'saved', :revision FROM cms.revisions WHERE revision = :revision",
			['revision' => $revision],
		)->run();

		return $revision;
	}

	private function main(string $uid): int
	{
		return (int) $this->db()->execute('SELECT revision FROM cms.nodes WHERE uid = :uid', [
			'uid' => $uid,
		])->one()['revision'];
	}

	private function fetch(string $uid, int $revision, int $against): \Psr\Http\Message\ResponseInterface
	{
		return $this->makeRequest('GET', "/panel/node/{$uid}/history/{$revision}/diff", [
			'headers' => ['HX-Request' => 'true'],
			'query' => ['against' => (string) $against],
		]);
	}

	private function diff(string $uid, int $revision, int $against): string
	{
		$response = $this->fetch($uid, $revision, $against);
		$this->assertResponseOk($response);

		return (string) $response->getBody();
	}

	private function dialog(string $uid): string
	{
		return (string) $this->makeRequest('GET', "/panel/node/{$uid}/history", [
			'headers' => ['HX-Request' => 'true'],
		])->getBody();
	}

	private function editor(string $uid): string
	{
		return (string) $this->makeRequest('GET', '/panel/node/' . $uid)->getBody();
	}

	/** The id of the detail whose title starts with the words. */
	private function panel(string $dialog, string $what): string
	{
		$document = \Dom\HTMLDocument::createFromString($dialog, LIBXML_NOERROR);

		foreach (new \Dom\XPath($document)->query('//*[@role="tabpanel"]') as $panel) {
			if (str_starts_with(trim((string) $panel->querySelector('h3')?->textContent), $what)) {
				return (string) $panel->getAttribute('id');
			}
		}

		$this->fail("No detail for {$what}");
	}

	/** @return array<string, string> the baselines a detail offers, by kind */
	private function baselines(string $dialog, string $panel): array
	{
		$document = \Dom\HTMLDocument::createFromString($dialog, LIBXML_NOERROR);
		$baselines = [];

		foreach ($document->getElementById($panel)?->querySelectorAll('[data-against]') ?? [] as $button) {
			$baselines[(string) $button->getAttribute('data-against')] = (string) $button->getAttribute(
				'data-revision',
			);
		}

		return $baselines;
	}

	/** @return list<string> */
	private function labels(string $diff): array
	{
		$document = \Dom\HTMLDocument::createFromString('<!doctype html><body>' . $diff, LIBXML_NOERROR);

		return array_map(
			static fn(\Dom\Element $heading): string => trim((string) $heading->textContent),
			iterator_to_array($document->querySelectorAll('.cms-diff > section > h4')),
		);
	}
}
