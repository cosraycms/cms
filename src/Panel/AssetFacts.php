<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Cosray\Assets\Asset;
use Cosray\Util\Number;

/** How the panel states an asset's file facts: size, extension, dimensions. */
final class AssetFacts
{
	/** Up to five characters of the filename's extension, upper case. */
	public static function extension(string $filename): string
	{
		$dot = strrpos($filename, '.');

		return $dot === false ? '' : strtoupper(substr($filename, $dot + 1, 5));
	}

	/**
	 * The one-line fact row under an asset name: pixel dimensions when
	 * known, otherwise the extension, then the size, as in
	 * "2400 × 1600 px · 842 KB".
	 */
	public static function line(Asset $asset, string $locale): string
	{
		$parts = [];

		if ($asset->width && $asset->height) {
			$parts[] = "{$asset->width} × {$asset->height} px";
		} elseif (self::extension($asset->filename) !== '') {
			$parts[] = self::extension($asset->filename);
		}

		if ($asset->bytes !== null) {
			$parts[] = Number::bytes($asset->bytes, $locale);
		}

		return implode(' · ', $parts);
	}
}
