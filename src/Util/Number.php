<?php

declare(strict_types=1);

namespace Cosray\Util;

use Exception;
use NumberFormatter;

class Number
{
	/**
	 * Parses a number string to a computer processible string
	 * which works with floatval.
	 *
	 * This works for any kind of input, American or European style.
	 */
	public static function parseDecimal(string $value): string
	{
		$value = preg_replace('/\s/', '', $value) ?? $value;

		if (preg_match('/^[0-9.,]+$/', $value)) {
			$value = str_replace(',', '.', $value);

			// remove all dots but the last one
			return preg_replace('/\.(?=.*\.)/', '', $value) ?? $value;
		}

		throw new Exception('This is not a valid number');
	}

	/** A byte count in the largest fitting unit, formatted for the locale. */
	public static function bytes(int $bytes, string $locale): string
	{
		$units = ['B', 'KB', 'MB', 'GB', 'TB'];
		$size = (float) max(0, $bytes);
		$unit = 0;

		while ($size >= 1024 && $unit < (count($units) - 1)) {
			$size /= 1024;
			$unit++;
		}

		$formatter = new NumberFormatter($locale, NumberFormatter::DECIMAL);
		$digits = $unit === 0 ? 0 : 1;
		$formatter->setAttribute(NumberFormatter::MIN_FRACTION_DIGITS, $digits);
		$formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, $digits);
		$value = $formatter->format($size);

		return ($value === false ? (string) $size : $value) . ' ' . $units[$unit];
	}
}
