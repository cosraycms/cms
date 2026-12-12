<?php

declare(strict_types=1);

namespace Cosray\Seo;

use Cosray\Addresses;
use Cosray\Block\Heading;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Contract\Seo;
use Cosray\Field\Definitions;
use Cosray\Field\Field;
use Cosray\Locale;
use Cosray\Node\Factory;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Text\Pointer;
use Cosray\Text\Text;
use Cosray\Text\Texts;
use Cosray\Title\Resolver as Titles;
use Cosray\Value\Image;
use Cosray\Value\Images;

/**
 * Works out a page's entry for search engines from the node's SEO fields
 * ([SeoFields], or fields of the same names), with fallbacks for what they
 * leave empty, and lets a node implementing `Contract\Seo` change it.
 *
 * A node counts as translated in a locale when it has text of its own
 * there. An address in a locale it is not translated in shows another
 * language's text, so it is no page of its own for search engines: its
 * canonical names the address the text comes from, it names no alternates,
 * and neither the other addresses' alternates nor the sitemap list it.
 *
 * It checks no permissions: callers render nodes they may serve.
 *
 * @api
 */
final class Resolver
{
	/** Shorter texts, such as a greeting, make a poor description. */
	private const int SUMMARY_MIN = 50;

	private const int SUMMARY_MAX = 160;

	/** Tags that sites put into text fields they print unescaped; other angle brackets are text. */
	private const string BREAKS = '~<(?:br|/?(?:div|h[1-6]|li|ol|p|ul))(?:\s+[a-z-]+=[^<>]*)?\s*/?>~i';

	private const string INLINE = '~</?(?:a|b|em|i|small|span|strong|sub|sup|u|wbr)(?:\s+[a-z-]+=[^<>]*)?\s*/?>~i';

	private readonly Texts $texts;
	private readonly Titles $titles;
	private readonly Addresses $addresses;

	public function __construct(
		private readonly Context $context,
		Cms $cms,
		Types $types,
	) {
		$this->texts = new Texts($context, $cms, $types);
		$this->titles = new Titles($types);
		$this->addresses = new Addresses($context);
	}

	/**
	 * The entry of a node in a locale, the current one by default. Without a
	 * node, as on an error page, the title is the site's name and search
	 * engines are asked to leave the page out.
	 */
	public function meta(?object $node, ?Locale $locale = null): Meta
	{
		$current = $this->context->locale();
		$locale ??= $current;

		if ($locale->id !== $current->id) {
			return $this->context->withLocale($locale, fn(): Meta => $this->meta($node, $locale));
		}

		$site = $this->context->config->app->title;

		if ($node === null) {
			return new Meta($locale->id, $site, $site, robots: ['noindex']);
		}

		$node = Wrapper::unwrap($node);
		$texts = $this->texts->node($node);
		$addresses = $this->addresses->of($node);
		$indexed = $this->translated($addresses, $texts);
		$address = $addresses[$locale->id] ?? null;
		$title = self::unformatted($this->titles->resolve($node));

		$meta = new Meta(
			locale: $locale->id,
			title: $this->own($node, 'seoTitle', $locale) ?? $this->title($node, $title, $site),
			site: $site,
			description: $this->own($node, 'seoDescription', $locale) ?? $this->summary($node, $texts, $title, $locale),
			canonical: $this->canonical($indexed, $locale) ?? $address,
			// Alternates have to name the page they stand on.
			alternates: in_array($address, $indexed, true) ? $this->alternates($indexed) : [],
			robots: $this->noindex($node) ? ['noindex'] : [],
			image: $this->image($node, $locale),
		);
		$meta = $node instanceof Seo ? $node->seo($meta) : $meta;

		if ($meta->noindex()) {
			$meta = $meta->withAlternates([]);
		}

		// The configured image comes last, so a node can offer a picture of its own first.
		return $meta->image === null ? $meta->withImage($this->fallbackImage($locale)) : $meta;
	}

	/**
	 * The addresses search engines should list a node under, by locale id:
	 * those of the locales it is translated in, none when it is noindex.
	 *
	 * @return array<string, string>
	 */
	public function indexed(object $node): array
	{
		$node = Wrapper::unwrap($node);

		if ($this->noindex($node)) {
			return [];
		}

		return $this->translated($this->addresses->of($node), $this->texts->node($node));
	}

	/**
	 * `hreflang` alternates for the indexed addresses of configured locales,
	 * in their order, plus `x-default`, the default locale's address. Empty
	 * for fewer than two, as one address has no alternates.
	 *
	 * @param array<string, string> $indexed
	 * @return array<string, string>
	 */
	public function alternates(array $indexed): array
	{
		$alternates = [];

		foreach ($this->context->locales()->ids() as $id) {
			if (isset($indexed[$id])) {
				$alternates[$id] = $indexed[$id];
			}
		}

		if (count($alternates) < 2) {
			return [];
		}

		$default = $this->context->locales()->getDefault()->id;

		return [...$alternates, 'x-default' => $alternates[$default] ?? $alternates[array_key_first($alternates)]];
	}

	/**
	 * The addresses of the locales with text of their own, each once.
	 *
	 * @param array<string, string> $addresses
	 * @param list<Text> $texts
	 * @return array<string, string>
	 */
	private function translated(array $addresses, array $texts): array
	{
		$locales = array_values(array_unique(array_filter(
			array_map(static fn(Text $text): string => $text->locale, $texts),
			static fn(string $locale): bool => $locale !== Field::NEUTRAL_LOCALE,
		)));

		// A node without text of any locale has nothing to translate.
		if ($locales !== []) {
			$addresses = array_intersect_key($addresses, array_flip($locales));
		}

		// Locales sharing a domain can share an address; the first is the one it answers in.
		return array_unique($addresses);
	}

	/** @param array<string, string> $indexed */
	private function canonical(array $indexed, Locale $locale): ?string
	{
		foreach ([$locale->id, ...$locale->fallbacks()] as $id) {
			if (isset($indexed[$id])) {
				return $indexed[$id];
			}
		}

		return null;
	}

	private function title(object $node, string $title, string $site): string
	{
		// A home page's title, such as "Home", says nothing; the site's name does.
		if ($title === '' || $this->home($node)) {
			return $site;
		}

		$template = $this->context->config->seo->title;

		return strtr($template, ['{title}' => $title, '{site}' => $site]);
	}

	/**
	 * The first paragraph of the node's own text in the locale that reads as
	 * a summary, cut to a description's length.
	 *
	 * @param list<Text> $texts
	 */
	private function summary(object $node, array $texts, string $title, Locale $locale): ?string
	{
		$content = self::map(Factory::meta($node, 'content'));

		foreach ($texts as $text) {
			if (
				!in_array($text->locale, [$locale->id, Field::NEUTRAL_LOCALE], true)
				|| in_array($text->field, ['seoTitle', 'seoDescription'], true)
			) {
				continue;
			}

			$unit = Pointer::get($content, $text->pointer)['value'];

			if (is_array($unit) && ($unit['type'] ?? null) === 'heading' || self::inHeading($content, $text->pointer)) {
				continue;
			}

			// Rich text reads as plain text already; a text field may hold markup.
			$value = is_array($unit) ? self::normalized($text->value) : self::unformatted($text->value);

			if (mb_strlen($value) < self::SUMMARY_MIN || $value === $title) {
				continue;
			}

			return self::shorten($value);
		}

		return null;
	}

	/** A field's own value in the locale, without falling back to another one. */
	private function own(object $node, string $field, Locale $locale): ?string
	{
		$value = self::map(Factory::meta($node, 'content'))[$field]['value'] ?? null;

		if (!is_array($value)) {
			return null;
		}

		$own = $value[$locale->id] ?? $value[Field::NEUTRAL_LOCALE] ?? null;
		$own = is_string($own) ? self::normalized($own) : '';

		return $own === '' ? null : $own;
	}

	private function noindex(object $node): bool
	{
		$value = self::map(Factory::meta($node, 'content'))['seoNoindex']['value'] ?? null;

		return is_array($value) && ($value[Field::NEUTRAL_LOCALE] ?? null) === true;
	}

	/** The editor's preview image. */
	private function image(object $node, Locale $locale): ?string
	{
		if (Definitions::for($node::class)->field('seoImage') === null) {
			return null;
		}

		$image = Factory::fieldFor($node, 'seoImage')->value();
		$image = $image instanceof Images && $image->isset() ? $image->first() : $image;
		$path = $image instanceof Image && $image->isset() ? $image->size('social')->publicPath() : '';

		// An image whose asset is gone has no path.
		return $path === '' ? null : $this->absolute(substr($path, strlen($this->prefix())), $locale);
	}

	/** `seo.image`, absolute. */
	private function fallbackImage(Locale $locale): ?string
	{
		$fallback = $this->context->config->seo->image;

		if ($fallback === null || preg_match('~^https?://~i', $fallback) === 1) {
			return $fallback;
		}

		return $this->absolute('/' . ltrim($fallback, '/'), $locale);
	}

	/**
	 * The absolute URL link previews need for a path below `app.url_prefix`:
	 * the page's own host, whatever host a request named. Without `app.url`
	 * the request's host has to do, and a command has none.
	 */
	private function absolute(string $path, Locale $locale): ?string
	{
		$origin = $this->context->origin();

		return $this->addresses->url($path, $locale) ?? ($origin === '' ? null : $origin . $this->prefix() . $path);
	}

	private function prefix(): string
	{
		return rtrim($this->context->config->app->urlPrefix, '/');
	}

	/**
	 * The node is the site's home page: the one at `/`, or at the URL prefix
	 * alone of a locale that is told apart by it, such as `/en`.
	 */
	private function home(object $node): bool
	{
		$paths = self::map(Factory::meta($node, 'paths'));

		if (in_array('/', $paths, true)) {
			return true;
		}

		$locales = $this->context->locales();

		return array_any($locales->ids(), static function (string $id) use ($locales, $paths): bool {
			$locale = $locales->get($id);

			return $locale->domains === [] && ($paths[$id] ?? null) === "/{$locale->urlPrefix}";
		});
	}

	/**
	 * The pointer leads into a heading block, whose text is stored as that of any text field.
	 *
	 * @param array<mixed> $content
	 */
	private static function inHeading(array $content, string $pointer): bool
	{
		$fields = strrpos($pointer, '/fields/');
		$row = $fields === false ? null : Pointer::get($content, substr($pointer, 0, $fields))['value'];
		$type = is_array($row) ? $row['type'] ?? null : null;

		return is_string($type) && is_a($type, Heading::class, true);
	}

	/** The text of a field that may hold formatting markup for a template to print unescaped. */
	private static function unformatted(string $text): string
	{
		$text = (string) preg_replace([self::BREAKS, self::INLINE], [' ', ''], $text);

		return self::normalized(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
	}

	private static function normalized(string $text): string
	{
		return trim((string) preg_replace('/\s+/u', ' ', $text));
	}

	private static function shorten(string $text): string
	{
		if (mb_strlen($text) <= self::SUMMARY_MAX) {
			return $text;
		}

		$cut = mb_substr($text, 0, self::SUMMARY_MAX);
		$space = mb_strrpos($cut, ' ');

		if ($space !== false && $space > (self::SUMMARY_MAX / 2)) {
			$cut = mb_substr($cut, 0, $space);
		}

		return mb_rtrim($cut, ' ,;:-–—') . '…';
	}

	/** @return array<mixed> */
	private static function map(mixed $value): array
	{
		if (is_string($value)) {
			$value = json_decode($value, true);
		}

		return is_array($value) ? $value : [];
	}
}
