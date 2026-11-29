<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Field;

use Cosray\Field\Number;
use Cosray\Value\Number as NumberValue;
use Override;

/** A site's own field: a number its value prints in its own words. */
class TestGrade extends Number
{
	#[Override]
	public function value(): NumberValue
	{
		return new class($this->owner, $this, $this->valueContext) extends NumberValue {
			#[Override]
			public function __toString(): string
			{
				return $this->value === null ? '' : "Grade {$this->value}";
			}
		};
	}
}
