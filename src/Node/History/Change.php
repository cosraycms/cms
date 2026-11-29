<?php

declare(strict_types=1);

namespace Cosray\Node\History;

use Cosray\Node\Diff\Document;
use Cosray\Node\Diff\Items;
use Cosray\Node\Diff\Rows;
use Cosray\Node\Diff\Values;
use Cosray\Node\Diff\Words;

/**
 * A field that differs between two states, as far as an editor can tell
 * them apart (`Node\Essence`). Where it was compared in detail, it says
 * how, per locale: values before and after, a text by its words, rich
 * text by its paragraphs, items or rows. Only the locales and per-field
 * values that differ are listed.
 *
 * @api
 */
final readonly class Change
{
	public const string ADDED = 'added';
	public const string REMOVED = 'removed';
	public const string CHANGED = 'changed';

	/**
	 * @param string $field the content field, or History::HANDLE or History::PATHS
	 * @param string $kind ADDED, REMOVED or CHANGED
	 * @param ?string $type the field class as stored, the later state's where both have one
	 * @param array<string, Values|Words|Document|Items|Rows> $locales what differs, by locale, `zxx` when neutral
	 * @param array<string, array<string, Values>> $meta the field's own values that differ, such as
	 *     a time zone, by name and locale; a value kept for all locales is under `zxx`
	 */
	public function __construct(
		public string $field,
		public string $kind,
		public ?string $type = null,
		public array $locales = [],
		public array $meta = [],
	) {}
}
