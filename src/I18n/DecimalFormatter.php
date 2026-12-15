<?php

declare(strict_types=1);

namespace Cosray\I18n;

use Brick\Math\BigDecimal;
use Cosray\Exception\RuntimeException;
use NumberFormatter;

/** Locale-aware formatting without passing the amount through Intl's float APIs. */
final class DecimalFormatter
{
	public static function format(
		BigDecimal $value,
		string $locale,
		?int $digits = null,
		?string $currency = null,
	): string {
		$style = $currency === null ? NumberFormatter::DECIMAL : NumberFormatter::CURRENCY;
		$formatter = new NumberFormatter($locale, $style);

		if ($currency !== null && !$formatter->setTextAttribute(NumberFormatter::CURRENCY_CODE, $currency)) {
			throw new RuntimeException('Could not set currency: ' . $formatter->getErrorMessage());
		}

		$digits ??= self::attribute($formatter, NumberFormatter::MIN_FRACTION_DIGITS);
		[$integer, $fraction] = array_pad(explode('.', $value->abs()->toString()), 2, '');
		$number = self::group($integer, $formatter, $currency !== null);
		$fraction = str_pad($fraction, $digits, '0');

		if ($fraction !== '') {
			$separator = $currency === null
				? NumberFormatter::DECIMAL_SEPARATOR_SYMBOL
				: NumberFormatter::MONETARY_SEPARATOR_SYMBOL;
			$number .= self::symbol($formatter, $separator) . $fraction;
		}

		// Let ICU place the sign, currency, spacing and direction marks around a
		// single integer, then replace just that digit with the exact amount.
		if (!$formatter->setAttribute(NumberFormatter::FRACTION_DIGITS, 0)) {
			throw new RuntimeException('Could not set number precision: ' . $formatter->getErrorMessage());
		}

		$template = self::integer($formatter, $value->isNegative() ? -1 : 1);
		$one = '1';

		if (self::symbol($formatter, NumberFormatter::ZERO_DIGIT_SYMBOL) !== '0') {
			$plain = new NumberFormatter($locale, NumberFormatter::DECIMAL);
			$glyphs = array_map(static fn(int $i): string => self::integer($plain, $i), range(0, 9));
			$one = $glyphs[1];
			$number = strtr($number, $glyphs);
		}

		$result = str_replace($one, $number, $template, $count);

		if ($count !== 1) {
			throw new RuntimeException("Unexpected number pattern for locale {$locale}");
		}

		return $result;
	}

	private static function group(string $integer, NumberFormatter $formatter, bool $currency): string
	{
		$size = self::attribute($formatter, NumberFormatter::GROUPING_SIZE);

		if ($size === 0 || strlen($integer) <= $size || !self::attribute($formatter, NumberFormatter::GROUPING_USED)) {
			return $integer;
		}

		// The rightmost group can be wider than all the others, e.g. 12,34,567.
		$rest = self::attribute($formatter, NumberFormatter::SECONDARY_GROUPING_SIZE) ?: $size;
		$separator = self::symbol(
			$formatter,
			$currency
				? NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL
				: NumberFormatter::GROUPING_SEPARATOR_SYMBOL,
		);
		$groups = [substr($integer, -$size)];

		for ($end = strlen($integer) - $size; $end > 0; $end -= $rest) {
			$groups[] = substr($integer, max(0, $end - $rest), min($end, $rest));
		}

		return implode($separator, array_reverse($groups));
	}

	private static function integer(NumberFormatter $formatter, int $integer): string
	{
		$value = $formatter->format($integer, NumberFormatter::TYPE_INT64);

		if ($value === false) {
			throw new RuntimeException('Integer formatting failed: ' . $formatter->getErrorMessage());
		}

		return $value;
	}

	private static function attribute(NumberFormatter $formatter, int $attribute): int
	{
		$value = $formatter->getAttribute($attribute);

		if (!is_int($value)) {
			throw new RuntimeException('Could not read numeric attribute: ' . $formatter->getErrorMessage());
		}

		return $value;
	}

	private static function symbol(NumberFormatter $formatter, int $symbol): string
	{
		$value = $formatter->getSymbol($symbol);

		if ($value === false) {
			throw new RuntimeException('Could not read numeric symbol: ' . $formatter->getErrorMessage());
		}

		return $value;
	}
}
