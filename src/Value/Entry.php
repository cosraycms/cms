<?php

declare(strict_types=1);

namespace Cosray\Value;

use Cosray\Exception\NoSuchProperty;
use Cosray\Exception\RuntimeException;
use Cosray\Field;
use Override;

/**
 * @property-read Field\Entries $field
 */
class Entry extends Value
{
	/** @var array<string, Field\Field> */
	protected array $fields = [];

	/** @param class-string $type */
	public function __construct(
		Field\Owner $owner,
		Field\Entries $field,
		ValueContext $context,
		public readonly string $type,
	) {
		parent::__construct($owner, $field, $context);

		$this->initFields();
	}

	#[Override]
	public function __toString(): string
	{
		throw new RuntimeException(
			"An entry row of '{$this->fieldName}' has no string representation. Read its fields in the template.",
		);
	}

	/** @return array{uid: ?string, type: string, fields: array<string, mixed>} with the row type's handle */
	#[Override]
	public function json(): array
	{
		return [
			...$this->fieldValues(static fn(Value $value): mixed => $value->json()),
			'type' => $this->field->rowHandle($this->type),
		];
	}

	public function uid(): ?string
	{
		$uid = $this->data['uid'] ?? null;

		return is_string($uid) ? $uid : null;
	}

	/** @return array<string, Field\Field> */
	public function fields(): array
	{
		return $this->fields;
	}

	/** @return array{uid: ?string, type: string, fields: array<string, mixed>} */
	#[Override]
	public function raw(): array
	{
		return $this->fieldValues(static fn(Value $value): mixed => $value->raw());
	}

	/**
	 * Entry fields resolve through the value layer — `structure()` is the
	 * editor's storage shape and belongs to the serializer.
	 *
	 * @param callable(Value): mixed $resolve
	 * @return array{uid: ?string, type: string, fields: array<string, mixed>}
	 */
	private function fieldValues(callable $resolve): array
	{
		$result = [];

		foreach ($this->fields as $name => $field) {
			$result[$name] = $resolve($field->value());
		}

		return [
			'uid' => $this->uid(),
			'type' => $this->type,
			'fields' => $result,
		];
	}

	#[Override]
	public function isset(): bool
	{
		return count($this->fields) > 0;
	}

	#[Override]
	public function __get(string $name): mixed
	{
		if (isset($this->fields[$name])) {
			return $this->fields[$name]->value();
		}

		throw new NoSuchProperty("Entry doesn't have field '{$name}'");
	}

	protected function initFields(): void
	{
		$data = $this->data['fields'] ?? [];

		if (!is_array($data)) {
			$data = [];
		}

		$this->fields = $this->field->entryFieldsFor($this->type, $data);
	}
}
