<?php

declare(strict_types=1);

namespace Cosray\Field;

use Celema\Sire\Shape;
use Cosray\Validation\Shapes;
use Cosray\Value\Text as TextValue;
use Override;

class Text extends Field implements Capability\Translatable, Capability\Placeholdable, Capability\Searchable
{
	use Capability\IsSearchable;
	use Capability\IsTranslatable;
	use Capability\IsPlaceholdable;

	#[Override]
	public function value(): TextValue
	{
		return new TextValue($this->owner, $this, $this->valueContext);
	}

	#[Override]
	public function structure(mixed $value = null): array
	{
		return $this->getTranslatableStructure('text', $value);
	}

	#[Override]
	public function shape(): Shape
	{
		$shape = Shapes::create();
		$this->addType($shape);

		if ($this->isTranslatable()) {
			$value = $shape->add('value', $this->localeShape('string'))->rules(...$this->validators);
		} else {
			$value = $shape->add('value', $this->zxxShape('string', $this->validators));
		}

		if (!$this->isRequired()) {
			$value->optional()->nullable();
		}

		$this->addMeta($shape);

		return $shape;
	}
}
