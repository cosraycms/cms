<?php

declare(strict_types=1);

namespace Cosray\Field;

use Brick\Math\BigDecimal;
use Celema\Sire\Shape;
use Cosray\Validation\DecimalBound;
use Cosray\Validation\Shapes;
use Cosray\Value\Decimal as DecimalValue;
use Override;

class Decimal extends Field
{
	#[Override]
	public function control(): Control
	{
		return Control::number()->prop('exact', true);
	}

	#[Override]
	public function value(): DecimalValue
	{
		return new DecimalValue($this->owner, $this, $this->valueContext);
	}

	#[Override]
	public function structure(mixed $value = null): array
	{
		return $this->getSimpleStructure('decimal', $value);
	}

	#[Override]
	public function shape(): Shape
	{
		$shape = Shapes::create();
		$this->addType($shape);

		// Never let the string coercer turn a float into apparently exact input.
		$amount = $this
			->zxxShape('string', ['decimal', ...$this->validators])
			->strict()
			->prepare(static function (array $map): array {
				$input = $map[self::NEUTRAL_LOCALE] ?? null;

				if (is_int($input) || $input instanceof BigDecimal) {
					$map[self::NEUTRAL_LOCALE] = (string) $input;
				} elseif ($input === '') {
					$map[self::NEUTRAL_LOCALE] = null;
				}

				return $map;
			})
			->rule('min', new DecimalBound('min'))
			->rule('max', new DecimalBound('max'));
		$value = $shape->add('value', $amount);

		if (!$this->isRequired()) {
			$value->optional()->nullable();
		}

		$this->addMeta($shape);

		return $shape;
	}
}
