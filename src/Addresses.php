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

	/** The site's address for a path that belongs to no locale, null without `app.url`. */
	public function url(string $path = ''): ?string
	{
		$url = $this->context->config->app->url;

		return $url === null ? null : $this->base($url) . $path;
	}

	/**
	 * Every active path of a node as an absolute address, by locale id in the
	 * order of the node's paths. A locale whose address another locale
	 * already has is left out, as one address is one page.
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

		foreach ($paths as $id => $path) {
			if (!is_string($path) || $path === '') {
				continue;
			}

			$id = (string) $id;
			$address = $this->base($url, $locales->exists($id) ? $locales->get($id) : null) . $path;

			if (!in_array($address, $addresses, true)) {
				$addresses[$id] = $address;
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
