<?php

declare(strict_types=1);

namespace Cosray\Richtext;

/**
 * The format envelope of stored richtext values. In node content the
 * envelope keys (`format`, `version`) live on the field or block
 * object next to `value`; a value without them is not read as richtext.
 */
final class Envelope
{
	public const string FORMAT = 'cosray-richtext';
	public const int VERSION = 1;

	/** @param array<string, mixed> $data A field or block data array. */
	public static function isStructured(array $data): bool
	{
		return ($data['format'] ?? null) === self::FORMAT;
	}
}
