<?php

declare(strict_types=1);

namespace Cosray\Tests\Integration;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Core\Exception\HttpConflict;
use Celema\Quma\Environment;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Reference;
use Cosray\Field\Services;
use Cosray\Field\Text;
use Cosray\Node\PathManager;
use Cosray\Node\ReservedPaths;
use Cosray\Node\Store;
use Cosray\Node\Types;
use Cosray\References\Rebuild;
use Cosray\References\Usage;
use Cosray\Tests\IntegrationTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class NodeDraftsTest extends IntegrationTestCase
{
	private Context $context;
	private Cms $cms;
	private Store $store;
	private Types $types;
	private int $typeId;

	protected function setUp(): void
	{
		parent::setUp();
		$this->context = $this->createContext();
		$services = Services::withDefaults();
		$this->cms = new Cms($this->context, $services);
		$this->types = $services->types;
		$this->store = new Store(
			$this->context->db,
			new PathManager(ReservedPaths::fromConfig($this->context->config)),
			$services->types,
			$this->cms->nodeFactory()->uid(),
			factory: $this->cms->nodeFactory(),
			cms: $this->cms,
			context: $this->context,
		);
		$this->typeId = $this->createTestType('test-draft-page');
	}

	public function testDraftSaveLeavesTheLiveRowAloneAndUpdatesInPlace(): void
	{
		$this->createPage('drafts-page', 'Live');

		$this->store->draft(
			$this->node('drafts-page'),
			$this->payload('drafts-page', 'First'),
			$this->locales(),
			Actor::system(),
		);
		$this->store->draft(
			$this->node('drafts-page'),
			$this->payload('drafts-page', 'Second'),
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame('Live', $this->liveTitle('drafts-page'));
		$this->assertSame('Second', $this->draftTitle('drafts-page'));
		$this->assertSame(1, $this->rows('drafts', 'drafts-page'));
		$this->assertSame(['created', 'drafted', 'drafted'], array_column($this->events('drafts-page'), 'action'));
		$this->assertSame(3, $this->rows('revisions', 'drafts-page'));
	}

	public function testDraftCarriesHandleAndPathsUntilPublished(): void
	{
		$this->createPage('drafts-settings', 'Live');
		$payload = $this->payload('drafts-settings', 'Changed')
		+ [
			'handle' => 'drafted-handle',
			'paths' => ['en' => '/drafted-path'],
		];

		$this->store->draft($this->node('drafts-settings'), $payload, $this->locales(), Actor::system());

		$settings = json_decode((string) $this->draft('drafts-settings')['settings'], true);
		$this->assertSame('drafted-handle', $settings['handle']);
		$this->assertSame(['en' => '/drafted-path'], $settings['paths']);
		$this->assertNull($this->handle('drafts-settings'));
		$this->assertNull($this->activePath('drafts-settings'));

		$this->store->applyDraft($this->node('drafts-settings'), $this->locales(), Actor::system());

		$this->assertSame('drafted-handle', $this->handle('drafts-settings'));
		$this->assertSame('/drafted-path', $this->activePath('drafts-settings'));
	}

	public function testAWorkingCopyMatchingTheLiveNodeIsDropped(): void
	{
		$this->createPage('drafts-match', 'Live');
		$live = $this->payload('drafts-match', 'Live') + ['handle' => 'live-handle', 'paths' => ['en' => '/live-path']];
		$this->store->apply($this->node('drafts-match'), $live, $this->locales(), Actor::system());

		$this->store->draft(
			$this->node('drafts-match'),
			['paths' => ['en' => '/live-path', 'de' => ' ']] + $live,
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame(0, $this->rows('drafts', 'drafts-match'));

		$this->store->draft(
			$this->node('drafts-match'),
			['paths' => ['en' => '/moved']] + $live,
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame(1, $this->rows('drafts', 'drafts-match'));

		$this->store->draft($this->node('drafts-match'), $live, $this->locales(), Actor::system());

		$this->assertSame(0, $this->rows('drafts', 'drafts-match'));
		$this->assertSame('discarded', array_last($this->events('drafts-match'))['action']);
		$this->assertSame('/live-path', $this->activePath('drafts-match'));
		$this->assertSame('live-handle', $this->handle('drafts-match'));
	}

	public function testEmptySlotsTheLiveNodeLacksMakeNoWorkingCopy(): void
	{
		$this->createPage('drafts-padded', 'Live');
		$payload = $this->payload('drafts-padded', 'Live');
		$payload['content']['title']['value']['de'] = '';

		$this->store->draft($this->node('drafts-padded'), $payload, $this->locales(), Actor::system());

		$this->assertSame(0, $this->rows('drafts', 'drafts-padded'));

		$payload['content']['title']['value']['en'] = '';
		$this->store->draft($this->node('drafts-padded'), $payload, $this->locales(), Actor::system());

		$this->assertSame('', $this->draftTitle('drafts-padded'));
	}

	public function testAStoredNumberTheFormSendsBackAsTextIsNoChange(): void
	{
		$this->createTestNode([
			'uid' => 'drafts-number',
			'type' => $this->typeId,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => 1041]]],
		]);

		$this->store->draft(
			$this->node('drafts-number'),
			$this->payload('drafts-number', '1041'),
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame(0, $this->rows('drafts', 'drafts-number'));
	}

	public function testDraftReferencesAreIndexedAndReplacedOnPublish(): void
	{
		$this->createTestNode(['uid' => 'drafts-target', 'type' => $this->typeId]);
		$this->createPage('drafts-referrer', 'Live');
		$payload = $this->payload('drafts-referrer', 'Links', related: ['drafts-target']);

		$this->store->draft($this->node('drafts-referrer'), $payload, $this->locales(), Actor::system());

		$this->assertSame(['draft'], $this->referenceOwners('drafts-target'));
		$usage = new Usage($this->db())->forNode('drafts-target');
		$this->assertCount(1, $usage);
		$this->assertSame('draft', $usage[0]['ownerType']);
		$this->assertSame('test-draft-page', $usage[0]['nodeType']);
		$this->assertTrue($usage[0]['published']);

		$this->store->apply($this->node('drafts-referrer'), $payload, $this->locales(), Actor::system());

		$this->assertSame(['node'], $this->referenceOwners('drafts-target'));
		$this->assertSame('Links', $this->liveTitle('drafts-referrer'));
		$this->assertSame(0, $this->rows('drafts', 'drafts-referrer'));
	}

	public function testTheHistoryOutlivesTheWorkingCopyAndNamesEachEditor(): void
	{
		$writer = $this->createTestUser(['uid' => 'drafts-writer']);
		$photographer = $this->createTestUser(['uid' => 'drafts-photographer']);
		$this->createPage('drafts-timeline', 'Live');

		$this->store->draft(
			$this->node('drafts-timeline'),
			$this->payload('drafts-timeline', 'Text written'),
			$this->locales(),
			new Actor($writer),
		);
		$this->store->draft(
			$this->node('drafts-timeline'),
			$this->payload('drafts-timeline', 'Pictures added') + ['handle' => 'timeline'],
			$this->locales(),
			new Actor($photographer),
		);
		$this->store->applyDraft($this->node('drafts-timeline'), $this->locales(), Actor::system());

		$revisions = $this->db()->execute(
			'SELECT r.revision, r.base, r.editor, r.content, r.settings FROM cms.revisions r
				JOIN cms.nodes n ON n.node = r.node WHERE n.uid = :uid ORDER BY r.revision',
			['uid' => 'drafts-timeline'],
		)->all();
		$events = $this->events('drafts-timeline');

		$this->assertCount(4, $revisions);
		$this->assertSame(
			[1, $writer, $photographer, 1],
			array_map(static fn(array $row): int => (int) $row['editor'], $revisions),
		);
		$this->assertSame(
			[null, $revisions[0]['revision'], $revisions[1]['revision'], $revisions[2]['revision']],
			array_column($revisions, 'base'),
		);
		$this->assertSame(
			'Pictures added',
			json_decode((string) $revisions[2]['content'], true)['title']['value']['en'],
		);
		$this->assertSame('timeline', json_decode((string) $revisions[2]['settings'], true)['handle']);
		$this->assertSame(['created', 'drafted', 'drafted', 'applied'], array_column($events, 'action'));
		$this->assertSame(array_column($revisions, 'revision'), array_column($events, 'revision'));
		$this->assertSame($revisions[3]['revision'], $this->row('nodes', 'drafts-timeline')['revision']);
		$this->assertSame('Pictures added', $this->liveTitle('drafts-timeline'));
	}

	public function testDiscardRecordsTheLastStateOfTheWorkingCopy(): void
	{
		$this->createPage('drafts-discard-history', 'Live');
		$this->store->draft(
			$this->node('drafts-discard-history'),
			$this->payload('drafts-discard-history', 'Thrown away'),
			$this->locales(),
			Actor::system(),
		);

		$this->store->discard($this->node('drafts-discard-history'), Actor::system());

		$discarded = array_last($this->events('drafts-discard-history'));

		$this->assertSame(0, $this->rows('drafts', 'drafts-discard-history'));
		$this->assertSame('discarded', $discarded['action']);
		$this->assertSame(
			'Thrown away',
			json_decode(
				(string) $this->db()->execute('SELECT content FROM cms.revisions WHERE revision = :revision', [
					'revision' => $discarded['revision'],
				])->one()['content'],
				true,
			)['title']['value']['en'],
		);
	}

	public function testDiscardDropsTheWorkingCopyAndItsReferences(): void
	{
		$this->createTestNode(['uid' => 'drafts-discard-target', 'type' => $this->typeId]);
		$this->createPage('drafts-discard', 'Live');
		$payload = $this->payload('drafts-discard', 'Gone', related: ['drafts-discard-target']);
		$this->store->draft($this->node('drafts-discard'), $payload, $this->locales(), Actor::system());

		$this->store->discard($this->node('drafts-discard'), Actor::system());

		$this->assertSame(0, $this->rows('drafts', 'drafts-discard'));
		$this->assertSame([], $this->referenceOwners('drafts-discard-target'));
		$this->assertSame('Live', $this->liveTitle('drafts-discard'));
	}

	public function testHidingAppliesAtOnceAndLeavesTheWorkingCopy(): void
	{
		$this->createPage('drafts-hidden', 'Live');
		$this->store->draft(
			$this->node('drafts-hidden'),
			$this->payload('drafts-hidden', 'Changed'),
			$this->locales(),
			Actor::system(),
		);

		$this->store->hide($this->node('drafts-hidden'), true, Actor::system());

		$this->assertTrue((bool) $this->row('publications', 'drafts-hidden')['hidden']);
		$this->assertSame('Live', $this->liveTitle('drafts-hidden'));
		$this->assertSame('Changed', $this->draftTitle('drafts-hidden'));
	}

	public function testGoingOfflineMakesTheWorkingCopyMain(): void
	{
		$this->createPage('drafts-withdrawn', 'Main');
		$this->store->draft(
			$this->node('drafts-withdrawn'),
			$this->payload('drafts-withdrawn', 'Pending'),
			$this->locales(),
			Actor::system(),
		);

		$this->store->published($this->node('drafts-withdrawn'), false, $this->locales(), Actor::system());

		$this->assertFalse((bool) $this->row('publications', 'drafts-withdrawn')['published']);
		$this->assertSame('Pending', $this->liveTitle('drafts-withdrawn'));
		$this->assertFalse($this->hasDraft('drafts-withdrawn'));
	}

	public function testALockedNodeWithAWorkingCopyStaysOnline(): void
	{
		$this->createPage('drafts-locked-online', 'Main');
		$this->store->draft(
			$this->node('drafts-locked-online'),
			$this->payload('drafts-locked-online', 'Pending'),
			$this->locales(),
			Actor::system(),
		);
		$this->db()->execute('UPDATE cms.nodes SET locked = true WHERE uid = :uid', [
			'uid' => 'drafts-locked-online',
		])->run();

		$refused = false;

		try {
			$this->store->published($this->node('drafts-locked-online'), false, $this->locales(), Actor::system());
		} catch (HttpBadRequest) {
			$refused = true;
		}

		$this->assertTrue($refused);

		$this->assertTrue((bool) $this->row('publications', 'drafts-locked-online')['published']);
		$this->assertSame('Pending', $this->draftTitle('drafts-locked-online'));
	}

	public function testAnUnpublishedNodeHoldsNoWorkingCopy(): void
	{
		$this->createPage('drafts-unpublished', 'Created', published: false);

		$this->assertFalse($this->store->holdsDrafts($this->node('drafts-unpublished')));

		$this->store->amend(
			$this->node('drafts-unpublished'),
			['title' => ['type' => Text::class, 'value' => ['en' => 'Written']]],
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame('Written', $this->liveTitle('drafts-unpublished'));
		$this->assertFalse($this->hasDraft('drafts-unpublished'));
		$this->expectException(RuntimeException::class);
		$this->store->draft(
			$this->node('drafts-unpublished'),
			$this->payload('drafts-unpublished', 'Drafted'),
			$this->locales(),
			Actor::system(),
		);
	}

	public function testAWorkingCopyLeftOnAnUnpublishedNodeIsAppliedAndPublishedOnlyWhenAsked(): void
	{
		$this->createPage('drafts-applied', 'Created');
		$this->store->draft(
			$this->node('drafts-applied'),
			$this->payload('drafts-applied', 'First'),
			$this->locales(),
			Actor::system(),
		);
		// As nodes kept working copies while unpublished before.
		$this->unpublishInPlace('drafts-applied');

		$this->assertTrue($this->store->applyDraft($this->node('drafts-applied'), $this->locales(), Actor::system()));

		$this->assertSame('First', $this->liveTitle('drafts-applied'));
		$this->assertFalse($this->hasDraft('drafts-applied'));
		$this->assertFalse((bool) $this->row('publications', 'drafts-applied')['published']);

		$this->store->published($this->node('drafts-applied'), true, $this->locales(), Actor::system());
		$this->store->draft(
			$this->node('drafts-applied'),
			$this->payload('drafts-applied', 'Second'),
			$this->locales(),
			Actor::system(),
		);
		$this->unpublishInPlace('drafts-applied');
		$this->store->applyDraft($this->node('drafts-applied'), $this->locales(), Actor::system(), publish: true);

		$this->assertSame('Second', $this->liveTitle('drafts-applied'));
		$this->assertTrue((bool) $this->row('publications', 'drafts-applied')['published']);
	}

	public function testTheMigrationAppliesTheWorkingCopiesOfUnpublishedNodes(): void
	{
		$this->createPage('drafts-migrated', 'Created');
		$this->store->draft(
			$this->node('drafts-migrated'),
			$this->payload('drafts-migrated', 'Pending'),
			$this->locales(),
			Actor::system(),
		);
		$this->unpublishInPlace('drafts-migrated');
		$this->createPage('drafts-online', 'Online');
		$this->store->draft(
			$this->node('drafts-online'),
			$this->payload('drafts-online', 'Waiting'),
			$this->locales(),
			Actor::system(),
		);
		$class = 'Quma\\Migrations\\M261127_224809_ApplyUnpublishedDrafts\\Migration';

		if (!class_exists($class)) {
			require self::root() . '/db/migrations/update/261127-224809-apply-unpublished-drafts.php';
		}

		new $class($this->context, $this->cms, $this->types)->run(new Environment($this->conn()));

		$this->assertSame('Pending', $this->liveTitle('drafts-migrated'));
		$this->assertFalse($this->hasDraft('drafts-migrated'));
		$this->assertFalse((bool) $this->row('publications', 'drafts-migrated')['published']);
		$this->assertSame('Online', $this->liveTitle('drafts-online'));
		$this->assertSame('Waiting', $this->draftTitle('drafts-online'));
	}

	public function testSavingAPublishedNodeOfflineIsRefusedWhileItHoldsAWorkingCopy(): void
	{
		$this->createPage('drafts-guarded', 'Main');
		$this->store->draft(
			$this->node('drafts-guarded'),
			$this->payload('drafts-guarded', 'Pending'),
			$this->locales(),
			Actor::system(),
		);
		$payload = $this->payload('drafts-guarded', 'Main');
		$payload['published'] = false;

		$refused = false;

		try {
			$this->store->save($this->node('drafts-guarded'), $payload, $this->locales(), Actor::system());
		} catch (HttpConflict) {
			$refused = true;
		}

		$this->assertTrue($refused);

		$this->assertTrue((bool) $this->row('publications', 'drafts-guarded')['published']);
		$this->assertSame('Pending', $this->draftTitle('drafts-guarded'));
	}

	public function testApplyDraftReportsWhetherThereWasOne(): void
	{
		$this->createPage('drafts-release', 'Live');

		$this->assertFalse($this->store->applyDraft(
			$this->node('drafts-release'),
			$this->locales(),
			Actor::system(),
		));

		$this->store->draft(
			$this->node('drafts-release'),
			$this->payload('drafts-release', 'Released'),
			$this->locales(),
			Actor::system(),
		);

		$this->assertTrue($this->store->applyDraft($this->node('drafts-release'), $this->locales(), Actor::system()));
		$this->assertSame('Released', $this->liveTitle('drafts-release'));
		$this->assertTrue((bool) $this->row('publications', 'drafts-release')['published']);
	}

	public function testALockedNodeRefusesAWorkingCopy(): void
	{
		$this->createPage('drafts-locked', 'Live');
		$this->db()->execute('UPDATE cms.nodes SET locked = true WHERE uid = :uid', ['uid' => 'drafts-locked'])->run();
		$payload = $this->payload('drafts-locked', 'X');
		$payload['locked'] = true;

		$this->expectException(HttpBadRequest::class);
		$this->store->draft($this->node('drafts-locked'), $payload, $this->locales(), Actor::system());
	}

	public function testRebuildIndexesWorkingCopies(): void
	{
		$this->createTestNode(['uid' => 'drafts-rebuild-target', 'type' => $this->typeId]);
		$this->createPage('drafts-rebuild', 'Live');
		$payload = $this->payload('drafts-rebuild', 'Links', related: ['drafts-rebuild-target']);
		$this->store->draft($this->node('drafts-rebuild'), $payload, $this->locales(), Actor::system());
		$this->db()->execute('DELETE FROM cms.node_references')->run();

		new Rebuild($this->db())->run();

		$this->assertSame(['draft'], $this->referenceOwners('drafts-rebuild-target'));
	}

	public function testASaveThatChangesNothingWritesNothing(): void
	{
		$this->createPage('unchanged-live', 'Live');
		$payload = $this->payload('unchanged-live', 'Saved') + ['paths' => ['en' => '/unchanged-live']];
		$this->store->apply($this->node('unchanged-live'), $payload, $this->locales(), Actor::system());
		$saved = $this->row('nodes', 'unchanged-live');
		$history = $this->rows('events', 'unchanged-live');

		$this->store->apply($this->node('unchanged-live'), $payload, $this->locales(), Actor::system());

		$this->assertSame($saved['changed'], $this->row('nodes', 'unchanged-live')['changed']);
		$this->assertSame($history, $this->rows('events', 'unchanged-live'));
	}

	public function testAWorkingCopySavedAgainUnchangedWritesNoHistory(): void
	{
		$this->createPage('unchanged-draft', 'Live');
		$payload = $this->payload('unchanged-draft', 'Drafted');
		$this->store->draft($this->node('unchanged-draft'), $payload, $this->locales(), Actor::system());
		$revision = $this->draft('unchanged-draft')['revision'];
		$revisions = $this->rows('revisions', 'unchanged-draft');

		$this->store->draft($this->node('unchanged-draft'), $payload, $this->locales(), Actor::system());

		$this->assertSame($revision, $this->draft('unchanged-draft')['revision']);
		$this->assertSame($revisions, $this->rows('revisions', 'unchanged-draft'));
	}

	public function testAChangeOfOnlyTheHandleOrAPathDatesTheNode(): void
	{
		$this->createPage('unchanged-row', 'Live');
		$payload = $this->payload('unchanged-row', 'Saved') + ['paths' => ['en' => '/unchanged-row']];
		$this->store->apply($this->node('unchanged-row'), $payload, $this->locales(), Actor::system());
		$history = $this->rows('events', 'unchanged-row');
		$changed = $this->row('nodes', 'unchanged-row')['changed'];

		$this->store->apply(
			$this->node('unchanged-row'),
			['handle' => 'named-row'] + $payload,
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame('named-row', $this->handle('unchanged-row'));
		$this->assertNotSame($changed, $changed = $this->row('nodes', 'unchanged-row')['changed']);
		$this->assertSame($history + 1, $this->rows('events', 'unchanged-row'));

		$this->store->apply(
			$this->node('unchanged-row'),
			['handle' => 'named-row', 'paths' => ['en' => '/moved-row']] + $payload,
			$this->locales(),
			Actor::system(),
		);

		$this->assertSame('/moved-row', $this->activePath('unchanged-row'));
		$this->assertNotSame($changed, $this->row('nodes', 'unchanged-row')['changed']);
		$this->assertSame($history + 2, $this->rows('events', 'unchanged-row'));
	}

	private function createPage(string $uid, string $title, bool $published = true): void
	{
		$this->createTestNode([
			'uid' => $uid,
			'type' => $this->typeId,
			'published' => $published,
			'content' => ['title' => ['type' => Text::class, 'value' => ['en' => $title]]],
		]);
	}

	/**
	 * @param list<string> $related
	 * @return array<string, mixed>
	 */
	private function payload(string $uid, string $title, array $related = []): array
	{
		return [
			'uid' => $uid,
			'published' => true,
			'hidden' => false,
			'locked' => false,
			'content' => [
				'title' => ['type' => Text::class, 'value' => ['en' => $title]],
				'related' => [
					'type' => Reference::class,
					'value' => ['zxx' => array_map(static fn(string $target): array => ['uid' => $target], $related)],
				],
			],
		];
	}

	private function node(string $uid): object
	{
		$node = $this->cms->node->byUid($uid, published: null);
		$this->assertNotNull($node);

		return \Cosray\Node\Wrapper::unwrap($node);
	}

	private function unpublishInPlace(string $uid): void
	{
		$this->db()->execute(
			'UPDATE cms.publications SET published = false WHERE node = (SELECT node FROM cms.nodes WHERE uid = :uid)',
			['uid' => $uid],
		)->run();
	}

	private function locales(): \Cosray\Locales
	{
		return $this->context->locales();
	}

	/** @return array<string, mixed> */
	private function row(string $table, string $uid): array
	{
		$row = $this->db()->execute(
			"SELECT t.* FROM cms.{$table} t JOIN cms.nodes n ON n.node = t.node WHERE n.uid = :uid",
			['uid' => $uid],
		)->first();
		$this->assertNotNull($row, "No {$table} row for {$uid}");

		return $row;
	}

	/** @return array<string, mixed> */
	private function hasDraft(string $uid): bool
	{
		return (
			$this->db()->execute(
				'SELECT 1 FROM cms.drafts d JOIN cms.nodes n ON n.node = d.node WHERE n.uid = :uid',
				['uid' => $uid],
			)->first() !== null
		);
	}

	private function draft(string $uid): array
	{
		$row = $this->db()->execute(
			'SELECT d.revision, d.base, r.content, r.settings FROM cms.drafts d
				JOIN cms.nodes n ON n.node = d.node JOIN cms.revisions r ON r.revision = d.revision
				WHERE n.uid = :uid',
			['uid' => $uid],
		)->first();
		$this->assertNotNull($row, "No working copy for {$uid}");

		return $row;
	}

	/** @return list<array<string, mixed>> */
	private function events(string $uid): array
	{
		return $this->db()->execute(
			'SELECT e.action, e.revision FROM cms.events e JOIN cms.nodes n ON n.node = e.node
				WHERE n.uid = :uid ORDER BY e.event',
			['uid' => $uid],
		)->all();
	}

	private function rows(string $table, string $uid): int
	{
		return (int) $this->db()->execute(
			"SELECT count(*) AS n FROM cms.{$table} t JOIN cms.nodes n ON n.node = t.node WHERE n.uid = :uid",
			['uid' => $uid],
		)->one()['n'];
	}

	private function liveTitle(string $uid): string
	{
		return json_decode((string) $this->row('nodes', $uid)['content'], true)['title']['value']['en'];
	}

	private function draftTitle(string $uid): string
	{
		return json_decode((string) $this->draft($uid)['content'], true)['title']['value']['en'];
	}

	private function handle(string $uid): ?string
	{
		$row = $this->db()->execute(
			'SELECT h.handle FROM cms.handles h JOIN cms.nodes n ON n.node = h.node WHERE n.uid = :uid',
			['uid' => $uid],
		)->first();

		return $row['handle'] ?? null;
	}

	private function activePath(string $uid): ?string
	{
		$row = $this->db()->execute(
			'SELECT p.path FROM cms.url_paths p JOIN cms.nodes n ON n.node = p.node
				WHERE n.uid = :uid AND p.inactive IS NULL',
			['uid' => $uid],
		)->first();

		return $row['path'] ?? null;
	}

	/** @return list<string> */
	private function referenceOwners(string $target): array
	{
		return array_map(
			static fn(array $row): string => (string) $row['owner_type'],
			$this->db()->execute(
				'SELECT owner_type FROM cms.node_references WHERE target_uid = :uid ORDER BY owner_type',
				['uid' => $target],
			)->all(),
		);
	}
}
