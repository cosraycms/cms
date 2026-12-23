<?php

declare(strict_types=1);

namespace Cosray\References;

use Cosray\Field;

/**
 * Collects every asset and node uid referenced by stored content. Each
 * field type names its own through `Field::references()`; the rows of
 * Blocks and Entries fields are recursed into. Menu items are no fields
 * and have a method of their own.
 */
final class Scanner
{
	/**
	 * @param mixed $content A map of field names to stored field data.
	 * @return array{assets: list<string>, nodes: list<string>}
	 */
	public function scan(mixed $content): array
	{
		$assets = [];
		$nodes = [];

		if (is_array($content)) {
			$this->fields($content, $assets, $nodes);
		}

		return ['assets' => $this->unique($assets), 'nodes' => $this->unique($nodes)];
	}

	/**
	 * The references of one field's stored data.
	 *
	 * @return array{assets: list<string>, nodes: list<string>}
	 */
	public function field(mixed $field): array
	{
		return $this->scan([$field]);
	}

	/**
	 * The references of a menu item's stored data: its `image` icon, its
	 * `asset` link target and its linked `node`. They count whatever the
	 * item's type, as a site may bring types of its own.
	 *
	 * @return array{assets: list<string>, nodes: list<string>}
	 */
	public function menuItem(mixed $data): array
	{
		$data = is_array($data) ? $data : [];

		return [
			'assets' => $this->uids($data['image'] ?? null, $data['asset'] ?? null),
			'nodes' => $this->uids($data['node'] ?? null),
		];
	}

	/**
	 * @param list<string> $assets
	 * @param list<string> $nodes
	 * @param array<mixed> $content
	 */
	private function fields(array $content, array &$assets, array &$nodes): void
	{
		foreach ($content as $field) {
			if (!is_array($field) || !is_string($field['type'] ?? null)) {
				continue;
			}

			$type = $field['type'];

			if (!is_subclass_of($type, Field\Field::class)) {
				continue;
			}

			if (is_a($type, Field\Blocks::class, true) || is_a($type, Field\Entries::class, true)) {
				$this->rows($field['value'] ?? null, $assets, $nodes);

				continue;
			}

			$found = $type::references($field);
			$assets = [...$assets, ...$found['assets']];
			$nodes = [...$nodes, ...$found['nodes']];
		}
	}

	/**
	 * Typed rows carry their sub-fields under `fields`, per locale list.
	 *
	 * @param list<string> $assets
	 * @param list<string> $nodes
	 */
	private function rows(mixed $value, array &$assets, array &$nodes): void
	{
		foreach (is_array($value) ? $value : [] as $rows) {
			$this->list($rows, $assets, $nodes);
		}
	}

	/**
	 * A split of a Blocks field holds its rows under `blocks`.
	 *
	 * @param list<string> $assets
	 * @param list<string> $nodes
	 */
	private function list(mixed $rows, array &$assets, array &$nodes): void
	{
		foreach (is_array($rows) ? $rows : [] as $row) {
			if (!is_array($row)) {
				continue;
			}

			if (is_array($row['fields'] ?? null)) {
				$this->fields($row['fields'], $assets, $nodes);
			}

			if (is_array($row['blocks'] ?? null)) {
				$this->list($row['blocks'], $assets, $nodes);
			}
		}
	}

	/** @return list<string> */
	private function uids(mixed ...$values): array
	{
		$uids = [];

		foreach ($values as $value) {
			if (is_string($value) && $value !== '') {
				$uids[] = $value;
			}
		}

		return $this->unique($uids);
	}

	/**
	 * @param list<string> $uids
	 * @return list<string>
	 */
	private function unique(array $uids): array
	{
		$uids = array_values(array_unique($uids));
		sort($uids);

		return $uids;
	}
}
