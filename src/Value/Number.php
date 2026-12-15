<?php

declare(strict_types=1);

namespace Cosray\Value;

use Celema\Sire\Coercer\Number as NumberCoercer;
use Celema\Sire\CoercionMode;
use Cosray\Field\Field;
use Cosray\Field\Owner;
use Override;

class Number extends Value
{
	public readonly int|float|null $value;

	public function __construct(Owner $owner, Field $field, ValueContext $context)
	{
		parent::__construct($owner, $field, $context);

		$number = new NumberCoercer()->coerce($this->value(), CoercionMode::Coerce);
		$this->value = $number->failure === null ? $number->value : null;
	}

	#[Override]
	public function __toString(): string
	{
		if ($this->value === null) {
			return '';
		}

		return (string) $this->value;
	}

	#[Override]
	public function json(): int|float|null
	{
		return $this->raw();
	}

	#[Override]
	public function raw(): int|float|null
	{
		return $this->value;
	}

	#[Override]
	public function isset(): bool
	{
		return $this->value !== null;
	}
}
