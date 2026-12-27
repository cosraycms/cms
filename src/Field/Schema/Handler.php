<?php

declare(strict_types=1);

namespace Cosray\Field\Schema;

use Cosray\Field\Field;

abstract class Handler
{
	abstract public function apply(object $meta, Field $field): void;

	/** @return array<string, mixed> */
	abstract public function properties(object $meta, Field $field): array;

	/** @param class-string $capabilityClass */
	protected function capabilityErrorMessage(Field $field, string $capabilityClass): string
	{
		$fieldType = $field::class;

		return (
			"The field \"{$field->name}\" (type: {$fieldType}) "
				. "cannot be used with the capability {$capabilityClass}"
		);
	}
}
