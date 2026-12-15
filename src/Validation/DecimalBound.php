<?php

declare(strict_types=1);

namespace Cosray\Validation;

use Celema\Sire\Contract;
use Celema\Sire\Validation;
use Cosray\Value\Decimal;
use Override;

/** Sire's native numeric bounds compare floats, which can collapse adjacent decimal values. */
final class DecimalBound implements Contract\Rule, Contract\NamedArguments
{
	/** @param 'min'|'max' $name */
	public function __construct(
		private readonly string $name,
	) {}

	#[Override]
	public string $message {
		get => __('validation:' . $this->name);
	}

	#[Override]
	public array $arguments {
		get => [$this->name];
	}

	#[Override]
	public function validate(Contract\Value $value, string ...$args): Contract\Validation
	{
		$number = Decimal::parse($value->value);
		$bound = Decimal::parse($args[0] ?? null);

		if ($number === null || $bound === null) {
			return Validation::invalid();
		}

		return Validation::from(
			$this->name === 'min'
				? $number->isGreaterThanOrEqualTo($bound)
				: $number->isLessThanOrEqualTo($bound),
		);
	}
}
