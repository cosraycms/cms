<?php

declare(strict_types=1);

namespace Cosray\Controller;

use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Factory\Factory;
use Celema\Core\Response;
use Cosray\Context;
use Cosray\Sitemap as Entries;
use DateTimeInterface;
use XMLWriter;

/**
 * `/sitemap.xml` and `/robots.txt`. A file of either name in the public
 * directory wins. While `app.disallow_robots` is set, the NoIndex
 * middleware answers robots.txt before this controller does.
 */
final readonly class Sitemap
{
	public function __construct(
		private Factory $factory,
	) {}

	public function sitemap(Context $context, Entries $entries): Response
	{
		$file = $this->publicFile($context, 'sitemap.xml');

		if ($file !== null) {
			return $file;
		}

		$base = $this->base($context);

		if ($base === null || $context->config->app->disallowRobots) {
			throw new HttpNotFound($context->httpRequest());
		}

		$xml = new XMLWriter();
		$xml->openMemory();
		$xml->startDocument('1.0', 'UTF-8');
		$xml->startElement('urlset');
		$xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

		foreach ($entries->entries() as $entry) {
			$xml->startElement('url');
			$xml->writeElement('loc', $base . $entry['path']);
			$xml->writeElement('lastmod', $entry['changed']->format(DateTimeInterface::W3C));
			$xml->endElement();
		}

		$xml->endElement();
		$xml->endDocument();

		return Response::create($this->factory)
			->header('Content-Type', 'application/xml; charset=utf-8')
			->body($xml->outputMemory());
	}

	public function robots(Context $context): Response
	{
		$file = $this->publicFile($context, 'robots.txt');

		if ($file !== null) {
			return $file;
		}

		$base = $this->base($context);
		$robots = "User-agent: *\nDisallow:\n";

		if ($base !== null) {
			$robots .= "\nSitemap: {$base}/sitemap.xml\n";
		}

		return Response::create($this->factory)
			->header('Content-Type', 'text/plain; charset=utf-8')
			->body($robots);
	}

	/** The absolute URL paths start from; `app.url` alone, never a request's host. */
	private function base(Context $context): ?string
	{
		$url = $context->config->app->url;

		if ($url === null || $url === '') {
			return null;
		}

		return rtrim($url, '/') . rtrim($context->config->app->urlPrefix, '/');
	}

	private function publicFile(Context $context, string $name): ?Response
	{
		$file = rtrim($context->config->path->public, '/') . '/' . $name;

		return is_file($file) ? Response::create($this->factory)->file($file) : null;
	}
}
