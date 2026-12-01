<?php

declare(strict_types=1);

namespace Cosray\Value;

use Cosray\Field\Capability\Selectable;
use Override;

use function Cosray\escape;

class Option extends Value
{
	#[Override]
	public function __toString(): string
	{
		return escape($this->raw());
	}

	#[Override]
	public function raw(): string
	{
		$value = $this->value();

		return is_string($value) || is_numeric($value) ? (string) $value : '';
	}

	/** The stored option's label, translated; the value where the field gives it none. */
	public function label(): string
	{
		$value = $this->raw();

		if ($value === '' || !$this->field instanceof Selectable) {
			return $value;
		}

		foreach ($this->field->getOptions() as $option) {
			if (is_array($option) && (string) $option['value'] === $value && is_string($option['label'])) {
				return __($option['label']);
			}
		}

		return $value;
	}

	#[Override]
	public function json(): ?string
	{
		return $this->isset() ? $this->raw() : null;
	}

	#[Override]
	public function isset(): bool
	{
		return $this->raw() !== '';
	}
}
