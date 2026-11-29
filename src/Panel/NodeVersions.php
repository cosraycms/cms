<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Closure;
use Cosray\Node\History;
use Cosray\Node\History\Entry;
use DateTimeImmutable;

/**
 * The earlier versions the editor's status tab lists, newest first, each
 * with when and by whom, a label where one applies and the fields it
 * changed, worded as the editor form names them. On an offline node the
 * version visitors last saw stays among them while it differs from the
 * main version.
 *
 * @phpstan-type Row array{
 *     revision: int,
 *     when: string,
 *     date: string,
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
	 * @param array<string, string> $labels the editor's field labels by field name, in form order
	 * @param Closure(string, bool): string $short formats a stored time as the status marks do
	 * @param Closure(DateTimeImmutable): string $long formats a time in full, for names that stand alone
	 */
	public function __construct(
		private array $labels,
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
			&& $history->changes($last->revision, $main) !== []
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

		foreach ($versions as $entry) {
			if ($entry->revision === null) {
				continue;
			}

			$rows[] = [
				'revision' => $entry->revision,
				'when' => $this->when($entry),
				'date' => ($this->long)($entry->at),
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

	private function when(Entry $entry): string
	{
		$date = ($this->short)($entry->at->format(DATE_ATOM), true);

		return $entry->actor !== null && $entry->actor !== '' ? "{$date} · {$entry->actor}" : $date;
	}

	private function changes(Entry $entry): string
	{
		if ($entry->changed === null) {
			return $entry->has('created') ? __('history:created') : __('history:oldest');
		}

		if ($entry->changed === []) {
			return __('history:unchanged');
		}

		$names = array_map($this->name(...), $this->ordered($entry->changed));

		$fields = count($names) <= (self::NAMED + 1)
			? implode(', ', $names)
			: __n('history:more', 'history:more-plural', count($names) - self::NAMED, [
				'fields' => implode(', ', array_slice($names, 0, self::NAMED)),
			]);

		return __('history:changed', ['fields' => $fields]);
	}

	/**
	 * In the order of the form, fields the type no longer has after them,
	 * then handle and paths.
	 *
	 * @param list<string> $changed
	 * @return list<string>
	 */
	private function ordered(array $changed): array
	{
		$markers = [History::HANDLE, History::PATHS];
		$known = array_values(array_intersect(array_keys($this->labels), $changed));
		$gone = array_values(array_diff($changed, $known, $markers));

		return [...$known, ...$gone, ...array_values(array_intersect($markers, $changed))];
	}

	private function name(string $field): string
	{
		return match ($field) {
			History::HANDLE => __('editor:handle'),
			History::PATHS => __('editor:paths'),
			default => $this->labels[$field] ?? $field,
		};
	}
}
