<?php

declare(strict_types=1);

namespace Cosray\Richtext;

use Cosray\LinkTarget;
use Cosray\References\Resolver;

use function Cosray\escape;

/**
 * Renders a richtext document to HTML. Reader-tolerant: unknown node
 * or mark types and dangling references degrade instead of crashing;
 * `notices()` reports what was skipped.
 */
final class Renderer
{
	/** @var list<string> */
	private array $notices = [];

	public function __construct(
		private readonly Resolver $resolver,
		private readonly string $imageSize = 'block',
		private readonly string $linkRel = LinkTarget::REL,
	) {}

	public function render(mixed $doc): string
	{
		$this->notices = [];

		if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
			return '';
		}

		return $this->children($doc['content'] ?? null);
	}

	/** The text of a document without its paragraphs, as for a caption. */
	public function inline(mixed $doc): string
	{
		$this->notices = [];

		if (!is_array($doc) || ($doc['type'] ?? null) !== 'doc') {
			return '';
		}

		$parts = [];

		foreach (is_array($doc['content'] ?? null) ? $doc['content'] : [] as $block) {
			if (is_array($block)) {
				$parts[] = $this->children($block['content'] ?? null);
			}
		}

		return implode(' ', $parts);
	}

	/** @return list<string> What the last render skipped or could not resolve. */
	public function notices(): array
	{
		return $this->notices;
	}

	private function children(mixed $content): string
	{
		if (!is_array($content)) {
			return '';
		}

		$html = '';

		foreach ($content as $child) {
			if (is_array($child)) {
				$html .= $this->node($child);
			}
		}

		return $html;
	}

	/** @param array<string, mixed> $node */
	private function node(array $node): string
	{
		$type = $node['type'] ?? null;

		if (!is_string($type)) {
			return '';
		}

		return match ($type) {
			'paragraph' => $this->tag(
				'p',
				$this->blockAttrs($node),
				$this->children($node['content'] ?? null),
			),
			'heading' => $this->heading($node),
			'bulletList' => $this->tag('ul', [], $this->items($node)),
			'orderedList' => $this->orderedList($node),
			'listItem' => $this->tag('li', [], $this->children($node['content'] ?? null)),
			'blockquote' => $this->tag('blockquote', [], $this->children($node['content'] ?? null)),
			'codeBlock' => '<pre><code>' . $this->children($node['content'] ?? null) . '</code></pre>',
			'horizontalRule' => $this->horizontalRule($node),
			'hardBreak' => '<br>',
			'text' => $this->text($node),
			'image' => $this->image($node),
			default => $this->skip("unknown node type '{$type}'"),
		};
	}

	/** @param array<string, mixed> $node */
	private function heading(array $node): string
	{
		$level = $node['attrs']['level'] ?? 1;
		$level = is_int($level) && $level >= 1 && $level <= 6 ? $level : 1;

		return $this->tag(
			"h{$level}",
			$this->alignAttrs($node),
			$this->children($node['content'] ?? null),
		);
	}

	/** @param array<string, mixed> $node */
	private function orderedList(array $node): string
	{
		$start = $node['attrs']['start'] ?? 1;
		$attrs = is_int($start) && $start !== 1 ? ['start' => (string) $start] : [];

		return $this->tag('ol', $attrs, $this->items($node));
	}

	/**
	 * A list's items, printed as Markdown prints them. A list is tight when
	 * each item holds one plain paragraph, followed by nested lists at most:
	 * its items then hold the paragraph's text without `<p>`. Any other item
	 * makes the list loose, so all its items keep their paragraphs and space
	 * alike. A nested list is decided on its own.
	 *
	 * @param array<string, mixed> $list
	 */
	private function items(array $list): string
	{
		$items = $list['content'] ?? null;

		if (!is_array($items) || !$this->tight($items)) {
			return $this->children($items);
		}

		$html = '';

		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$content = self::blocks($item);
			$paragraph = array_shift($content);
			$html .= $this->tag(
				'li',
				[],
				$this->children($paragraph['content'] ?? null) . $this->children($content),
			);
		}

		return $html;
	}

	/** @param array<mixed> $items */
	private function tight(array $items): bool
	{
		foreach ($items as $item) {
			if (!is_array($item)) {
				continue;
			}

			$content = self::blocks($item);
			$paragraph = array_shift($content);

			if (
				($item['type'] ?? null) !== 'listItem'
				|| ($paragraph['type'] ?? null) !== 'paragraph'
				|| $this->blockAttrs($paragraph) !== []
			) {
				return false;
			}

			foreach ($content as $block) {
				if (!in_array($block['type'] ?? null, ['bulletList', 'orderedList'], true)) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * @param array<mixed> $node
	 *
	 * @return list<array<mixed>>
	 */
	private static function blocks(array $node): array
	{
		$content = $node['content'] ?? null;

		return is_array($content) ? array_values(array_filter($content, is_array(...))) : [];
	}

	/** @param array<string, mixed> $node */
	private function horizontalRule(array $node): string
	{
		$class = $node['attrs']['class'] ?? null;

		return is_string($class) && $class !== ''
			? '<hr' . $this->attrString(['class' => $class]) . '>'
			: '<hr>';
	}

	/**
	 * @param array<string, mixed> $node
	 * @return array<string, string>
	 */
	private function blockAttrs(array $node): array
	{
		$attrs = [];
		$class = $node['attrs']['class'] ?? null;

		if (is_string($class) && $class !== '' && $class !== 'default') {
			$attrs['class'] = $class;
		}

		return array_merge($attrs, $this->alignAttrs($node));
	}

	/**
	 * @param array<string, mixed> $node
	 * @return array<string, string>
	 */
	private function alignAttrs(array $node): array
	{
		$align = $node['attrs']['align'] ?? null;

		if (is_string($align) && in_array($align, Spec::ALIGNMENTS, true)) {
			return ['style' => "text-align: {$align}"];
		}

		return [];
	}

	/** @param array<string, mixed> $node */
	private function text(array $node): string
	{
		$text = $node['text'] ?? null;

		if (!is_string($text) || $text === '') {
			return '';
		}

		$html = escape($text);
		$marks = [];

		foreach (is_array($node['marks'] ?? null) ? $node['marks'] : [] as $mark) {
			if (is_array($mark) && is_string($mark['type'] ?? null)) {
				$marks[$mark['type']] = $mark;
			}
		}

		foreach (array_reverse(Spec::MARK_ORDER) as $type) {
			if (isset($marks[$type])) {
				$html = $this->mark($marks[$type], $html);
				unset($marks[$type]);
			}
		}

		foreach (array_keys($marks) as $unknown) {
			$this->skip("unknown mark type '{$unknown}'");
		}

		return $html;
	}

	/** @param array<string, mixed> $mark */
	private function mark(array $mark, string $inner): string
	{
		return match ($mark['type']) {
			'bold' => "<strong>{$inner}</strong>",
			'italic' => "<em>{$inner}</em>",
			'underline' => "<u>{$inner}</u>",
			'strike' => "<s>{$inner}</s>",
			'code' => "<code>{$inner}</code>",
			'subscript' => "<sub>{$inner}</sub>",
			'superscript' => "<sup>{$inner}</sup>",
			'style' => $this->styleMark($mark, $inner),
			'link' => $this->link($mark, $inner),
			default => $inner,
		};
	}

	/** @param array<string, mixed> $mark */
	private function styleMark(array $mark, string $inner): string
	{
		$class = $mark['attrs']['class'] ?? null;

		if (!is_string($class) || $class === '') {
			return $inner;
		}

		return '<span' . $this->attrString(['class' => $class]) . ">{$inner}</span>";
	}

	/** @param array<string, mixed> $mark */
	private function link(array $mark, string $inner): string
	{
		$attrs = is_array($mark['attrs'] ?? null) ? $mark['attrs'] : [];
		$html = LinkTarget::attributes($attrs, $this->resolver, $this->linkRel);

		if ($html === null) {
			$problem = LinkTarget::problem($attrs);

			return ($problem === '' ? '' : $this->skip($problem)) . $inner;
		}

		return LinkTarget::anchor($html, $inner);
	}

	/** @param array<string, mixed> $node */
	private function image(array $node): string
	{
		$uid = $node['attrs']['uid'] ?? null;

		if (!is_string($uid) || $uid === '') {
			return '';
		}

		$asset = $this->resolver->asset($uid);

		if ($asset === null) {
			return $this->skip("unresolvable image '{$uid}'");
		}

		$src = $asset->resizable() ? $asset->sizePath($this->imageSize) : $asset->path();
		$meta = is_array($node['attrs']['meta'] ?? null) ? $node['attrs']['meta'] : [];
		$alt = $meta['alt'] ?? null;
		$title = $meta['title'] ?? null;

		if (!is_string($alt) || $alt === '') {
			$catalog = $asset->metaMap('alt');
			$alt = $catalog === null ? null : $this->resolver->localize($catalog);
		}

		[$width, $height] = $asset->resizable()
			? $asset->dimensions($asset->spec($this->imageSize))
			: $asset->dimensions();
		$attrs = [
			'src' => $src,
			'alt' => is_string($alt) ? $alt : '',
			...($width === null ? [] : ['width' => (string) $width, 'height' => (string) $height]),
			'loading' => 'lazy',
		];

		if (is_string($title) && $title !== '') {
			$attrs['title'] = $title;
		}

		return '<img' . $this->attrString($attrs) . '>';
	}

	/** @param array<string, string> $attrs */
	private function tag(string $name, array $attrs, string $inner): string
	{
		return "<{$name}" . $this->attrString($attrs) . ">{$inner}</{$name}>";
	}

	/** @param array<string, string> $attrs */
	private function attrString(array $attrs): string
	{
		$html = '';

		foreach ($attrs as $key => $value) {
			$html .= ' ' . $key . '="' . escape($value) . '"';
		}

		return $html;
	}

	private function skip(string $notice): string
	{
		$this->notices[] = $notice;

		return '';
	}
}
