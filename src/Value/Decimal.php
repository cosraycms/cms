<?php

declare(strict_types=1);

namespace Cosray\Value;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\NumberFormatException;
use Brick\Math\NumberSyntax;
use Cosray\Field\Field;
use Cosray\Field\Owner;
use Cosray\I18n\DecimalFormatter;
use Override;

class Decimal extends Value
{
	public readonly ?BigDecimal $value;

	public function __construct(Owner $owner, Field $field, ValueContext $context)
	{
		parent::__construct($owner, $field, $context);

		$this->value = self::parse($this->value());
	}

	/** @internal The same grammar and expansion limit apply to input and stored values. */
	public static function parse(mixed $value): ?BigDecimal
	{
		if ($value instanceof BigDecimal) {
			return $value;
		}

		if (is_int($value)) {
			return BigDecimal::of($value);
		}

		if (!is_string($value)) {
			return null;
		}

		try {
			// Bound the expanded form too: a short exponent can describe gigabytes of digits.
			return BigDecimal::parse(trim($value, " \t\n\r\v\f"), NumberSyntax::SCIENTIFIC, maxDigits: 10_000);
		} catch (NumberFormatException) {
			return null;
		}
	}

	#[Override]
	public function __toString(): string
	{
		return $this->value?->toString() ?? '';
	}

	#[Override]
	public function raw(): ?BigDecimal
	{
		return $this->value;
	}

	#[Override]
	public function isset(): bool
	{
		return $this->value !== null;
	}

	#[Override]
	public function json(): ?string
	{
		return $this->value?->toString();
	}

	/** Pad to at least $digits fractional digits without rounding. */
	public function localize(?int $digits = 2, ?string $locale = null): string
	{
		return $this->value === null
			? ''
			: DecimalFormatter::format($this->value, $locale ?: $this->locale->id, $digits);
	}

	/** Pass null for the currency's default minimum number of fractional digits. */
	public function currency(string $currency, ?int $digits = 2, ?string $locale = null): string
	{
		return $this->value === null
			? ''
			: DecimalFormatter::format($this->value, $locale ?: $this->locale->id, $digits, $currency);
	}
}
