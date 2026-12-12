<?php

declare(strict_types=1);

namespace Cosray;

use Cosray\Node\Factory;
use Cosray\Node\Wrapper;

/**
 * The absolute addresses a site gives search engines, for the sitemap,
 * canonical links and language alternates. They start with `app.url` and
 * `app.url_prefix`, never with a request's host, so the same page has the
 * same address wherever it is named. A locale with domains of its own gets
 * its first one in place of a host that is not among them, as only they
 * answer its paths in that locale. Without `app.url` there are none.
 *
 * @api
 */
final readonly class Addresses
{
	public function __construct(
		private Context $context,
	) {}

	/**
	 * The site's address for a path below `app.url_prefix`, on the locale's
	 * domain if one is given; null without `app.url`.
	 */
	public function url(string $path = '', ?Locale $locale = null): ?string
	{
		$url = $this->context->config->app->url;

		return $url === null ? null : $this->base($url, $locale) . $path;
	}

	/**
	 * A node's absolute address in each configured locale that has one, by
	 * locale id in their order. A path belongs to one locale only, so a node
	 * often has none in the others. A locale with domains of its own answers
	 * its fallbacks' paths there in its own language, which makes the nearest
	 * of them its address. Without domains such a path shows the fallback's
	 * page, and the locale has no address.
	 *
	 * @return array<string, string>
	 */
	public function of(object $node): array
	{
		$url = $this->context->config->app->url;
		$paths = Factory::meta(Wrapper::unwrap($node), 'paths');

		if ($url === null || !is_array($paths)) {
			return [];
		}

		$locales = $this->context->locales();
		$addresses = [];

		// By id, as iterating the locales would end a loop over them that asks for a page's metadata.
		foreach ($locales->ids() as $current) {
			$locale = $locales->get($current);

			foreach ([$locale->id, ...($locale->domains === [] ? [] : $locale->fallbacks())] as $id) {
				$path = $paths[$id] ?? null;

				if (is_string($path) && $path !== '') {
					$addresses[$locale->id] = $this->base($url, $locale) . $path;

					break;
				}
			}
		}

		return $addresses;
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
}
