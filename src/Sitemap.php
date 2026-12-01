<?php

declare(strict_types=1);

namespace Cosray;

use Cosray\Node\Types;
use Cosray\Security\NodeAccess;
use DateTimeImmutable;
use Generator;

/**
 * The addresses a site offers search engines: every active path of the
 * published, visible nodes an anonymous visitor may read, of the routable
 * types whose `#[Route]` keeps `sitemap: true`, the default. They start
 * with `app.url` and `app.url_prefix`, never with a request's host. A
 * locale with domains of its own gets its first one in place of a host
 * that is not among them, as only they answer its paths in that locale.
 */
final readonly class Sitemap
{
	public function __construct(
		private Cms $cms,
		private Context $context,
		private Types $types,
		private NodeAccess $access,
	) {}

	/** The sitemap's own address; null without `app.url`, where the site has no sitemap. */
	public function url(): ?string
	{
		$url = $this->context->config->app->url;

		return $url === null ? null : $this->base($url) . '/sitemap.xml';
	}

	/** @return Generator<int, array{url: string, changed: DateTimeImmutable}> */
	public function entries(): Generator
	{
		$url = $this->context->config->app->url;
		$types = $this->types();

		if ($url === null || $types === []) {
			return;
		}

		$locales = $this->context->locales();
		$bases = [];
		$seen = [];

		foreach ($this->cms->nodes()->types(...$types)->order('uid') as $node) {
			if (!$this->access->serves(null, $node)) {
				continue;
			}

			$changed = new DateTimeImmutable((string) $node->meta('changed'));
			$paths = $node->meta('paths', []);

			foreach (is_array($paths) ? $paths : [] as $id => $path) {
				if (!is_string($path) || $path === '') {
					continue;
				}

				$id = (string) $id;
				$bases[$id] ??= $this->base($url, $locales->exists($id) ? $locales->get($id) : null);
				$address = $bases[$id] . $path;

				if (isset($seen[$address])) {
					continue;
				}

				$seen[$address] = true;

				yield ['url' => $address, 'changed' => $changed];
			}
		}
	}

	/** The absolute URL a locale's paths start from. */
	private function base(string $url, ?Locale $locale = null): string
	{
		$host = strtolower((string) parse_url($url, PHP_URL_HOST));

		if ($locale !== null && $locale->domains !== [] && !in_array($host, $locale->domains, true)) {
			$port = parse_url($url, PHP_URL_PORT);
			$url =
				(string) parse_url($url, PHP_URL_SCHEME)
				. '://'
				. $locale->domain()
				. (is_int($port) ? ":{$port}" : '')
				. rtrim((string) parse_url($url, PHP_URL_PATH), '/');
		}

		return $url . rtrim($this->context->config->app->urlPrefix, '/');
	}

	/** @return list<string> */
	private function types(): array
	{
		$handles = [];
		$tag = $this->context->container->tag(Bootstrap::NODE_TAG);

		foreach ($tag->entries() as $handle) {
			$class = $tag->entry($handle)->definition();

			if (is_string($class) && class_exists($class) && (bool) $this->types->get($class, 'sitemap', false)) {
				$handles[] = $handle;
			}
		}

		return $handles;
	}
}
