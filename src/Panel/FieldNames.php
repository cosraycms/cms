<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Cosray\Node\History;

/**
 * The fields a version changed, worded as the editor form names them: in
 * the order of the form, fields the type no longer has by their name after
 * them, then handle and URL paths.
 */
final readonly class FieldNames
{
	/** @param array<string, string> $labels the editor's field labels by field name, in form order */
	public function __construct(
		private array $labels,
	) {}

	/**
	 * The labels of the editor's fields in its serialized state.
	 *
	 * @param array<string, mixed> $data
	 */
	public static function of(array $data): self
	{
		$labels = [];

		foreach (is_array($data['fields'] ?? null) ? $data['fields'] : [] as $field) {
			$name = is_array($field) ? $field['name'] ?? null : null;

			if (is_string($name)) {
				$label = $field['label'] ?? null;
				$labels[$name] = is_string($label) && $label !== '' ? $label : $name;
			}
		}

		return new self($labels);
	}

	/**
	 * @param list<string> $changed field names with History::HANDLE and History::PATHS
	 * @return list<string>
	 */
	public function names(array $changed): array
	{
		$markers = [History::HANDLE, History::PATHS];
		$known = array_values(array_intersect(array_keys($this->labels), $changed));
		$gone = array_values(array_diff($changed, $known, $markers));
		$ordered = [...$known, ...$gone, ...array_values(array_intersect($markers, $changed))];

		return array_map(
			fn(string $field): string => match ($field) {
				History::HANDLE => __('editor:handle'),
				History::PATHS => __('editor:paths'),
				default => $this->labels[$field] ?? $field,
			},
			$ordered,
		);
	}
}
