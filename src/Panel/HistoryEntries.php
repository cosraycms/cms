<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Celema\Verba\Verba;
use Closure;
use Cosray\Node\History;
use Cosray\Node\History\Entry;
use Cosray\Node\History\Period;
use DateTimeImmutable;

/**
 * A node's history as the history dialog words it: each entry with when
 * and by whom, what happened, worded from its actions together, and its
 * cause; an entry with a revision also with the fields it changed against
 * the state it replaced and when that version was online.
 *
 * @phpstan-type Row array{
 *     id: string,
 *     revision: ?int,
 *     when: string,
 *     date: string,
 *     full: string,
 *     actor: ?string,
 *     what: string,
 *     marker: 'online'|'draft'|'created'|'version'|'published'|'offline'|'status',
 *     label: ?string,
 *     saved: ?string,
 *     changes: list<string>,
 *     note: ?string,
 *     online: list<string>,
 * }
 */
final readonly class HistoryEntries
{
	private ?string $lastOnline;

	/**
	 * @param Closure(string, bool): string $short formats a stored time as the status marks do
	 * @param Closure(DateTimeImmutable): string $plain formats a time as "the version of" names it
	 * @param Closure(DateTimeImmutable): string $full formats a time with its date in full
	 * @param Closure(string): ?string $title the title of the node with the uid, null for an unknown one
	 */
	public function __construct(
		private History $history,
		private FieldNames $fields,
		private Closure $short,
		private Closure $plain,
		private Closure $full,
		private Closure $title,
	) {
		$this->lastOnline = $history->lastOnline()?->id;
	}

	/**
	 * The entries the dialog lists, newest first and a page of `$size` at a
	 * time after the entry `$before`, with whether older ones follow. A
	 * discarded draft is one entry, its discard, which holds the draft's last
	 * state: that state's own save is left out. With `$through`, the pages
	 * reach that entry, however far back.
	 *
	 * @return array{entries: list<Entry>, more: bool}
	 */
	public function page(int $size, ?string $before = null, ?string $through = null): array
	{
		$listed = [];
		$after = $before;
		$wanted = $size;

		do {
			$chunk = $this->history->entries($size + 1, $after);
			$exhausted = count($chunk) <= $size;
			$after = $chunk === [] ? $after : $chunk[array_key_last($chunk)]->id;
			$listed = [
				...$listed,
				...array_values(array_filter($chunk, self::lists(...))),
			];
			$at = $through === null
				? null
				: array_find_key($listed, static fn(Entry $entry): bool => $entry->id === $through);
			// Whole pages up to the entry asked for, or on until it is found.
			$wanted = match (true) {
				$through === null => $size,
				$at === null => PHP_INT_MAX,
				default => (int) ceil(($at + 1) / $size) * $size,
			};
		} while (!$exhausted && count($listed) <= $wanted);

		return [
			'entries' => array_slice($listed, 0, $wanted === PHP_INT_MAX ? null : $wanted),
			'more' => count($listed) > $wanted,
		];
	}

	/** How many entries the dialog lists in all, which reads no revision. */
	public static function count(History $history): int
	{
		return count(array_filter($history->entries(PHP_INT_MAX, changed: false), self::lists(...)));
	}

	/** @return Row */
	public function row(Entry $entry): array
	{
		$names = $entry->changed === null ? [] : $this->fields->names($entry->changed);
		$lastOnline = $entry->revision !== null && $entry->id === $this->lastOnline;
		// The version online now: the write that made it one, while its period lasts.
		$onlineNow =
			$entry->revision !== null
			&& array_any($entry->online, static fn(Period $period): bool => $period->ongoing)
			&& $this->history->entry($entry->revision)?->id === $entry->id;

		return [
			'id' => $entry->id,
			'revision' => $entry->revision,
			'when' => ($this->short)($entry->at->format(DATE_ATOM), true),
			'date' => ($this->plain)($entry->at),
			'full' => ($this->full)($entry->at),
			'actor' => $entry->actor,
			'what' => $this->what($entry),
			'marker' => match (true) {
				$onlineNow || $lastOnline => 'online',
				$entry->revision === null => match (true) {
					$entry->has('unpublished') => 'offline',
					$entry->has('published') => 'published',
					default => 'status',
				},
				$entry->has('drafted', 'discarded') => 'draft',
				$entry->has('created') => 'created',
				default => 'version',
			},
			'label' => match (true) {
				$onlineNow => __('history:online-now'),
				$lastOnline => __('history:last-online'),
				default => null,
			},
			'saved' => $this->saved($entry),
			'changes' => $names,
			'note' => match (true) {
				$entry->changed === [] => __('history:unchanged'),
				$entry->revision === null || $names !== [] || $entry->has('created') => null,
				default => __('history:oldest'),
			},
			'online' => array_map($this->period(...), $entry->online),
		];
	}

	private static function lists(Entry $entry): bool
	{
		return $entry->kind !== Entry::DISCARDED || $entry->has('discarded');
	}

	/**
	 * When and by whom a discarded draft's last state was saved, which its
	 * discard, standing for both, would hide.
	 */
	private function saved(Entry $entry): ?string
	{
		$saved = $entry->revision !== null && $entry->has('discarded')
			? $this->history->saved($entry->revision)
			: null;

		if ($saved === null) {
			return null;
		}

		$when = __('history:last-saved', ['date' => ($this->full)($saved->at)]);

		return $saved->actor === null || $saved->actor === '' ? $when : "{$when} · {$saved->actor}";
	}

	/**
	 * What happened, worded from the actions of the write together where
	 * they say one thing, else one after the other, with its cause.
	 */
	public function what(Entry $entry): string
	{
		$actions = $entry->actions;

		if ($actions === []) {
			return __('history:earlier');
		}

		$parts = [];
		$take = static function (string ...$names) use (&$actions): bool {
			if (array_diff($names, $actions) !== []) {
				return false;
			}

			$actions = array_values(array_diff($actions, $names));

			return true;
		};

		if ($take('created', 'published')) {
			$parts[] = __('history:created-published');
		} elseif ($take('applied', 'unpublished')) {
			$parts[] = __('history:unpublished-draft');
		} elseif ($take('saved', 'published') || $take('applied', 'published')) {
			$parts[] = __('history:published');
		}

		foreach ($actions as $action) {
			$parts[] = $this->action($action, $entry);
		}

		$what = implode(' · ', $parts);
		$cause = $this->cause($entry);

		return $cause === null ? $what : __('history:caused', ['what' => $what, 'cause' => $cause]);
	}

	private function action(string $action, Entry $entry): string
	{
		return match ($action) {
			'created' => __('history:created'),
			'saved' => __('history:saved'),
			'applied' => __('history:applied'),
			'drafted' => __('history:drafted'),
			'discarded' => __('history:discarded-draft'),
			'published' => __('history:published'),
			'unpublished' => __('history:unpublished'),
			'hidden' => __('history:hidden'),
			'shown' => __('history:shown'),
			'moved' => __('history:moved', [
				'from' => $this->parent($entry->move['from'] ?? null),
				'to' => $this->parent($entry->move['to'] ?? null),
			]),
			'deleted' => __('history:deleted'),
			default => $action,
		};
	}

	private function parent(?string $uid): string
	{
		if ($uid === null) {
			return __('history:top-level');
		}

		return ($this->title)($uid) ?? __('history:unknown-parent');
	}

	/**
	 * Why the write happened, where its caller said: restoring a version, a
	 * content migration, or a plugin or site, which words its source in its
	 * own catalog as `{source}:history-cause`.
	 */
	private function cause(Entry $entry): ?string
	{
		$source = $entry->cause['source'] ?? null;

		if (!is_string($source) || $source === '') {
			return null;
		}

		if ($source === 'revert') {
			$of = $entry->cause['of'] ?? null;
			$version = is_int($of) ? $this->history->entry($of) : null;

			return $version === null ? null : __('history:cause-revert', ['date' => ($this->plain)($version->at)]);
		}

		if ($source === 'migration') {
			return __('history:cause-migration');
		}

		// The source's owner keeps this message; a missing one comes back as its id.
		$id = "{$source}:history-cause";
		$cause = Verba::translate($id);

		return $cause === $id ? $source : $cause;
	}

	private function period(Period $period): string
	{
		$from = $period->from === null ? null : ($this->plain)($period->from);
		$until = $period->until === null ? null : ($this->plain)($period->until);

		return match (true) {
			$from !== null && $until !== null => __('history:online-between', ['from' => $from, 'until' => $until]),
			$from !== null && $period->ongoing => __('history:online-since', ['from' => $from]),
			$from !== null => __('history:online-from', ['from' => $from]),
			$until !== null => __('history:online-until', ['until' => $until]),
			$period->ongoing => __('history:online-now'),
			default => __('history:online-once'),
		};
	}
}
