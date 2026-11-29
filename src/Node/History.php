<?php

declare(strict_types=1);

namespace Cosray\Node;

use Celema\Core\Exception\HttpBadRequest;
use Celema\Quma\Database;
use Cosray\Node\History\Change;
use Cosray\Node\History\Entry;
use Cosray\Node\History\Event;
use Cosray\Node\History\Head;
use Cosray\Node\History\Item;
use Cosray\Node\History\Period;
use Cosray\Node\History\Revision;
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
 */
final class History
{
	/** The marker of a changed handle among the changed fields. */
	public const string HANDLE = '@handle';

	/** The marker of changed URL paths among the changed fields. */
	public const string PATHS = '@paths';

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

	/** @var array<int, Snapshot> */
	private array $states = [];

	/**
	 * @param list<Revision> $revisions oldest first
	 * @param list<Event> $events in the order they were recorded
	 */
	private function __construct(
		private readonly Database $db,
		private readonly Head $head,
		array $revisions,
		array $events,
	) {
		foreach ($revisions as $revision) {
			$this->revisions[$revision->id] = $revision;
		}

		$writes = self::writes($events);
		$this->complete = $this->accounts($writes);
		$this->kinds = $this->kinds($events);
		$this->walk($this->timeline($writes));
	}

	/** The history of the node with the uid, null for an unknown node or one in the trash. */
	public static function of(Database $db, string $uid): ?self
	{
		$row = $db->nodes->head(['uid' => $uid])->first();

		if (!$row) {
			return null;
		}

		$head = Head::of($row);

		return new self(
			$db,
			$head,
			array_map(Revision::of(...), $db->revisions->log(['node' => $head->node])->all()),
			array_map(Event::of(...), $db->events->log(['node' => $head->node])->all()),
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
			$index = array_find_key($items, static fn(Item $item): bool => $item->id === $before);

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
			[$this->head->revision, $this->head->draft],
			static fn(?int $id): bool => $id !== null,
		);
		$versions = [];

		foreach (array_reverse($this->items) as $item) {
			if (count($versions) >= $limit) {
				break;
			}

			if (!$item->makes || $item->revision === null || in_array($item->revision, $current, true)) {
				continue;
			}

			$versions[$item->revision] ??= $item;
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
		if (!$this->head->publication || $this->head->published) {
			return null;
		}

		$revision = array_find(
			array_reverse($this->items),
			static fn(Item $item): bool => $item->has('unpublished'),
		)?->before;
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
				static fn(Item $item): bool => $item->revision === $revision,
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
			static fn(Item $item): bool => $item->revision === $revision && $item->action !== 'discarded',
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

		return $this->states[$revision];
	}

	/**
	 * @param list<Event> $events
	 * @return list<non-empty-list<Event>>
	 */
	private static function writes(array $events): array
	{
		$writes = [];
		$last = null;

		foreach ($events as $event) {
			if ($last?->joins($event)) {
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
			$created = $created || array_any($write, static fn(Event $event): bool => $event->is('created'));

			if (!$created) {
				continue;
			}

			foreach ($write as $event) {
				if (!isset($switches[$event->action])) {
					continue;
				}

				[$flag, $value] = $switches[$event->action];

				if ($state[$flag] === $value) {
					return false;
				}

				$state[$flag] = $value;
			}
		}

		return (
			$created
				&& $state['published'] === $this->head->online()
				&& $state['hidden'] === ($this->head->publication && $this->head->hidden)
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
			$revision = $event->wrote();

			if ($revision !== null) {
				$actions[$revision][] = $event->action;
			}
		}

		$kinds = [];

		foreach (array_keys($this->revisions) as $revision) {
			$of = $actions[$revision] ?? [];
			$kinds[$revision] = match (true) {
				array_intersect($of, self::MAIN) !== [] => Entry::VERSION,
				in_array('discarded', $of, true) => Entry::DISCARDED,
				$of !== [] || $revision === $this->head->draft => Entry::DRAFT,
				default => Entry::VERSION,
			};
		}

		return $kinds;
	}

	/**
	 * The writes and the revisions no write names, oldest first.
	 *
	 * @param list<non-empty-list<Event>> $writes
	 * @return list<non-empty-list<Event>|Revision>
	 */
	private function timeline(array $writes): array
	{
		$named = [];

		foreach ($writes as $write) {
			foreach ($write as $event) {
				$revision = $event->wrote();

				if ($revision !== null) {
					$named[$revision] = true;
				}
			}
		}

		$timeline = [
			...array_values(array_filter(
				$this->revisions,
				static fn(Revision $revision): bool => !isset($named[$revision->id]),
			)),
			...$writes,
		];
		$at = static fn(array|Revision $point): DateTimeImmutable => $point instanceof Revision
			? $point->created
			: $point[0]->at;

		// Stable: equal times keep revisions before writes, each in their order.
		usort($timeline, static fn(array|Revision $a, array|Revision $b): int => $at($a) <=> $at($b));

		return $timeline;
	}

	/**
	 * Follows the main version, the working copy and the publication
	 * through the timeline, and so what each write replaced and when each
	 * version was online.
	 *
	 * @param list<non-empty-list<Event>|Revision> $timeline
	 */
	private function walk(array $timeline): void
	{
		$main = null;
		$working = null;
		// Online, offline, or unknown before the events tell.
		$published = null;
		// The version known to be online, and since when.
		$open = null;
		$since = null;

		foreach ($timeline as $point) {
			$item = $point instanceof Revision
				? $this->unrecorded($point, $main, $working)
				: $this->write($point, $main, $working);
			$before = $main;
			[$main, $working] = $this->follow($item, $main, $working);
			$this->items[] = $item;
			$changed = $main !== $before;
			$at = $item->at;

			if ($item->has('created')) {
				$published = $this->complete ? false : null;
			}

			if ($item->has('unpublished')) {
				if ($open !== null) {
					$this->online[$open][] = new Period($since, $at);
				} elseif ($before !== null) {
					$this->online[$before][] = new Period(null, $at);
				}

				$open = null;
				$published = false;
			} elseif ($changed && $published === true && $open !== null) {
				$this->online[$open][] = new Period($since, $at);
				$open = null;
			}

			if ($item->has('published')) {
				if ($open !== null) {
					// Switched on twice: it went offline in between unrecorded.
					$this->online[$open][] = new Period($since, null);
				}

				[$open, $since] = [$main, $at];
				$published = true;
			} elseif ($changed && $published === true && $main !== null) {
				[$open, $since] = [$main, $at];
			}
		}

		$online = $this->head->online();
		$current = $this->head->revision;

		if ($open !== null) {
			$ongoing = $online && $open === $current;
			$this->online[$open][] = new Period($since, null, $ongoing);

			if ($ongoing) {
				return;
			}
		}

		if ($online && $current !== null) {
			$this->online[$current][] = new Period(null, null, true);
		}
	}

	/** @param non-empty-list<Event> $events */
	private function write(array $events, ?int $main, ?int $working): Item
	{
		$content = null;

		foreach (Event::CONTENT as $action) {
			$content = array_find($events, static fn(Event $event): bool => $event->is($action));

			if ($content !== null) {
				break;
			}
		}

		$action = $content?->action;
		$revision = $content?->revision;
		$base = $revision === null ? null : $this->base($revision);
		$cause = [];
		$move = null;

		foreach ($events as $event) {
			if ($event->is('moved')) {
				$move = [
					'from' => is_string($event->data['from'] ?? null) ? $event->data['from'] : null,
					'to' => is_string($event->data['to'] ?? null) ? $event->data['to'] : null,
				];
			} else {
				$cause = [...$cause, ...$event->data];
			}
		}

		return new Item(
			id: 'e' . $events[0]->id,
			at: $events[0]->at,
			actor: $events[0]->name,
			actions: array_map(static fn(Event $event): string => $event->action, $events),
			cause: $cause,
			move: $move,
			action: $action,
			revision: $revision,
			previous: $revision === null
				? null
				: match ($action) {
					'created' => null,
					'drafted' => $base ?? $working ?? $main,
					'discarded' => $main,
					default => $main ?? $base,
				},
			makes: $revision !== null
				&& (
					in_array($action, self::MAIN, true)
					|| $action === 'discarded'
					&& ($this->kinds[$revision] ?? null) === Entry::DISCARDED
				),
			before: $main,
		);
	}

	/** A revision no event names: dated and attributed by itself. */
	private function unrecorded(Revision $revision, ?int $main, ?int $working): Item
	{
		$base = $this->base($revision->id);
		$draft = $this->kinds[$revision->id] === Entry::DRAFT;

		return new Item(
			id: 'r' . $revision->id,
			at: $revision->created,
			actor: $revision->editor,
			actions: [],
			cause: [],
			move: null,
			action: null,
			revision: $revision->id,
			previous: $base ?? ($draft ? $working ?? $main : $main),
			makes: !$draft,
			before: $main,
		);
	}

	/** The revision's base where it is one of this node's. */
	private function base(int $revision): ?int
	{
		$base = $this->revisions[$revision]->base ?? null;

		return $base !== null && isset($this->revisions[$base]) ? $base : null;
	}

	/**
	 * The main version and the working copy after the item.
	 *
	 * @return array{?int, ?int}
	 */
	private function follow(Item $item, ?int $main, ?int $working): array
	{
		$revision = $item->revision;

		if ($item->action === null) {
			if ($revision === null) {
				return [$main, $working];
			}

			return $this->kinds[$revision] === Entry::DRAFT ? [$main, $revision] : [$revision, $working];
		}

		return match ($item->action) {
			'drafted' => [$main, $revision],
			'discarded' => [$main, null],
			'saved' => [$revision, $item->has('discarded') ? null : $working],
			default => [$revision, null],
		};
	}

	/** The latest item that made the revision a version. */
	private function making(int $revision): ?Item
	{
		return array_find(
			array_reverse($this->items),
			static fn(Item $item): bool => $item->makes && $item->revision === $revision,
		);
	}

	/**
	 * @param list<Item> $items
	 * @return list<Entry>
	 */
	private function build(array $items): array
	{
		$this->load(array_merge(...array_map(
			static fn(Item $item): array => $item->previous === null ? [] : [$item->revision, $item->previous],
			$items,
		)));

		return array_map(function (Item $item): Entry {
			$revision = $item->revision;
			$previous = $item->previous;

			return $item->entry(
				kind: $revision === null ? null : $this->kinds[$revision] ?? null,
				changed: $revision === null || $previous === null
					? null
					: array_keys(self::diff($this->states[$previous], $this->states[$revision])),
				online: $revision === null ? [] : $this->online[$revision] ?? [],
			);
		}, $items);
	}

	/**
	 * Reads the content and settings of the revisions not read yet.
	 *
	 * @param list<?int> $revisions
	 */
	private function load(array $revisions): void
	{
		$missing = array_values(array_unique(array_filter(
			$revisions,
			fn(?int $revision): bool => $revision !== null && !isset($this->states[$revision]),
		)));

		if ($missing === []) {
			return;
		}

		$rows = $this->db->revisions->states(['node' => $this->head->node, 'revisions' => $missing])->all();

		foreach ($rows as $row) {
			$content = json_decode((string) $row['content'], true);
			$settings = json_decode((string) $row['settings'], true);
			$revision = (int) $row['revision'];
			$this->states[$revision] = new Snapshot(
				$revision,
				is_array($content) ? $content : [],
				is_array($settings) ? $settings : [],
			);
		}
	}

	/** @return array<string, Change> */
	private static function diff(Snapshot $from, Snapshot $to): array
	{
		$changes = [];

		foreach (array_keys($to->content + $from->content) as $field) {
			$kind = self::kind($from->content[$field] ?? null, $to->content[$field] ?? null);

			if ($kind !== null) {
				$changes[(string) $field] = new Change((string) $field, $kind);
			}
		}

		// Revisions from before the history kept them have no handle and paths to tell.
		foreach ([self::HANDLE => 'handle', self::PATHS => 'paths'] as $marker => $key) {
			if (!array_key_exists($key, $from->settings) || !array_key_exists($key, $to->settings)) {
				continue;
			}

			$kind = self::kind($from->settings[$key], $to->settings[$key]);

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
