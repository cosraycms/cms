<?php

declare(strict_types=1);

namespace Cosray\Node\Diff;

use Cosray\Node\Essence;

/**
 * A block of a rich text document with its plain text and the tokens it
 * is compared by, an inline image a token of its own.
 *
 * @internal
 */
final readonly class Leaf
{
	/** Nodes whose blocks are flattened into the document. */
	private const array CONTAINERS = ['doc', 'bulletList', 'orderedList', 'listItem', 'blockquote'];

	/**
	 * @param list<string> $context
	 * @param list<string> $tokens
	 * @param string $key what tells it apart from any other block in any context
	 */
	public function __construct(
		public string $type,
		public ?int $level,
		public array $context,
		public string $text,
		public array $tokens,
		public string $key,
	) {}

	/**
	 * The blocks of a document in reading order.
	 *
	 * @param array<mixed> $node
	 * @param list<string> $context
	 * @return list<self>
	 */
	public static function all(array $node, array $context = []): array
	{
		$type = is_string($node['type'] ?? null) ? $node['type'] : '';

		if (!in_array($type, self::CONTAINERS, true)) {
			return [self::of($type, $node, $context)];
		}

		$inner = $type === 'doc' ? $context : [...$context, $type];
		$leaves = [];

		foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
			if (is_array($child)) {
				array_push($leaves, ...self::all($child, $inner));
			}
		}

		return $leaves;
	}

	/**
	 * @param array<mixed> $node
	 * @param list<string> $context
	 */
	private static function of(string $type, array $node, array $context): self
	{
		$images = [];
		$text = self::text($node, $images);
		$tokens = [];

		foreach (WordDiff::tokens($text) as $word) {
			$tokens[] = $word === WordDiff::OBJECT && $images !== [] ? WordDiff::OBJECT . array_shift($images) : $word;
		}

		$level = $node['attrs']['level'] ?? null;

		return new self(
			$type,
			$type === 'heading' && is_int($level) ? $level : null,
			$context,
			$text,
			$tokens,
			serialize([$context, Essence::of($node)]),
		);
	}

	/**
	 * @param array<mixed> $node
	 * @param list<string> $images the uids of the inline images met
	 */
	private static function text(array $node, array &$images): string
	{
		$text = '';

		foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
			if (!is_array($child)) {
				continue;
			}

			$text .= match ($child['type'] ?? null) {
				'text' => is_string($child['text'] ?? null) ? $child['text'] : '',
				'hardBreak' => "\n",
				'image' => self::image($child, $images),
				default => self::text($child, $images),
			};
		}

		return $text;
	}

	/**
	 * @param array<mixed> $node
	 * @param list<string> $images
	 */
	private static function image(array $node, array &$images): string
	{
		$uid = $node['attrs']['uid'] ?? null;
		$images[] = is_string($uid) ? $uid : '';

		return WordDiff::OBJECT;
	}
}
