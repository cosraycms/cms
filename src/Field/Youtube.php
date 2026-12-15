<?php

declare(strict_types=1);

namespace Cosray\Field;

use Celema\Sire\Shape;
use Cosray\Validation\Shapes;
use Cosray\Value\Youtube as YoutubeValue;
use Override;

class Youtube extends Field implements Capability\Translatable, Capability\Limitable, Capability\Placeholdable
{
	use Capability\IsTranslatable;
	use Capability\IsLimitable;
	use Capability\IsPlaceholdable;

	/** A video id, not a URL: the value is spliced into the embed `src`. */
	private const string ID_RULE = 'regex:/^[A-Za-z0-9_-]{1,64}$/';

	#[Override]
	public function control(): Control
	{
		return Control::youtube();
	}

	#[Override]
	public function metaControl(): ?Control
	{
		return Control::group([
			[
				'key' => 'aspectRatioX',
				'label' => __('youtube:aspect-ratio-x'),
				'control' => Control::number(step: 1, min: 1),
				'width' => 50,
			],
			[
				'key' => 'aspectRatioY',
				'label' => __('youtube:aspect-ratio-y'),
				'control' => Control::number(step: 1, min: 1),
				'width' => 50,
			],
		]);
	}

	#[Override]
	public function value(): YoutubeValue
	{
		return new YoutubeValue($this->owner, $this, $this->valueContext);
	}

	#[Override]
	public function structure(mixed $value = null): array
	{
		$result = $this->getTranslatableStructure('youtube', $value);
		$result['meta']['aspectRatioX'] = [self::NEUTRAL_LOCALE => 16];
		$result['meta']['aspectRatioY'] = [self::NEUTRAL_LOCALE => 9];

		return $result;
	}

	#[Override]
	protected function metaShape(): Shape
	{
		$shape = parent::metaShape();
		$dimension = Shapes::create();

		foreach ([self::NEUTRAL_LOCALE, ...$this->owner->locales()->ids()] as $locale) {
			$dimension
				->add($locale, 'int')
				->prepare(static fn(mixed $value): mixed => YoutubeValue::dimension($value) ?? $value)
				->rules('min:1')
				->optional()
				->nullable();
		}

		$shape->add('aspectRatioX', $dimension)->optional()->nullable();
		$shape->add('aspectRatioY', $dimension)->optional()->nullable();

		return $shape;
	}

	#[Override]
	public function shape(): Shape
	{
		$shape = Shapes::create();
		$this->addType($shape);

		if ($this->isTranslatable()) {
			$value = $shape->add('value', $this->localeShape('string', [self::ID_RULE]))->rules(...$this->validators);
		} else {
			$value = $shape->add('value', $this->zxxShape('string', [self::ID_RULE, ...$this->validators]));
		}

		if (!$this->isRequired()) {
			$value->optional()->nullable();
		}

		$this->addMeta($shape);

		return $shape;
	}
}
