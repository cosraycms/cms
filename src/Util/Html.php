<?php

declare(strict_types=1);

namespace Cosray\Util;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class Html
{
	/** Elements without an end tag. */
	private const array VOID = [
		'area',
		'base',
		'br',
		'col',
		'embed',
		'hr',
		'img',
		'input',
		'link',
		'meta',
		'source',
		'track',
		'wbr',
	];

	/**
	 * The first `$limit` words, with the ellipsis when there are more. A word
	 * is what stands between spaces and holds a letter or a number, so the cut
	 * never falls inside a word, a tag or an entity.
	 *
	 * @param array<string>|string $allowedtags
	 */
	public static function excerpt(
		string $html,
		int $limit = 30,
		array|string $allowedtags = '',
		string $ellipsis = '…',
	): string {
		// Rendered rich text has no whitespace between blocks; without it, their words run together.
		$spaced = (string) preg_replace(
			'~</(?:address|blockquote|dd|div|dt|figcaption|h[1-6]|li|p|pre|td|th)>|<br\s*/?>~i',
			'$0 ',
			$html,
		);
		$result = trim((string) preg_replace('/\s+/', ' ', strip_tags($spaced, $allowedtags)));
		$chunks = [];
		preg_match_all('/(?:<[^>]*>|[^ ])++/', $result, $chunks, PREG_OFFSET_CAPTURE);
		$words = 0;

		foreach ($chunks[0] as [$chunk, $offset]) {
			$text = html_entity_decode(strip_tags($chunk));

			if (preg_match('/[\p{L}\p{N}]/u', $text) !== 1) {
				continue;
			}

			if (++$words > $limit) {
				$result = substr($result, 0, $offset) . $ellipsis;

				break;
			}
		}

		return self::balanceTags($result);
	}

	/** Closes the elements the text leaves open. */
	public static function balanceTags(string $text): string
	{
		$tags = [];
		preg_match_all('~<(/?)([a-z][a-z0-9-]*)[^>]*>~i', $text, $tags, PREG_SET_ORDER);
		$open = [];

		foreach ($tags as [, $slash, $name]) {
			$name = strtolower($name);

			if (in_array($name, self::VOID, true)) {
				continue;
			}

			if ($slash === '') {
				$open[] = $name;

				continue;
			}

			$last = array_find_key(array_reverse($open, true), static fn(string $tag): bool => $tag === $name);

			if ($last !== null) {
				array_splice($open, $last);
			}
		}

		foreach (array_reverse($open) as $name) {
			$text .= "</{$name}>";
		}

		return $text;
	}

	public static function sanitize(
		string $html,
		?HtmlSanitizerConfig $config = null,
		bool $removeEmptyLines = true,
	): string {
		$config = $config ?: new HtmlSanitizerConfig()
			// Allow "safe" elements and attributes. All scripts will be removed
			// as well as other dangerous behaviors like CSS injection
			->allowStaticElements()
			->allowLinkSchemes(['http', 'https', 'mailto'])
			->allowRelativeLinks();
		$sanitizer = new HtmlSanitizer($config);
		$result = $sanitizer->sanitize($html);

		// also remove empty lines
		return $removeEmptyLines
			? preg_replace("/(^[\r\n]*|[\r\n]+)[\\s\t]*[\r\n]+/", PHP_EOL, $result) ?? $result
			: $result;
	}
}
