<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use IntlDatePatternGenerator;
use Throwable;

/**
 * A node's status, the one place that derives it for the editor head, the
 * inspector and the lists.
 *
 * Users see one status: online or offline, and online with a draft, the
 * changes saved for later that only a published node holds. A record,
 * which has no publication, is saved. Beside the status, as a mark of its
 * own, are the current user's unsaved edits. Saving and failing autosaves
 * are client states; the server knows none of them.
 */
final readonly class NodeStatus
{
	private const array ICONS = [
		'main' => 'check-lg',
		'saved' => 'check-lg',
		'draft' => 'file-earmark-text',
		'mine' => 'pencil',
	];

	/**
	 * @param 'published'|'unpublished'|'saved' $main
	 * @param 'none'|'present'|'conflict' $mine
	 */
	public function __construct(
		public bool $drafts,
		public bool $publication,
		public string $main,
		public bool $draft,
		public string $mine,
		public string $edited = '',
		public ?string $saved = null,
		public ?string $savedBy = null,
		public ?string $mineSaved = null,
		public ?string $editor = null,
	) {}

	/**
	 * Edits that started from another revision than the working one, the
	 * draft's or else the main version's, are a conflict, and so are edits
	 * that do not know theirs.
	 *
	 * @param bool $drafts whether the type keeps a working copy
	 * @param bool $publication whether the type is published, which a record is not
	 * @param string $edited when the main version became main
	 * @param ?string $editor who made it main
	 * @param ?int $revision the main revision
	 * @param ?array{changed: string, editorName?: ?string, revision?: ?int} $draft the working copy
	 * @param ?array{changed: string, base: ?int} $autosave the user's
	 */
	public static function of(
		bool $drafts,
		bool $publication,
		bool $published,
		string $edited,
		?string $editor,
		?array $draft,
		?array $autosave,
		?int $revision = null,
	): self {
		$draft = $drafts ? $draft : null;
		$working = $draft['revision'] ?? $revision;
		$mine = match (true) {
			$autosave === null => 'none',
			$autosave['base'] === null || $working !== null && $autosave['base'] !== $working => 'conflict',
			default => 'present',
		};

		return new self(
			drafts: $drafts,
			publication: $publication,
			main: match (true) {
				!$publication => 'saved',
				$published => 'published',
				default => 'unpublished',
			},
			draft: $draft !== null,
			mine: $mine,
			edited: $edited,
			saved: $draft['changed'] ?? null,
			savedBy: $draft['editorName'] ?? null,
			mineSaved: $autosave['changed'] ?? null,
			editor: $editor,
		);
	}

	/**
	 * The marks in their order, each with its state, name and text: the
	 * publication, or a record's saved state, the draft of a type with
	 * drafts, and the user's unsaved edits.
	 *
	 * @param Closure(string, bool): string $date formats a stored time, with the time of day or not
	 * @return list<array{key: string, state: string, name: string, text: string}>
	 */
	public function stages(Closure $date): array
	{
		$version = self::meta($date($this->edited, true), $this->editor);
		$stages = [[
			'key' => $this->publication ? 'main' : 'saved',
			'state' => $this->main,
			'name' => __(match ($this->main) {
				'saved' => 'status:saved',
				'published' => 'status:online',
				default => 'status:offline',
			}),
			'text' => $version,
		]];

		if ($this->drafts && $this->publication) {
			$stages[] = [
				'key' => 'draft',
				'state' => $this->draft ? 'present' : 'none',
				'name' => __('status:draft'),
				'text' => $this->draft
					? self::meta($date($this->saved ?? '', true), $this->savedBy)
					: __('status:draft-none'),
			];
		}

		$stages[] = [
			'key' => 'mine',
			'state' => $this->mine,
			'name' => __('status:mine'),
			'text' => match ($this->mine) {
				'present' => __('status:mine-present', ['time' => $date($this->mineSaved ?? '', true)]),
				'conflict' => __('status:mine-conflict'),
				default => __('status:mine-none'),
			},
		];

		return $stages;
	}

	/** When and by whom: the line below a mark's name. */
	private static function meta(string $date, ?string $editor): string
	{
		return $editor !== null && $editor !== '' ? "{$date} · {$editor}" : $date;
	}

	/**
	 * Formats a stored time for the marks as short as it stays clear: a day
	 * of this year without the year, today and yesterday also by name before
	 * it, unless `$relative` is off for a time that follows a word like "of".
	 *
	 * @return Closure(string, bool): string with the time of day or not
	 */
	public static function dates(
		string $locale,
		DateTimeZone $timezone,
		?DateTimeImmutable $now = null,
		bool $relative = true,
	): Closure {
		return static function (string $value, bool $time) use ($locale, $timezone, $now, $relative): string {
			try {
				$date = new DateTimeImmutable($value, $timezone)->setTimezone($timezone);
			} catch (Throwable) {
				return '';
			}

			$today = ($now ?? new DateTimeImmutable('now', $timezone))->setTimezone($timezone);
			$day = $date->format('Y-m-d');
			$stamp = $date->getTimestamp();
			$formatter = static fn(
				int $dateType,
				int $timeType,
				?string $pattern = null,
			): string => (string) new IntlDateFormatter(
				$locale,
				$dateType,
				$timeType,
				$timezone,
				null,
				$pattern,
			)->format($stamp);
			$clock = $time ? ', ' . $formatter(IntlDateFormatter::NONE, IntlDateFormatter::SHORT) : '';

			$ago = !$relative
				? null
				: match ($day) {
					$today->format('Y-m-d') => 'today',
					$today->modify('-1 day')->format('Y-m-d') => 'yesterday',
					default => null,
				};

			// ICU words a day against the real clock, whatever day counts as today here.
			$word = $ago === null
				? ''
				: new IntlDateFormatter(
					$locale,
					IntlDateFormatter::RELATIVE_MEDIUM,
					IntlDateFormatter::NONE,
					$timezone,
				)->format(new DateTimeImmutable("{$ago} noon", $timezone)->getTimestamp()) . ', ';
			// The word names the year too, as yesterday may lie in the last one.
			$pattern =
				$ago !== null || $date->format('Y') === $today->format('Y')
					? IntlDatePatternGenerator::create($locale)?->getBestPattern('ddMM')
					: null;
			$days = is_string($pattern)
				? $formatter(IntlDateFormatter::NONE, IntlDateFormatter::NONE, $pattern)
				: $formatter(IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE);

			return $word . $days . $clock;
		};
	}

	/** The panel icon of a stage in a state. */
	public static function icon(string $stage, string $state = ''): string
	{
		return $stage === 'main' && $state === 'unpublished' ? 'slash-circle' : self::ICONS[$stage] ?? 'pencil';
	}

	/**
	 * The stages up to the last that holds something; the empty ones before
	 * it keep their place.
	 *
	 * @template T of array{state: string}
	 * @param list<T> $stages
	 * @return list<T>
	 */
	public static function chain(array $stages): array
	{
		while ($stages !== [] && $stages[array_key_last($stages)]['state'] === 'none') {
			array_pop($stages);
		}

		return $stages;
	}

	/**
	 * The stages in one sentence, for an accessible name.
	 *
	 * @param list<array{name: string, text: string}> $stages
	 */
	public static function sentence(array $stages): string
	{
		return implode('; ', array_map(
			static fn(array $stage): string => $stage['name'] . ' – ' . $stage['text'],
			$stages,
		));
	}
}
