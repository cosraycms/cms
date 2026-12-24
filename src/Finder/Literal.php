<?php

declare(strict_types=1);

namespace Cosray\Finder;

use Celema\Quma\Database;
use Celema\Quma\Delimiters;

/** Quotes the values the finder writes into its SQL. */
final class Literal
{
	/**
	 * The SQL is printed into a template, and Quma replaces its static
	 * placeholders afterwards, inside string literals too. A value that
	 * holds their opening is split there: SQL reads string literals with
	 * only a line break between them as one.
	 */
	public static function quote(Database $db, #[\SensitiveParameter] string $value): string
	{
		$open = Delimiters::COMMENT_OPEN;

		return str_replace($open, $open[0] . "'\n'" . substr($open, 1), $db->quote($value));
	}
}
