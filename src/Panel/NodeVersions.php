<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Closure;
use Cosray\Node\History;
use Cosray\Node\History\Entry;
use DateTimeImmutable;

/**
 * The earlier versions the editor's status tab lists, newest first, each
 * with when and by whom, what it is, with a label where one applies, and
 * the fields it changed, worded as the editor form names them. On an
 * offline node the version visitors last saw stays among them while it
 * differs from the main version.
 *
 * @phpstan-type Row array{
 *     revision: int,
 *     when: string,
 *     actor: ?string,
 *     date: string,
 *     kind: 'online'|'discarded'|'created'|'version',
 *     label: ?string,
 *     changes: string,
 * }
 */
final readonly class NodeVersions
{
	public const int LIMIT = 5;

	/** A longer list of changed fields names this many, then counts the rest. */
	private const int NAMED = 3;

	/**
	 * @param Closure(string, bool): string $short formats a stored time as the status marks do
	 * @param Closure(DateTimeImmutable): string $long formats a time as "the version of" names it
	 */
	public function __construct(
		private FieldNames $fields,
		private Closure $short,
		private Closure $long,
	) {}

	/** @return list<Row> */
	public function rows(History $history, ?int $main): array
	{
		$versions = $history->versions(self::LIMIT);
		$last = $history->lastOnline();
		$online =
			$last !== null
			&& $last->revision !== null
			&& $main !== null
			&& $history->changes($last->revision, $main, detail: false) !== []
				? $last->revision
				: null;

		if (
			$last !== null
			&& $online !== null
			&& !array_any(
				$versions,
				static fn(Entry $entry): bool => $entry->revision === $online,
			)
		) {
			$versions = [...array_slice($versions, 0, self::LIMIT - 1), $last];
		}

		$rows = [];

		// A version always has its revision.
		foreach (array_filter($versions, static fn(Entry $entry): bool => $entry->revision !== null) as $entry) {
			$rows[] = [
				'revision' => (int) $entry->revision,
				'when' => ($this->short)($entry->at->format(DATE_ATOM), true),
				'actor' => $entry->actor === '' ? null : $entry->actor,
				'date' => ($this->long)($entry->at),
				'kind' => match (true) {
					$entry->revision === $online => 'online',
					$entry->kind === Entry::DISCARDED => 'discarded',
					$entry->has('created') => 'created',
					default => 'version',
				},
				'label' => match (true) {
					$entry->revision === $online => __('history:last-online'),
					$entry->kind === Entry::DISCARDED => __('history:discarded'),
					default => null,
				},
				'changes' => $this->changes($entry),
			];
		}

		return $rows;
	}

	private function changes(Entry $entry): string
	{
		if ($entry->changed === null) {
			return $entry->has('created') ? __('history:created') : __('history:oldest');
		}

		if ($entry->changed === []) {
			return __('history:unchanged');
		}

		$names = $this->fields->names($entry->changed);

		$fields = count($names) <= (self::NAMED + 1)
			? implode(', ', $names)
			: __n('history:more', 'history:more-plural', count($names) - self::NAMED, [
				'fields' => implode(', ', array_slice($names, 0, self::NAMED)),
			]);

		return __('history:changed', ['fields' => $fields]);
	}
}
