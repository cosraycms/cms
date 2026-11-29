<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

use Cosray\Node\Essence;

/**
 * A list of images, files, videos or references of one locale compared
 * item by item. Items come in the later order, a removed one after the
 * item it followed.
 *
 * @api
 */
final readonly class Items
{
	/**
	 * @param list<Item> $items
	 * @param bool $reordered whether kept items changed their order
	 */
	public function __construct(
		public array $items,
		public bool $reordered,
	) {}

	/** Null where a value is neither a list of items with a uid nor null. */
	public static function of(mixed $before, mixed $after): ?self
	{
		$old = self::list($before);
		$new = self::list($after);

		if ($old === null || $new === null) {
			return null;
		}

		$items = [];

		foreach (Pairs::of(array_column($old, 'uid'), array_column($new, 'uid')) as [$i, $j, $moved]) {
			$from = $i === null ? null : $old[$i];
			$to = $j === null ? null : $new[$j];
			$items[] = new Item(
				(string) ($to['uid'] ?? $from['uid'] ?? ''),
				match (true) {
					$from === null => Item::ADDED,
					$to === null => Item::REMOVED,
					Essence::same($from, $to) => Item::UNCHANGED,
					default => Item::CHANGED,
				},
				$moved,
				ByLocale::meta($from['meta'] ?? null, $to['meta'] ?? null),
			);
		}

		return new self($items, array_any($items, static fn(Item $item): bool => $item->moved));
	}

	/**
	 * The items of a value, null where it holds anything else.
	 *
	 * @return ?list<array{uid: string}&array<mixed>>
	 */
	public static function list(mixed $value): ?array
	{
		if ($value === null) {
			return [];
		}

		if (!is_array($value) || !array_is_list($value)) {
			return null;
		}

		foreach ($value as $item) {
			if (!is_array($item) || !is_string($item['uid'] ?? null)) {
				return null;
			}
		}

		return $value;
	}
}
