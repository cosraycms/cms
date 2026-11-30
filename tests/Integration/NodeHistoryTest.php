<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Core\Exception\HttpBadRequest;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Field;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Node\Diff\Document;
use Cosray\Node\Diff\Item;
use Cosray\Node\Diff\Items;
use Cosray\Node\Diff\Part;
use Cosray\Node\Diff\Row;
use Cosray\Node\Diff\Rows;
use Cosray\Node\Diff\Segment;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;
use Cosray\Node\History;
use Cosray\Node\History\Change;
use Cosray\Node\History\Entry;
use Cosray\Node\PathManager;
use Cosray\Node\ReservedPaths;
use Cosray\Node\Store;
use Cosray\Node\Wrapper;
use Cosray\Node\Writer;
use Cosray\Tests\Fixtures\Node\TestArticle;
use Cosray\Tests\Fixtures\Node\TestDraftPage;
use Cosray\Tests\IntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeHistoryTest extends IntegrationTestCase
{
	private Context $context;
	private Cms $cms;
	private Store $store;
	private Services $services;
	private int $articleType;

	protected function setUp(): void
	{
		parent::setUp();
		$this->context = $this->createContext();
		$this->services = Services::withDefaults();
		$this->cms = new Cms($this->context, $this->services);
		$this->store = new Store(
			$this->context->db,
			new PathManager(ReservedPaths::fromConfig($this->context->config)),
			$this->services->types,
			$this->cms->nodeFactory()->uid(),
			factory: $this->cms->nodeFactory(),
			cms: $this->cms,
			context: $this->context,
		);
		$this->articleType = $this->createTestType('test-article');
		$this->createTestType('test-draft-page');
	}

	public function testEachWriteIsAnEntryNewestFirstWithWhatItChanged(): void
	{
		$author = new Actor($this->createTestUser(['uid' => 'history-author', 'data' => ['name' => 'Ada']]));
		$this->create('history-saved', 'First', published: false, actor: $author);
		$first = $this->mainRevision('history-saved');
		$this->save('history-saved', 'Second', published: false);
		$this->save('history-saved', 'Second', ['content' => 'Body'], published: false, handle: 'saved');

		[$handled, $saved, $created] = $this->history('history-saved')->entries();

		$this->assertSame(['created'], $created->actions);
		$this->assertSame('Ada', $created->actor);
		$this->assertSame($first, $created->revision);
		$this->assertSame(Entry::VERSION, $created->kind);
		$this->assertNull($created->previous);
		$this->assertNull($created->changed, 'the first revision has nothing before it');
		$this->assertSame(['saved'], $saved->actions);
		$this->assertSame('system', $saved->actor);
		$this->assertSame($first, $saved->previous);
		$this->assertSame(['title'], $saved->changed);
		$this->assertSame($this->mainRevision('history-saved'), $handled->revision);
		$this->assertSame(['content', History::HANDLE], $handled->changed);
		$this->assertGreaterThan($saved->at, $handled->at);
	}

	public function testAStatusChangeIsAnEntryWithoutARevision(): void
	{
		$this->createTestNode(['uid' => 'history-parent', 'type' => $this->articleType]);
		$this->create('history-status', 'Live', published: false);
		$this->store->published($this->node('history-status'), true, $this->context->locales(), Actor::system());
		$this->store->hide($this->node('history-status'), true, Actor::system());
		$this->store->hide($this->node('history-status'), false, Actor::system());
		$this->store->save(
			$this->node('history-status'),
			['parent' => 'history-parent'] + $this->payload('history-status', 'Live'),
			$this->context->locales(),
			Actor::system(),
		);

		$entries = $this->history('history-status')->entries();

		$this->assertSame(
			[['moved'], ['shown'], ['hidden'], ['published'], ['created']],
			array_map(static fn(Entry $entry): array => $entry->actions, $entries),
		);
		$this->assertSame(['from' => null, 'to' => 'history-parent'], $entries[0]->move);
		$this->assertSame([], $entries[0]->cause);

		foreach (array_slice($entries, 0, 4) as $entry) {
			$this->assertNull($entry->revision);
			$this->assertNull($entry->kind);
			$this->assertNull($entry->changed);
		}
	}

	public function testDraftSavesAreEntriesButNoVersions(): void
	{
		$this->create('history-drafts', 'Live');
		$live = $this->mainRevision('history-drafts');
		$this->draft('history-drafts', 'Draft one');
		$one = $this->draftRevision('history-drafts');
		$this->draft('history-drafts', 'Draft one', ['content' => 'Body']);
		$two = $this->draftRevision('history-drafts');

		$history = $this->history('history-drafts');
		[$second, $first] = $history->entries();

		$this->assertSame(['drafted'], $first->actions);
		$this->assertSame(Entry::DRAFT, $first->kind);
		$this->assertSame($live, $first->previous);
		$this->assertSame(['title'], $first->changed);
		$this->assertSame($two, $second->revision);
		$this->assertSame($one, $second->previous, 'a draft save replaced the one before');
		$this->assertSame(['content'], $second->changed);
		$this->assertSame([], $history->versions(), 'the main version and the draft show elsewhere');

		$this->store->applyDraft($this->node('history-drafts'), $this->context->locales(), Actor::system());
		$history = $this->history('history-drafts');
		$applied = $history->entries()[0];

		$this->assertSame(['applied'], $applied->actions);
		$this->assertSame($two, $applied->revision, 'a draft applied as it is becomes main itself');
		$this->assertSame(Entry::VERSION, $applied->kind);
		$this->assertSame($live, $applied->previous);
		$this->assertSame(['title', 'content'], $applied->changed);
		$this->assertSame(Entry::VERSION, $history->entries()[1]->kind, 'the save that is main now');
		$this->assertSame(Entry::DRAFT, $history->entries()[2]->kind);
		$this->assertSame(
			[[$live, ['created', 'published']]],
			array_map(static fn(Entry $entry): array => [$entry->revision, $entry->actions], $history->versions()),
		);
	}

	public function testApplyingAChangedDraftComparesWithTheMainVersionBefore(): void
	{
		$this->create('history-changed', 'Live');
		$live = $this->mainRevision('history-changed');
		$this->draft('history-changed', 'Drafted');
		$drafted = $this->draftRevision('history-changed');
		$this->store->apply(
			$this->node('history-changed'),
			$this->payload('history-changed', 'Drafted', ['content' => 'Body']),
			$this->context->locales(),
			Actor::system(),
		);

		$history = $this->history('history-changed');
		$applied = $history->entries()[0];

		$this->assertNotSame($drafted, $applied->revision);
		$this->assertSame($live, $applied->previous);
		$this->assertSame(['title', 'content'], $applied->changed);
		$this->assertSame(
			[$live],
			array_map(static fn(Entry $entry): ?int => $entry->revision, $history->versions()),
			'the intermediate draft is no version',
		);
	}

	public function testADiscardedDraftIsAVersion(): void
	{
		$publisher = new Actor($this->createTestUser(['uid' => 'history-discarder', 'data' => ['name' => 'Bea']]));
		$this->create('history-discarded', 'Live');
		$live = $this->mainRevision('history-discarded');
		$this->draft('history-discarded', 'Dropped');
		$dropped = $this->draftRevision('history-discarded');
		$this->store->discard($this->node('history-discarded'), $publisher);

		$history = $this->history('history-discarded');
		$discarded = $history->entries()[0];

		$this->assertSame(['discarded'], $discarded->actions);
		$this->assertSame('Bea', $discarded->actor);
		$this->assertSame($dropped, $discarded->revision);
		$this->assertSame(Entry::DISCARDED, $discarded->kind);
		$this->assertSame($live, $discarded->previous);
		$this->assertSame(['title'], $discarded->changed);
		$this->assertSame(Entry::DISCARDED, $history->entries()[1]->kind, 'its draft save too');
		$this->assertSame(
			[[$dropped, Entry::DISCARDED]],
			array_map(static fn(Entry $entry): array => [$entry->revision, $entry->kind], $history->versions()),
		);
	}

	public function testTakingANodeWithItsDraftOfflineKeepsTheVersionVisitorsSaw(): void
	{
		$this->create('history-folded', 'Live');
		$live = $this->mainRevision('history-folded');
		$this->draft('history-folded', 'Folded');
		$this->store->published($this->node('history-folded'), false, $this->context->locales(), Actor::system());

		$history = $this->history('history-folded');
		[$offline, $drafted, $created] = $history->entries();
		$lastOnline = $history->lastOnline();

		$this->assertSame(['applied', 'unpublished'], $offline->actions);
		$this->assertSame($drafted->revision, $offline->revision);
		$this->assertSame($live, $offline->previous);
		$this->assertSame(['title'], $offline->changed);
		$this->assertNotNull($lastOnline);
		$this->assertSame($live, $lastOnline->revision);
		$this->assertSame($created->id, $lastOnline->id);
		$this->assertTrue($history->complete());
		$this->assertCount(1, $lastOnline->online);
		$this->assertEquals($created->at, $lastOnline->online[0]->from);
		$this->assertEquals($offline->at, $lastOnline->online[0]->until);
		$this->assertFalse($lastOnline->online[0]->ongoing);
		$this->assertSame([], $offline->online, 'offline since it became main');

		$this->store->published($this->node('history-folded'), true, $this->context->locales(), Actor::system());

		$this->assertNull($this->history('history-folded')->lastOnline(), 'online again');
	}

	public function testARevisionsEntryIsTheWriteThatMadeItAVersion(): void
	{
		$this->create('history-entry', 'Live');
		$this->draft('history-entry', 'Drafted');
		$drafted = $this->draftRevision('history-entry');
		$this->assertNotNull($drafted);

		$this->assertSame(['drafted'], $this->history('history-entry')->entry($drafted)?->actions);

		$this->store->applyDraft($this->node('history-entry'), $this->context->locales(), Actor::system());
		$history = $this->history('history-entry');

		$this->assertSame(['applied'], $history->entry($drafted)?->actions);
		$this->assertSame($history->entries()[0]->id, $history->entry($drafted)?->id);
		$this->create('history-entry-other', 'Other');
		$this->assertNull($history->entry($this->mainRevision('history-entry-other')), 'another node');
	}

	public function testADiscardedDraftsLastStateWasSavedByItsDraft(): void
	{
		$this->create('history-saved', 'Live');
		$this->draft('history-saved', 'Dropped');
		$dropped = $this->draftRevision('history-saved');
		$this->assertNotNull($dropped);
		$this->store->discard($this->node('history-saved'), Actor::system());
		$history = $this->history('history-saved');

		$this->assertSame(['discarded'], $history->entry($dropped)?->actions);
		$this->assertSame(['drafted'], $history->saved($dropped)?->actions);
		$this->create('history-saved-other', 'Other');
		$this->assertNull($history->saved($this->mainRevision('history-saved-other')), 'another node');
	}

	public function testOnlineTimesFollowThePublishedVersions(): void
	{
		$this->create('history-online', 'One', published: false);
		$this->store->published($this->node('history-online'), true, $this->context->locales(), Actor::system());
		$this->draft('history-online', 'Two');
		$this->store->applyDraft($this->node('history-online'), $this->context->locales(), Actor::system());
		$this->store->published($this->node('history-online'), false, $this->context->locales(), Actor::system());
		$this->store->published($this->node('history-online'), true, $this->context->locales(), Actor::system());

		$history = $this->history('history-online');
		[$republished, $unpublished, $applied, , $published, $created] = $history->entries();

		$this->assertEquals([[$published->at, $applied->at, false]], $this->periods($created));
		$this->assertEquals(
			[[$applied->at, $unpublished->at, false], [$republished->at, null, true]],
			$this->periods($applied),
		);
		$this->assertTrue($history->complete());
		$this->assertNull($history->lastOnline());
	}

	public function testARevertNamesItsCause(): void
	{
		$this->create('history-revert', 'First');
		$first = $this->mainRevision('history-revert');
		$this->draft('history-revert', 'Second');
		$this->store->applyDraft($this->node('history-revert'), $this->context->locales(), Actor::system());
		$this->store->revert($this->node('history-revert'), $first, $this->context->locales(), Actor::system());

		$reverted = $this->history('history-revert')->entries()[0];

		$this->assertSame(['drafted'], $reverted->actions);
		$this->assertEquals(['source' => 'revert', 'of' => $first], $reverted->cause);
		$this->assertSame(['title'], $reverted->changed);
	}

	public function testAWritersCauseIsKept(): void
	{
		$this->create('history-planned', 'Live', published: false);
		$writer = new Writer($this->context, $this->cms, $this->services->types);
		$writer->publish('history-planned', Actor::system(), ['source' => 'schedule', 'planned' => '2026-12-01']);

		$this->assertSame(
			['source' => 'schedule', 'planned' => '2026-12-01'],
			$this->history('history-planned')->entries()[0]->cause,
		);
	}

	public function testRevisionsWithoutEventsAreVersionsOfTheirOwn(): void
	{
		$editor = $this->createTestUser(['uid' => 'history-converted', 'data' => ['name' => 'Cleo']]);
		$node = $this->createTestNode([
			'uid' => 'history-old',
			'type' => $this->articleType,
			'published' => false,
			'content' => $this->content('Old'),
		]);
		$first = $this->mainRevision('history-old');
		$middle = $this->unrecordedRevision($node, $first, $editor, $this->content('Older', 'Body'));
		$last = $this->unrecordedRevision($node, $middle, $editor, $this->content('Newest', 'Body'), main: true);

		$history = $this->history('history-old');
		[$newest, $between, $created] = $history->entries();

		$this->assertSame([], $newest->actions);
		$this->assertSame('r' . $last, $newest->id);
		$this->assertSame('Cleo', $newest->actor);
		$this->assertSame(Entry::VERSION, $newest->kind);
		$this->assertSame($middle, $newest->previous);
		$this->assertSame(['title'], $newest->changed);
		$this->assertSame(['title', 'content'], $between->changed);
		$this->assertSame(['created'], $created->actions);
		$this->assertSame(
			[$middle, $first],
			array_map(static fn(Entry $entry): ?int => $entry->revision, $history->versions()),
		);
		$this->assertSame(
			[$middle],
			array_map(static fn(Entry $entry): ?int => $entry->revision, $history->versions(limit: 1)),
		);

		$this->store->save(
			$this->node('history-old'),
			$this->payload('history-old', 'Saved', ['content' => 'Body'], published: false),
			$this->context->locales(),
			Actor::system(),
		);
		$saved = $this->history('history-old')->entries()[0];

		$this->assertSame($last, $saved->previous);
		$this->assertSame(['title'], $saved->changed, 'settings unknown to the old history count as unchanged');
	}

	public function testAnUnrecordedWorkingCopyIsADraft(): void
	{
		$node = $this->createTestNode([
			'uid' => 'history-old-draft',
			'type' => $this->articleType,
			'content' => $this->content('Live'),
		]);
		$this->createTestDraft($node, $this->content('Drafted'));

		$history = $this->history('history-old-draft');
		$draft = $history->entries()[0];

		$this->assertSame($this->draftRevision('history-old-draft'), $draft->revision);
		$this->assertSame(Entry::DRAFT, $draft->kind);
		$this->assertSame($this->mainRevision('history-old-draft'), $draft->previous);
		$this->assertSame(['title'], $draft->changed);
		$this->assertSame([], $history->versions());
	}

	public function testEntriesComeInPages(): void
	{
		$this->create('history-paged', 'One', published: false);

		foreach (['Two', 'Three', 'Four'] as $title) {
			$this->save('history-paged', $title, published: false);
		}

		$history = $this->history('history-paged');
		$all = $history->entries();
		$page = $history->entries(limit: 2);
		$rest = $history->entries(limit: 2, before: $page[1]->id);

		$this->assertCount(4, $all);
		$this->assertSame(
			array_map(static fn(Entry $entry): string => $entry->id, $all),
			array_map(static fn(Entry $entry): string => $entry->id, [...$page, ...$rest]),
		);
		$this->assertSame([], $history->entries(before: $all[3]->id));
		$this->assertSame([], $history->entries(before: 'e0'));
	}

	public function testEntriesListWithoutWhatTheyChanged(): void
	{
		$this->create('history-light', 'One', published: false);
		$this->save('history-light', 'Two', published: false);

		$history = $this->history('history-light');
		$light = $history->entries(changed: false);

		$this->assertSame(
			array_map(static fn(Entry $entry): string => $entry->id, $history->entries()),
			array_map(static fn(Entry $entry): string => $entry->id, $light),
		);
		$this->assertNull($light[0]->changed);
		$this->assertSame(['title'], $history->entries()[0]->changed);
	}

	public function testAHistoryThatBeganLaterIsIncomplete(): void
	{
		$this->createTestNode(['uid' => 'history-online-before', 'type' => $this->articleType, 'published' => true]);
		$history = $this->history('history-online-before');
		$created = $history->entries()[0];

		$this->assertFalse($history->complete(), 'online without a recorded publish');
		$this->assertEquals([[null, null, true]], $this->periods($created));

		$this->store->published(
			$this->node('history-online-before'),
			false,
			$this->context->locales(),
			Actor::system(),
		);
		$history = $this->history('history-online-before');
		[$offline, $created] = $history->entries();

		$this->assertFalse($history->complete(), 'taken offline while the events say offline');
		$this->assertEquals([[null, $offline->at, false]], $this->periods($created));
		$this->assertSame($created->id, $history->lastOnline()?->id);

		$this->createTestNode(['uid' => 'history-offline-before', 'type' => $this->articleType, 'published' => false]);

		$this->assertTrue($this->history('history-offline-before')->complete());

		$this->db()->execute(
			'UPDATE cms.publications p SET hidden = true FROM cms.nodes n WHERE n.node = p.node AND n.uid = :uid',
			['uid' => 'history-offline-before'],
		)->run();

		$this->assertFalse($this->history('history-offline-before')->complete(), 'hidden unrecorded');
		$this->assertNull($this->history('history-offline-before')->lastOnline(), 'the log does not know');
	}

	public function testChangesListEachDifferingField(): void
	{
		$this->create('history-changes', 'Title', ['content' => 'Body'], published: false);
		$first = $this->mainRevision('history-changes');
		$this->save('history-changes', 'Other', published: false, handle: 'changes');
		$second = $this->mainRevision('history-changes');
		$history = $this->history('history-changes');

		$this->assertEquals(
			[
				'title' => new Change('title', Change::CHANGED),
				'content' => new Change('content', Change::REMOVED),
				History::HANDLE => new Change(History::HANDLE, Change::ADDED),
			],
			$history->changes($first, $second, detail: false),
		);
		$this->assertSame(
			['content', History::HANDLE],
			array_keys(array_filter(
				$history->changes($second, $first),
				static fn(Change $change): bool => $change->kind !== Change::CHANGED,
			)),
		);
		$this->assertSame([], $history->changes($first, $first));

		$this->create('history-other', 'Other', published: false);

		$this->expectException(HttpBadRequest::class);
		$history->changes($first, $this->mainRevision('history-other'));
	}

	public function testChangesTellHowEachFieldDiffers(): void
	{
		$this->create('history-detail', 'The first title', ['content' => 'Body'], published: false);
		$first = $this->mainRevision('history-detail');
		$this->save('history-detail', 'The second title', published: false, handle: 'detail');
		$changes = $this->history('history-detail')->changes($first, $this->mainRevision('history-detail'));

		$this->assertEquals(
			new Words('The first title', 'The second title', [
				new Segment(Segment::EQUAL, 'The '),
				new Segment(Segment::REMOVED, 'first'),
				new Segment(Segment::ADDED, 'second'),
				new Segment(Segment::EQUAL, ' title'),
			]),
			$changes['title']->locales['en'],
		);
		$this->assertEquals(
			['en' => new Words('Body', null, [new Segment(Segment::REMOVED, 'Body')])],
			$changes['content']->locales,
		);
		$this->assertEquals(['zxx' => new Values(null, 'detail')], $changes[History::HANDLE]->locales);

		$snapshot = $this->history('history-detail')->snapshot($first);
		$this->assertNotNull($snapshot);
		$this->assertEquals(
			$changes,
			$this->cms->node->diff(
				['content' => $snapshot->content, 'settings' => $snapshot->settings],
				[
					'content' => $this->content('The second title'),
					'settings' => ['handle' => 'detail', 'paths' => []],
				],
			),
			'two states compare as two revisions do',
		);
	}

	public function testChangesCompareRichTextItemsAndRowsOfRevisions(): void
	{
		$editor = $this->createTestUser(['uid' => 'history-detailer']);
		$node = $this->createTestNode([
			'uid' => 'history-rich',
			'type' => $this->articleType,
			'content' => $this->content('Rich'),
		]);
		$state = static fn(string $text, array $images, string $row): array => [
			'body' => [
				'type' => Field\RichText::class,
				'format' => 'cosray-richtext',
				'version' => 1,
				'value' => [
					'en' => [
						'type' => 'doc',
						'content' => [
							['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Kept']]],
							['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]],
						],
					],
				],
			],
			'gallery' => ['type' => Field\Image::class, 'value' => ['zxx' => $images]],
			'blocks' => [
				'type' => Field\Blocks::class,
				'value' => [
					'en' => [[
						'uid' => 'row1',
						'type' => TestDraftPage::class,
						'layout' => ['colspan' => 12, 'rowspan' => 1],
						'fields' => ['title' => ['type' => Text::class, 'value' => ['en' => $row]]],
					]],
				],
			],
		];
		$from = $this->unrecordedRevision(
			$node,
			$this->mainRevision('history-rich'),
			$editor,
			$state('Old words', [['uid' => 'a'], ['uid' => 'b']], 'Row'),
		);
		$to = $this->unrecordedRevision(
			$node,
			$from,
			$editor,
			$state('New words', [['uid' => 'b'], ['uid' => 'c']], 'Row title'),
		);

		$changes = $this->history('history-rich')->changes($from, $to);
		$document = $changes['body']->locales['en'];
		$items = $changes['gallery']->locales['zxx'];
		$rows = $changes['blocks']->locales['en'];

		$this->assertInstanceOf(Document::class, $document);
		$this->assertSame(
			[Part::UNCHANGED, Part::CHANGED],
			array_map(static fn(Part $part): string => $part->kind, $document->parts),
		);
		$this->assertInstanceOf(Items::class, $items);
		$this->assertSame(
			[['a', Item::REMOVED], ['b', Item::UNCHANGED], ['c', Item::ADDED]],
			array_map(static fn(Item $item): array => [$item->uid, $item->kind], $items->items),
		);
		$this->assertInstanceOf(Rows::class, $rows);
		$this->assertSame(Row::CHANGED, $rows->rows[0]->kind);
		$this->assertSame(['title'], array_keys($rows->rows[0]->fields));
	}

	public function testChangedPathsAreMarked(): void
	{
		$this->store->create(
			$this->cms->nodeFactory()->blueprint(TestDraftPage::class, $this->context, $this->cms),
			$this->payload('history-paths', 'Page', published: false),
			$this->context->locales(),
			Actor::system(),
		);
		$this->store->save(
			$this->node('history-paths'),
			['paths' => ['en' => '/moved-here']] + $this->payload('history-paths', 'Page', published: false),
			$this->context->locales(),
			Actor::system(),
		);

		$this->assertSame([History::PATHS], $this->history('history-paths')->entries()[0]->changed);
	}

	public function testASnapshotHoldsWhatARevisionOfTheNodeHolds(): void
	{
		$this->create('history-snapshot', 'Kept', published: false, handle: 'kept');
		$kept = $this->mainRevision('history-snapshot');
		$this->save('history-snapshot', 'Later', published: false);
		$history = $this->history('history-snapshot');
		$snapshot = $history->snapshot($kept);

		$this->assertNotNull($snapshot);
		$this->assertSame($kept, $snapshot->revision);
		$this->assertSame('Kept', $snapshot->content['title']['value']['en']);
		$this->assertSame('kept', $snapshot->settings['handle'] ?? null);

		$this->create('history-foreign', 'Foreign', published: false);

		$this->assertNull($history->snapshot($this->mainRevision('history-foreign')));
	}

	public function testARevisionReadsAsTheNodeItWas(): void
	{
		$this->create('history-read', 'Earlier', published: false, handle: 'earlier');
		$earlier = $this->mainRevision('history-read');
		$this->save('history-read', 'Now', published: false, handle: 'now');

		$node = $this->cms->node->revision($earlier);

		$this->assertNotNull($node);
		$this->assertSame('history-read', $node->meta->uid);
		$this->assertSame('Earlier', $node->title());
		$this->assertSame('Earlier', $node->label());
		$this->assertSame('earlier', $node->meta->get('handle'));
		$this->assertSame($earlier, $node->meta->get('revision'));
		$this->assertSame('Now', $this->cms->node->byUid('history-read', published: null)?->title());
		$this->assertNull($this->cms->node->revision(0));
	}

	public function testANodeInTheTrashOrUnknownHasNoHistory(): void
	{
		$this->create('history-trashed', 'Gone', published: false);
		$revision = $this->mainRevision('history-trashed');
		$this->store->delete($this->node('history-trashed'), Actor::system());

		$this->assertNull($this->cms->node->history('history-trashed'));
		$this->assertNull($this->cms->node->history('history-unknown'));
		$this->assertNull($this->cms->node->revision($revision));
	}

	/** @return list<array{?\DateTimeImmutable, ?\DateTimeImmutable, bool}> */
	private function periods(Entry $entry): array
	{
		return array_map(
			static fn(History\Period $period): array => [$period->from, $period->until, $period->ongoing],
			$entry->online,
		);
	}

	private function history(string $uid): History
	{
		$history = $this->cms->node->history($uid);
		$this->assertNotNull($history);

		return $history;
	}

	/** @param array<string, string> $fields */
	private function create(
		string $uid,
		string $title,
		array $fields = [],
		bool $published = true,
		?Actor $actor = null,
		?string $handle = null,
	): void {
		$this->store->create(
			$this->cms->nodeFactory()->blueprint(TestArticle::class, $this->context, $this->cms),
			$this->payload($uid, $title, $fields, $published, $handle),
			$this->context->locales(),
			$actor ?? Actor::system(),
		);
	}

	/** @param array<string, string> $fields */
	private function save(
		string $uid,
		string $title,
		array $fields = [],
		bool $published = true,
		?string $handle = null,
	): void {
		$this->store->save(
			$this->node($uid),
			$this->payload($uid, $title, $fields, $published, $handle),
			$this->context->locales(),
			Actor::system(),
		);
	}

	/** @param array<string, string> $fields */
	private function draft(string $uid, string $title, array $fields = []): void
	{
		$this->store->draft(
			$this->node($uid),
			$this->payload($uid, $title, $fields),
			$this->context->locales(),
			Actor::system(),
		);
	}

	/**
	 * @param array<string, string> $fields
	 * @return array<string, mixed>
	 */
	private function payload(
		string $uid,
		string $title,
		array $fields = [],
		bool $published = true,
		?string $handle = null,
	): array {
		return [
			'uid' => $uid,
			'handle' => $handle,
			'published' => $published,
			'hidden' => false,
			'locked' => false,
			'content' => $this->content($title, $fields['content'] ?? null),
		];
	}

	/** @return array<string, mixed> */
	private function content(string $title, ?string $body = null): array
	{
		return [
			'title' => ['type' => Text::class, 'value' => ['en' => $title]],
			...($body === null ? [] : ['content' => ['type' => Textarea::class, 'value' => ['en' => $body]]]),
		];
	}

	/**
	 * A revision as the history before events kept it, without handle and
	 * paths, made the node's main version if asked.
	 *
	 * @param array<string, mixed> $content
	 */
	private function unrecordedRevision(int $node, int $base, int $editor, array $content, bool $main = false): int
	{
		$revision = (int) $this->db()->execute(
			'INSERT INTO cms.revisions (node, base, editor, content) VALUES (:node, :base, :editor, :content::jsonb)
				RETURNING revision',
			['node' => $node, 'base' => $base, 'editor' => $editor, 'content' => json_encode($content)],
		)->one()['revision'];

		if ($main) {
			$this->db()->execute(
				'UPDATE cms.nodes n SET revision = r.revision, content = r.content
					FROM cms.revisions r WHERE r.revision = :revision AND n.node = r.node',
				['revision' => $revision],
			)->run();
		}

		return $revision;
	}

	private function node(string $uid): object
	{
		$node = $this->cms->node->byUid($uid, published: null);
		$this->assertNotNull($node);

		return Wrapper::unwrap($node);
	}

	private function mainRevision(string $uid): int
	{
		return (int) $this->db()->execute('SELECT revision FROM cms.nodes WHERE uid = :uid', [
			'uid' => $uid,
		])->one()['revision'];
	}

	private function draftRevision(string $uid): ?int
	{
		$row = $this->db()->execute(
			'SELECT d.revision FROM cms.drafts d JOIN cms.nodes n ON n.node = d.node WHERE n.uid = :uid',
			['uid' => $uid],
		)->first();

		return $row ? (int) $row['revision'] : null;
	}
}
