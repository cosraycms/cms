<?php

declare(strict_types=1);

namespace Cosray\Finder\Output;

use Cosray\Context;
use Cosray\Finder\Input\Token;
use Cosray\Finder\Literal;
use Override;

final readonly class Exists extends Expression implements Output
{
	public function __construct(
		#[\SensitiveParameter]
		private Token $token,
		private Context $context,
	) {}

	#[Override]
	public function get(): string
	{
		if ($this->token->lexeme === '') {
			throw new ParserOutputException($this->token, 'Invalid field name in exists condition.');
		}

		// PDO reads a bare `?` as a positional parameter; `??` is its escape.
		return 'n.content @?? '
			. Literal::quote(
				$this->context->db,
				'$.' . $this->fieldPath($this->token->lexeme),
			);
	}

	private function fieldPath(string $field): string
	{
		$parts = explode('.', $field);

		foreach ($parts as $part) {
			if ($part === '') {
				throw new ParserOutputException($this->token, 'Invalid field name in exists condition.');
			}
		}

		if (count($parts) === 1) {
			return $this->keys($parts[0], 'value', '*');
		}

		if (count($parts) === 2) {
			return $this->keys(
				$parts[0],
				'value',
				$parts[1] === '?' ? $this->context->localeId() : $parts[1],
			);
		}

		if (in_array('?', $parts, true)) {
			throw new ParserOutputException(
				$this->token,
				'The questionmark is allowed after the first dot only.',
			);
		}

		return $this->keys(...$parts);
	}

	/** Quoted, as a bare key must not hold a dash, which locale ids do. */
	private function keys(string ...$keys): string
	{
		return implode('.', array_map(
			fn(string $key): string => $key === '*' ? $key : $this->jsonString($key),
			$keys,
		));
	}
}
