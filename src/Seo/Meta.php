<?php

declare(strict_types=1);

namespace Cosray\Seo;

use Cosray\Markup;

use function Cosray\escape;

/**
 * A page's entry for search engines and link previews in one locale, as
 * [Resolver] works it out. The `with…()` methods return a changed copy, for
 * a node's `Contract\Seo` and for layouts that add site-wide data.
 *
 * @api
 */
final readonly class Meta
{
	/**
	 * @param string $locale the locale id the entry is for
	 * @param string $title the document title, complete with the site's name where it belongs
	 * @param string $site the site's name, `app.title`
	 * @param array<string, string> $alternates address by `hreflang` value, `x-default` included
	 * @param list<string> $robots directives such as `noindex`
	 * @param list<array<string, mixed>> $data schema.org objects, rendered as JSON-LD
	 */
	public function __construct(
		public string $locale,
		public string $title,
		public string $site,
		public ?string $description = null,
		public ?string $canonical = null,
		public array $alternates = [],
		public array $robots = [],
		public ?string $image = null,
		public array $data = [],
	) {}

	public function withTitle(string $title): self
	{
		return clone($this, ['title' => $title]);
	}

	public function withDescription(?string $description): self
	{
		return clone($this, ['description' => $description]);
	}

	/** Another canonical address, such as a listing's first page for the pages after it. */
	public function withCanonical(?string $canonical): self
	{
		return clone($this, ['canonical' => $canonical]);
	}

	/** @param array<string, string> $alternates */
	public function withAlternates(array $alternates): self
	{
		return clone($this, ['alternates' => $alternates]);
	}

	/** @param list<string> $robots */
	public function withRobots(array $robots): self
	{
		return clone($this, ['robots' => $robots]);
	}

	public function withImage(?string $image): self
	{
		return clone($this, ['image' => $image]);
	}

	/**
	 * Adds schema.org objects. `@context` defaults to `https://schema.org`.
	 *
	 * @param array<string, mixed> ...$objects
	 */
	public function withData(array ...$objects): self
	{
		$data = $this->data;

		foreach ($objects as $object) {
			$data[] = ['@context' => 'https://schema.org', ...$object];
		}

		return clone($this, ['data' => $data]);
	}

	/** The noindex directive is set, so search engines leave the page out. */
	public function noindex(): bool
	{
		return in_array('noindex', $this->robots, true);
	}

	/**
	 * The tags of the document's head: title, description, canonical,
	 * alternates, robots, Open Graph and JSON-LD.
	 */
	public function head(): Markup
	{
		$tags = ['<title>' . escape($this->title) . '</title>'];

		if ($this->description !== null) {
			$tags[] = self::meta('name', 'description', $this->description);
		}

		if ($this->robots !== []) {
			$tags[] = self::meta('name', 'robots', implode(', ', $this->robots));
		}

		if ($this->canonical !== null) {
			$tags[] = '<link rel="canonical" href="' . escape($this->canonical) . '">';
		}

		foreach ($this->alternates as $hreflang => $address) {
			$tags[] = '<link rel="alternate" hreflang="' . escape($hreflang) . '" href="' . escape($address) . '">';
		}

		$tags[] = self::meta('property', 'og:type', 'website');
		$tags[] = self::meta('property', 'og:site_name', $this->site);
		$tags[] = self::meta('property', 'og:title', $this->title);

		if ($this->description !== null) {
			$tags[] = self::meta('property', 'og:description', $this->description);
		}

		if ($this->canonical !== null) {
			$tags[] = self::meta('property', 'og:url', $this->canonical);
		}

		if ($this->image !== null) {
			$tags[] = self::meta('property', 'og:image', $this->image);
		}

		foreach ($this->data as $object) {
			// JSON_HEX_TAG keeps text in the data from closing the script element.
			$json = json_encode(
				$object,
				JSON_HEX_TAG | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
			);
			$tags[] = '<script type="application/ld+json">' . $json . '</script>';
		}

		return new Markup(implode("\n", $tags) . "\n");
	}

	/** @return array<string, mixed> */
	public function array(): array
	{
		return get_object_vars($this);
	}

	private static function meta(string $attribute, string $name, string $content): string
	{
		return '<meta ' . $attribute . '="' . $name . '" content="' . escape($content) . '">';
	}
}
