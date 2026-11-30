<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Verba\Verba;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Node\History;
use Cosray\Node\PathManager;
use Cosray\Node\ReservedPaths;
use Cosray\Node\Store;
use Cosray\Node\Wrapper;
use Cosray\Panel\FieldNames;
use Cosray\Panel\HistoryEntries;
use Cosray\Tests\Fixtures\Node\TestArticle;
use Cosray\Tests\IntegrationTestCase;
use DateTimeImmutable;

/**
 * How the history dialog words what each write did, read from real writes
 * of the store.
 *
 * @internal
 *
 * @coversNothing
 */
final class PanelHistoryEntriesTest extends IntegrationTestCase
{
	private Context $context;
	private Cms $cms;
	private Store $store;

	protected function setUp(): void
	{
		parent::setUp();
		$this->context = $this->createContext();
		Verba::activate($this->context->translator());
		$services = Services::withDefaults();
		$this->cms = new Cms($this->context, $services);
		$this->store = new Store(
			$this->context->db,
			new PathManager(ReservedPaths::fromConfig($this->context->config)),
			$services->types,
			$this->cms->nodeFactory()->uid(),
			factory: $this->cms->nodeFactory(),
			cms: $this->cms,
			context: $this->context,
		);
		$this->createTestType('test-article');
	}

	public function testEveryWriteIsWordedFromItsActionsTogether(): void
	{
		$this->create('words-parent', 'Parent', published: false);
		$this->create('words-gone', 'Gone', published: false);
		$this->create('words', 'Live', published: true);
		$this->draft('words', 'Changed');
		$this->store->applyDraft($this->node('words'), $this->context->locales(), Actor::system());
		$this->draft('words', 'Dropped');
		$this->store->discard($this->node('words'), Actor::system());
		$this->store->published($this->node('words'), false, $this->context->locales(), Actor::system());
		$this->store->published($this->node('words'), true, $this->context->locales(), Actor::system());
		$this->save('words', 'Changed', parent: 'words-parent');
		$this->save('words', 'Changed', parent: 'words-gone');
		$this->save('words', 'Changed', parent: null);

		$this->assertSame(
			[
				'Moved: Unknown entry → Top level',
				'Moved: Parent → Unknown entry',
				'Moved: Top level → Parent',
				'Published',
				'Taken offline',
				'Draft discarded',
				'Draft saved',
				'Changes published',
				'Draft saved',
				'Created and published',
			],
			array_map($this->view('words')->what(...), $this->history('words')->entries()),
		);
	}

	public function testANodeBackFromTheTrashAndItsEarlierVersionsAreWordedToo(): void
	{
		$this->create('words-trash', 'Live', published: false);
		$this->store->delete($this->node('words-trash'), Actor::system());
		// No restore records an event yet; a node restored by hand keeps its history.
		$this->db()->execute("UPDATE cms.nodes SET deleted = NULL WHERE uid = 'words-trash'")->run();
		$this->db()->execute(
			"INSERT INTO cms.revisions (node, base, editor, content)
				SELECT node, revision, 1, content FROM cms.nodes WHERE uid = 'words-trash'",
		)->run();

		$history = $this->history('words-trash');
		$rows = array_map($this->view('words-trash')->row(...), $history->entries());

		$this->assertSame(
			['Earlier version', 'Moved to the trash', 'Created'],
			array_column($rows, 'what'),
		);
		$this->assertSame('No content changes', $rows[0]['note']);
	}

	public function testTheCountIsOfTheEntriesTheDialogLists(): void
	{
		$this->create('words-counted', 'Live', published: true);
		$this->draft('words-counted', 'Dropped');
		$this->store->discard($this->node('words-counted'), Actor::system());

		$history = $this->history('words-counted');

		// The discard stands for the draft's last save, which is a write too.
		$this->assertCount(3, $history->entries());
		$this->assertCount(2, $this->view('words-counted')->page(50)['entries']);
		$this->assertSame(2, HistoryEntries::count($history));
	}

	private function view(string $uid): HistoryEntries
	{
		$plain = static fn(DateTimeImmutable $at): string => $at->format('Y-m-d');

		return new HistoryEntries(
			$this->history($uid),
			new FieldNames(['title' => 'Title']),
			static fn(string $value, bool $time): string => $value,
			$plain,
			$plain,
			// The title of a parent the panel no longer finds is unknown.
			static fn(string $uid): ?string => $uid === 'words-parent' ? 'Parent' : null,
		);
	}

	private function history(string $uid): History
	{
		$history = $this->cms->node->history($uid);
		$this->assertNotNull($history);

		return $history;
	}

	private function create(string $uid, string $title, bool $published): void
	{
		$this->store->create(
			$this->cms->nodeFactory()->blueprint(TestArticle::class, $this->context, $this->cms),
			$this->payload($uid, $title, $published),
			$this->context->locales(),
			Actor::system(),
		);
	}

	private function save(string $uid, string $title, ?string $parent): void
	{
		$this->store->save(
			$this->node($uid),
			[...$this->payload($uid, $title, true), 'parent' => $parent],
			$this->context->locales(),
			Actor::system(),
		);
	}

	private function draft(string $uid, string $title): void
	{
		$this->store->draft(
			$this->node($uid),
			$this->payload($uid, $title, true),
			$this->context->locales(),
			Actor::system(),
		);
	}

	/** @return array<string, mixed> */
	private function payload(string $uid, string $title, bool $published): array
	{
		return [
			'uid' => $uid,
			'handle' => null,
			'published' => $published,
			'hidden' => false,
			'locked' => false,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		];
	}

	private function node(string $uid): object
	{
		$node = $this->cms->node->byUid($uid, published: null);
		$this->assertNotNull($node);

		return Wrapper::unwrap($node);
	}
}
