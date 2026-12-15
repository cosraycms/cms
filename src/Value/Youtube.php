<?php

declare(strict_types=1);

namespace Cosray\Value;

use Override;

use function Cosray\escape;

class Youtube extends Value
{
	#[Override]
	public function __toString(): string
	{
		[$x, $y] = $this->ratio();
		$percent = number_format(($y / $x) * 100, 2, '.', '');
		$iframeStyle = 'position: absolute; top: 0; left: 0; width: 100%; height: 100%';

		return (
			'<div class="youtube-container">'
				. '<div style="position: relative; padding-top: '
				. $percent
				. '%">'
				. '<iframe class="youtube" style="'
				. $iframeStyle
				. '" '
				. 'src="https://www.youtube.com/embed/'
				. escape((string) $this->raw())
				. '" allowfullscreen></iframe>'
				. '</div></div>'
		);
	}

	#[Override]
	public function raw(): mixed
	{
		return $this->value();
	}

	/** @return ?array{id: string, ratio: string} */
	#[Override]
	public function json(): ?array
	{
		if (!$this->isset()) {
			return null;
		}

		[$x, $y] = $this->ratio();

		return ['id' => (string) $this->raw(), 'ratio' => "{$x}/{$y}"];
	}

	/** @return array{int, int} */
	private function ratio(): array
	{
		return [
			self::dimension($this->meta('aspectRatioX')) ?? 16,
			self::dimension($this->meta('aspectRatioY')) ?? 9,
		];
	}

	/** @internal The panel used to store whole dimensions as floats. */
	public static function dimension(mixed $value): ?int
	{
		if (is_float($value) && $value > 0 && $value < PHP_INT_MAX && floor($value) === $value) {
			return (int) $value;
		}

		if (is_string($value)) {
			$value = filter_var($value, FILTER_VALIDATE_INT);
		}

		return is_int($value) && $value > 0 ? $value : null;
	}

	#[Override]
	public function isset(): bool
	{
		return is_string($this->raw()) && $this->raw() !== '';
	}
}
