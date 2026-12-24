<?php

declare(strict_types=1);

namespace Cosray\Finder\Input;

use Celema\Quma\Database;
use Cosray\Exception\ParserException;
use Cosray\Finder\Literal;

readonly class Token
{
	/**
	 * @param list<string> $items The unquoted members of a list token, for
	 *                            outputs that cannot use the SQL tuple in
	 *                            `$lexeme` because they build their own literals.
	 */
	public function __construct(
		public TokenGroup $group,
		public TokenType $type,
		public int $position,
		public string $lexeme,
		private ?int $length = null,
		public array $items = [],
	) {
		// PostgreSQL text holds none, and PDO cuts a quoted value off there,
		// which would compare with a different value than the one given.
		if ($type === TokenType::String && str_contains($lexeme, "\0")) {
			throw new ParserException('A string must not contain a null byte.');
		}
	}

	/** @param array<Token> $list */
	public static function fromList(
		TokenGroup $group,
		TokenType $type,
		int $position,
		array $list,
		int $length,
		Database $db,
	): self {
		return new self(
			$group,
			$type,
			$position,
			self::transformList($list, $db),
			$length,
			array_values(array_map(static fn(Token $item): string => $item->lexeme, $list)),
		);
	}

	public function len(): int
	{
		return $this->length ?: strlen($this->lexeme);
	}

	/** @param array<Token> $list */
	private static function transformList(array $list, Database $db): string
	{
		$result = [];
		$type = null;

		foreach ($list as $item) {
			if ($type === null) {
				$type = $item->type;
			} else {
				if ($type !== $item->type) {
					throw new ParserException('Invalid query: mixed list item types');
				}
			}

			if ($type === TokenType::String || $type === TokenType::Number) {
				$result[] = Literal::quote($db, $item->lexeme);
			} else {
				throw new ParserException('Invalid query: token type not supported in list');
			}
		}

		return '(' . implode(', ', $result) . ')';
	}
}
