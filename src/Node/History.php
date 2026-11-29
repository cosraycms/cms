<?php

declare(strict_types=1);

namespace Cosray\Node;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Quma\Database;
use Cosray\Node\History\Change;
use Cosray\Node\History\Entry;
use Cosray\Node\History\Period;
use Cosray\Node\History\Snapshot;
use DateTimeImmutable;

/**
 * What a node had and what was done to it, read from its revisions and
 * events: every write as an entry, the versions among them, when each was
 * online as far as the events tell, and what a revision holds. Events
 * begin with a database's history migration, so `complete()` says whether
 * they account for the node's publication. It checks no permissions: each
 * caller checks them for its user.
 *
 * @api
 *
 * @phpstan-type Head array{node: int, revision: ?int, draft: ?int, publication: bool, published: bool, hidden: bool}
 * @phpstan-type Revision array{revision: int, base: ?int, created: string, editor: ?string}
 * @phpstan-type Event array{
 *     event: int,
 *     at: string,
 *     actor: int,
 *     name: ?string,
 *     action: string,
 *     revision: ?int,
 *     data: array<string, mixed>,
 * }
 * @phpstan-type Item array{
 *     id: string,
 *     at: DateTimeImmutable,
 *     actor: ?string,
 *     actions: list<string>,
 *     cause: array<string, mixed>,
 *     move: ?array{from: ?string, to: ?string},
 *     action: ?string,
 *     revision: ?int,
 *     previous: ?int,
 *     makes: bool,
 *     before: ?int,
 * }
 * @phpstan-type State array{content: array<string, mixed>, settings: array{handle?: ?string, paths?: array<string, string>}}
 */
final class History
{
	/** The marker of a changed handle among the changed fields. */
	public const string HANDLE = '@handle';

	/** The marker of changed URL paths among the changed fields. */
	public const string PATHS = '@paths';

	/** Actions that write or drop a revision, the first one naming an entry's revision. */
	private const array CONTENT = ['created', 'saved', 'applied', 'drafted', 'discarded'];

	/** Actions that make a revision the main version. */
	private const array MAIN = ['created', 'saved', 'applied'];

	/** @var list<Item> oldest first */
	private array $items = [];

	/** @var array<int, Revision> */
	private array $revisions = [];

	/** @var array<int, string> */
	private array $kinds = [];

	/** @var array<int, list<Period>> */
	private array $online = [];

	private bool $complete;

	/** @var array<int, State> */
	private array $states = [];

	/**
	 * @param Head $head
	 * @param list<Revision> $revisions oldest first
	 * @param list<Event> $events in the order they were recorded
	 */
	private function __construct(
		private readonly Database $db,
		private readonly array $head,
		array $revisions,
		array $events,
	) {
		foreach ($revisions as $revision) {
			$this->revisions[$revision['revision']] = $revision;
		}

		$writes = self::writes($events);
		$this->complete = $this->accounts($writes);
		$this->kinds = $this->kinds($events);
		$this->walk($this->timeline($writes));
	}

	/** The history of the node with the uid, null for an unknown node or one in the trash. */
	public static function of(Database $db, string $uid): ?self
	{
		$head = $db->nodes->head(['uid' => $uid])->first();

		if (!$head) {
			return null;
		}

		$node = (int) $head['node'];
		$int = static fn(mixed $value): ?int => $value === null ? null : (int) $value;

		return new self(
			$db,
			[
				'node' => $node,
				'revision' => $int($head['revision']),
				'draft' => $int($head['draft']),
				'publication' => (bool) $head['publication'],
				'published' => (bool) $head['published'],
				'hidden' => (bool) $head['hidden'],
			],
			array_map(
				static fn(array $row): array => [
					'revision' => (int) $row['revision'],
					'base' => $int($row['base']),
					'created' => (string) $row['created'],
					'editor' => is_string($row['editor']) ? $row['editor'] : null,
				],
				$db->revisions->log(['node' => $node])->all(),
			),
			array_map(
				static function (array $row) use ($int): array {
					$data = json_decode((string) $row['data'], true);

					return [
						'event' => (int) $row['event'],
						'at' => (string) $row['at'],
						'actor' => (int) $row['actor'],
						'name' => is_string($row['name']) ? $row['name'] : null,
						'action' => (string) $row['action'],
						'revision' => $int($row['revision']),
						'data' => is_array($data) ? $data : [],
					];
				},
				$db->events->log(['node' => $node])->all(),
			),
		);
	}

	/**
	 * Every write, newest first: versions, saved states of working copies
	 * and status changes. `$before` is the id of the entry the page starts
	 * after; an id this history does not hold returns none. Ask for one
	 * more than shown to know whether older ones follow.
	 *
	 * @return list<Entry>
	 */
	public function entries(int $limit = 50, ?string $before = null): array
	{
		$items = array_reverse($this->items);

		if ($before !== null) {
			$index = array_find_key($items, static fn(array $item): bool => $item['id'] === $before);

			if ($index === null) {
				return [];
			}

			$items = array_slice($items, $index + 1);
		}

		return $this->build(array_slice($items, 0, max(0, $limit)));
	}

	/**
	 * The earlier versions, newest first: the main versions before the
	 * current one and the last states of discarded working copies, each
	 * as the entry that made it one. The current main version and working
	 * copy are left out.
	 *
	 * @return list<Entry>
	 */
	public function versions(int $limit = 5): array
	{
		$current = array_filter(
			[$this->head['revision'], $this->head['draft']],
			static fn(?int $id): bool => $id !== null,
		);
		$versions = [];

		foreach (array_reverse($this->items) as $item) {
			if (count($versions) >= $limit) {
				break;
			}

			if (!$item['makes'] || $item['revision'] === null || in_array($item['revision'], $current, true)) {
				continue;
			}

			$versions[$item['revision']] ??= $item;
		}

		return $this->build(array_values($versions));
	}

	/**
	 * The version visitors last saw: the main version just before the
	 * latest write that took the node offline, which may have made its
	 * working copy the main version. Null while the node is online and
	 * where the events do not tell.
	 */
	public function lastOnline(): ?Entry
	{
		if (!$this->head['publication'] || $this->head['published']) {
			return null;
		}

		$revision =
			array_find(
				array_reverse($this->items),
				static fn(array $item): bool => in_array('unpublished', $item['actions'], true),
			)['before'] ?? null;
		$item = $revision === null ? null : $this->making($revision);

		return $item === null ? null : $this->build([$item])[0];
	}

	/**
	 * The entry of a revision: the latest write that made it a version, or
	 * else the latest that wrote it, as a saved state of a working copy.
	 * Null for a revision of another node.
	 */
	public function entry(int $revision): ?Entry
	{
		if (!isset($this->revisions[$revision])) {
			return null;
		}

		$item = $this->making($revision)
			?? array_find(
				array_reverse($this->items),
				static fn(array $item): bool => $item['revision'] === $revision,
			);

		return $item === null ? null : $this->build([$item])[0];
	}

	/**
	 * The latest write that saved a revision, rather than what made it a
	 * version later or dropped it: the last save of a discarded working
	 * copy, say. Null for a revision of another node.
	 */
	public function saved(int $revision): ?Entry
	{
		$item = array_find(
			array_reverse($this->items),
			static fn(array $item): bool => $item['revision'] === $revision && $item['action'] !== 'discarded',
		);

		return $item === null ? null : $this->build([$item])[0];
	}

	/**
	 * Whether the recorded events account for the node's publication: a
	 * node offline when created, or online with `published` in the same
	 * write, whose recorded switches lead to its current state. Events
	 * begin with a database's history migration; before that, an older
	 * node has only its `created`, and its earlier switches are unknown.
	 */
	public function complete(): bool
	{
		return $this->complete;
	}

	/**
	 * The fields that differ between two revisions of this node, keyed by
	 * field, with History::HANDLE and History::PATHS. A revision of
	 * another node is refused.
	 *
	 * @return array<string, Change>
	 */
	public function changes(int $from, int $to): array
	{
		if (!isset($this->revisions[$from], $this->revisions[$to])) {
			throw new HttpBadRequest(payload: ['message' => __('node:unknown-revision')]);
		}

		$this->load([$from, $to]);

		return self::diff($this->states[$from], $this->states[$to]);
	}

	/** What the revision holds, or null for a revision of another node. */
	public function snapshot(int $revision): ?Snapshot
	{
		if (!isset($this->revisions[$revision])) {
			return null;
		}

		$this->load([$revision]);

		return new Snapshot($revision, $this->states[$revision]['content'], $this->states[$revision]['settings']);
	}

	/**
	 * The events of one write share its time and actor.
	 *
	 * @param list<Event> $events
	 * @return list<non-empty-list<Event>>
	 */
	private static function writes(array $events): array
	{
		$writes = [];
		$last = null;

		foreach ($events as $event) {
			if ($last !== null && $last['at'] === $event['at'] && $last['actor'] === $event['actor']) {
				$writes[array_key_last($writes)][] = $event;
			} else {
				$writes[] = [$event];
			}

			$last = $event;
		}

		return $writes;
	}

	/**
	 * Walks the recorded switches from the node's creation: offline unless
	 * published with it, each switch a change, ending in the current state.
	 *
	 * @param list<non-empty-list<Event>> $writes
	 */
	private function accounts(array $writes): bool
	{
		$created = false;
		$state = ['published' => false, 'hidden' => false];
		$switches = [
			'published' => ['published', true],
			'unpublished' => ['published', false],
			'hidden' => ['hidden', true],
			'shown' => ['hidden', false],
		];

		foreach ($writes as $write) {
			$actions = array_column($write, 'action');
			$created = $created || in_array('created', $actions, true);

			if (!$created) {
				continue;
			}

			foreach ($actions as $action) {
				if (!isset($switches[$action])) {
					continue;
				}

				[$flag, $value] = $switches[$action];

				if ($state[$flag] === $value) {
					return false;
				}

				$state[$flag] = $value;
			}
		}

		return (
			$created
				&& $state['published'] === ($this->head['publication'] && $this->head['published'])
				&& $state['hidden'] === ($this->head['publication'] && $this->head['hidden'])
		);
	}

	/**
	 * What each revision is: a version once made main, the last state of a
	 * discarded working copy, or a saved state of one. A revision without
	 * events is a version, as the history before events kept main versions
	 * only, unless it is the current working copy.
	 *
	 * @param list<Event> $events
	 * @return array<int, string>
	 */
	private function kinds(array $events): array
	{
		$actions = [];

		foreach ($events as $event) {
			if ($event['revision'] !== null && in_array($event['action'], self::CONTENT, true)) {
				$actions[$event['revision']][] = $event['action'];
			}
		}

		$kinds = [];

		foreach (array_keys($this->revisions) as $revision) {
			$of = $actions[$revision] ?? [];
			$kinds[$revision] = match (true) {
				array_intersect($of, self::MAIN) !== [] => Entry::VERSION,
				in_array('discarded', $of, true) => Entry::DISCARDED,
				$of !== [] || $revision === $this->head['draft'] => Entry::DRAFT,
				default => Entry::VERSION,
			};
		}

		return $kinds;
	}

	/**
	 * The writes and the revisions no write names, oldest first.
	 *
	 * @param list<non-empty-list<Event>> $writes
	 * @return list<array{at: DateTimeImmutable, events: list<Event>, revision: ?Revision}>
	 */
	private function timeline(array $writes): array
	{
		$named = [];

		foreach ($writes as $write) {
			foreach ($write as $event) {
				if ($event['revision'] !== null && in_array($event['action'], self::CONTENT, true)) {
					$named[$event['revision']] = true;
				}
			}
		}

		$timeline = [];

		foreach ($this->revisions as $id => $revision) {
			if (!isset($named[$id])) {
				$timeline[] = [
					'at' => new DateTimeImmutable($revision['created']),
					'events' => [],
					'revision' => $revision,
				];
			}
		}

		foreach ($writes as $write) {
			$timeline[] = ['at' => new DateTimeImmutable($write[0]['at']), 'events' => $write, 'revision' => null];
		}

		// Stable: equal times keep revisions before writes, each in their order.
		usort($timeline, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);

		return $timeline;
	}

	/**
	 * Follows the main version, the working copy and the publication
	 * through the timeline, and so what each write replaced and when each
	 * version was online.
	 *
	 * @param list<array{at: DateTimeImmutable, events: list<Event>, revision: ?Revision}> $timeline
	 */
	private function walk(array $timeline): void
	{
		$main = null;
		$working = null;
		// Online, offline, or unknown before the events tell.
		$published = null;
		/** @var ?array{revision: int, from: ?DateTimeImmutable} $open */
		$open = null;

		foreach ($timeline as $point) {
			$item = $point['revision'] === null
				? $this->write($point['events'], $point['at'], $main, $working)
				: $this->unrecorded($point['revision'], $main, $working);
			$before = $main;
			[$main, $working] = $this->follow($item, $main, $working);
			$this->items[] = $item;

			$actions = $item['actions'];
			$changed = $main !== $before;
			$at = $item['at'];

			if (in_array('created', $actions, true)) {
				$published = $this->complete ? false : null;
			}

			if (in_array('unpublished', $actions, true)) {
				if ($open !== null) {
					$this->online[$open['revision']][] = new Period($open['from'], $at);
				} elseif ($before !== null) {
					$this->online[$before][] = new Period(null, $at);
				}

				$open = null;
				$published = false;
			} elseif ($changed && $published === true && $open !== null) {
				$this->online[$open['revision']][] = new Period($open['from'], $at);
				$open = null;
			}

			if (in_array('published', $actions, true)) {
				if ($open !== null) {
					// Switched on twice: it went offline in between unrecorded.
					$this->online[$open['revision']][] = new Period($open['from'], null);
				}

				$open = $main === null ? null : ['revision' => $main, 'from' => $at];
				$published = true;
			} elseif ($changed && $published === true && $main !== null) {
				$open = ['revision' => $main, 'from' => $at];
			}
		}

		$online = $this->head['publication'] && $this->head['published'];
		$current = $this->head['revision'];

		if ($open !== null) {
			$ongoing = $online && $open['revision'] === $current;
			$this->online[$open['revision']][] = new Period($open['from'], null, $ongoing);

			if ($ongoing) {
				return;
			}
		}

		if ($online && $current !== null) {
			$this->online[$current][] = new Period(null, null, true);
		}
	}

	/**
	 * @param list<Event> $events
	 * @return Item
	 */
	private function write(array $events, DateTimeImmutable $at, ?int $main, ?int $working): array
	{
		$actions = array_column($events, 'action');
		$content = null;

		foreach (self::CONTENT as $action) {
			$content = array_find($events, static fn(array $event): bool => $event['action'] === $action);

			if ($content !== null) {
				break;
			}
		}

		$action = $content['action'] ?? null;
		$revision = $content['revision'] ?? null;
		$base = $revision === null ? null : $this->revisions[$revision]['base'] ?? null;
		$base = $base !== null && isset($this->revisions[$base]) ? $base : null;
		$cause = [];
		$move = null;

		foreach ($events as $event) {
			if ($event['action'] === 'moved') {
				$move = [
					'from' => is_string($event['data']['from'] ?? null) ? $event['data']['from'] : null,
					'to' => is_string($event['data']['to'] ?? null) ? $event['data']['to'] : null,
				];
			} else {
				$cause = [...$cause, ...$event['data']];
			}
		}

		return [
			'id' => 'e' . $events[0]['event'],
			'at' => $at,
			'actor' => $events[0]['name'],
			'actions' => $actions,
			'cause' => $cause,
			'move' => $move,
			'action' => $action,
			'revision' => $revision,
			'previous' => $revision === null
				? null
				: match ($action) {
					'created' => null,
					'drafted' => $base ?? $working ?? $main,
					'discarded' => $main,
					default => $main ?? $base,
				},
			'makes' =>
				$revision !== null
					&& (
						in_array($action, self::MAIN, true)
						|| $action === 'discarded'
						&& ($this->kinds[$revision] ?? null) === Entry::DISCARDED
					),
			'before' => $main,
		];
	}

	/**
	 * A revision no event names: dated and attributed by itself.
	 *
	 * @param Revision $revision
	 * @return Item
	 */
	private function unrecorded(array $revision, ?int $main, ?int $working): array
	{
		$id = $revision['revision'];
		$base = $revision['base'] !== null && isset($this->revisions[$revision['base']]) ? $revision['base'] : null;
		$draft = $this->kinds[$id] === Entry::DRAFT;

		return [
			'id' => 'r' . $id,
			'at' => new DateTimeImmutable($revision['created']),
			'actor' => $revision['editor'],
			'actions' => [],
			'cause' => [],
			'move' => null,
			'action' => null,
			'revision' => $id,
			'previous' => $base ?? ($draft ? $working ?? $main : $main),
			'makes' => !$draft,
			'before' => $main,
		];
	}

	/**
	 * The main version and the working copy after the item.
	 *
	 * @param Item $item
	 * @return array{?int, ?int}
	 */
	private function follow(array $item, ?int $main, ?int $working): array
	{
		$revision = $item['revision'];

		if ($item['action'] === null) {
			if ($revision === null) {
				return [$main, $working];
			}

			return $this->kinds[$revision] === Entry::DRAFT ? [$main, $revision] : [$revision, $working];
		}

		return match ($item['action']) {
			'drafted' => [$main, $revision],
			'discarded' => [$main, null],
			'saved' => [$revision, in_array('discarded', $item['actions'], true) ? null : $working],
			default => [$revision, null],
		};
	}

	/**
	 * The latest item that made the revision a version.
	 *
	 * @return ?Item
	 */
	private function making(int $revision): ?array
	{
		return array_find(
			array_reverse($this->items),
			static fn(array $item): bool => $item['makes'] && $item['revision'] === $revision,
		);
	}

	/**
	 * @param list<Item> $items
	 * @return list<Entry>
	 */
	private function build(array $items): array
	{
		$this->load(array_merge(...array_map(
			static fn(array $item): array => (
				$item['revision'] === null || $item['previous'] === null
					? []
					: [$item['revision'], $item['previous']]
			),
			$items,
		)));

		return array_map(
			fn(array $item): Entry => new Entry(
				$item['id'],
				$item['at'],
				$item['actor'],
				$item['actions'],
				$item['cause'],
				$item['move'],
				$item['revision'],
				$item['revision'] === null ? null : $this->kinds[$item['revision']] ?? null,
				$item['previous'],
				$item['revision'] === null || $item['previous'] === null
					? null
					: array_keys(self::diff($this->states[$item['previous']], $this->states[$item['revision']])),
				$item['revision'] === null ? [] : $this->online[$item['revision']] ?? [],
			),
			$items,
		);
	}

	/**
	 * Reads the content and settings of the revisions not read yet.
	 *
	 * @param list<int> $revisions
	 */
	private function load(array $revisions): void
	{
		$missing = array_values(array_unique(array_filter(
			$revisions,
			fn(int $revision): bool => !isset($this->states[$revision]),
		)));

		if ($missing === []) {
			return;
		}

		$rows = $this->db->revisions->states(['node' => $this->head['node'], 'revisions' => $missing])->all();

		foreach ($rows as $row) {
			$content = json_decode((string) $row['content'], true);
			$settings = json_decode((string) $row['settings'], true);
			$this->states[(int) $row['revision']] = [
				'content' => is_array($content) ? $content : [],
				'settings' => is_array($settings) ? $settings : [],
			];
		}
	}

	/**
	 * @param State $from
	 * @param State $to
	 * @return array<string, Change>
	 */
	private static function diff(array $from, array $to): array
	{
		$changes = [];

		foreach (array_keys($to['content'] + $from['content']) as $field) {
			$kind = self::kind($from['content'][$field] ?? null, $to['content'][$field] ?? null);

			if ($kind !== null) {
				$changes[(string) $field] = new Change((string) $field, $kind);
			}
		}

		// Revisions from before the history kept them have no handle and paths to tell.
		foreach ([self::HANDLE => 'handle', self::PATHS => 'paths'] as $marker => $key) {
			if (!array_key_exists($key, $from['settings']) || !array_key_exists($key, $to['settings'])) {
				continue;
			}

			$kind = self::kind($from['settings'][$key], $to['settings'][$key]);

			if ($kind !== null) {
				$changes[$marker] = new Change($marker, $kind);
			}
		}

		return $changes;
	}

	private static function kind(mixed $from, mixed $to): ?string
	{
		$from = Essence::of($from);
		$to = Essence::of($to);

		return match (true) {
			$from === $to => null,
			$from === null => Change::ADDED,
			$to === null => Change::REMOVED,
			default => Change::CHANGED,
		};
	}
}
