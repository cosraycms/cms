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
 * directory wins, except while `app.disallow_robots` is set: then there is
 * no sitemap, and the NoIndex middleware answers robots.txt before this
 * controller does.
 */
final readonly class Sitemap
{
	public function __construct(
		private Factory $factory,
	) {}

	public function sitemap(Context $context, Entries $entries): Response
	{
		if ($context->config->app->disallowRobots) {
			throw new HttpNotFound($context->httpRequest());
		}

		$file = $this->publicFile($context, 'sitemap.xml');

		if ($file !== null) {
			return $file;
		}

		if ($entries->url() === null) {
			throw new HttpNotFound($context->httpRequest());
		}

		$xml = new XMLWriter();
		$xml->openMemory();
		$xml->startDocument('1.0', 'UTF-8');
		$xml->startElement('urlset');
		$xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');
		$xml->writeAttribute('xmlns:xhtml', 'http://www.w3.org/1999/xhtml');

		foreach ($entries->entries() as $entry) {
			$xml->startElement('url');
			$xml->writeElement('loc', $entry['url']);
			$xml->writeElement('lastmod', $entry['changed']->format(DateTimeInterface::W3C));

			foreach ($entry['alternates'] as $hreflang => $address) {
				$xml->startElement('xhtml:link');
				$xml->writeAttribute('rel', 'alternate');
				$xml->writeAttribute('hreflang', $hreflang);
				$xml->writeAttribute('href', $address);
				$xml->endElement();
			}
			$xml->endElement();
		}

		$xml->endElement();
		$xml->endDocument();

		return Response::create($this->factory)
			->header('Content-Type', 'application/xml; charset=utf-8')
			->body($xml->outputMemory());
	}

	public function robots(Context $context, Entries $entries): Response
	{
		$file = $this->publicFile($context, 'robots.txt');

		if ($file !== null) {
			return $file;
		}

		$sitemap = $entries->url();
		$robots = "User-agent: *\nDisallow:\n";

		if ($sitemap !== null) {
			$robots .= "\nSitemap: {$sitemap}\n";
		}

		return Response::create($this->factory)
			->header('Content-Type', 'text/plain; charset=utf-8')
			->body($robots);
	}

	private function publicFile(Context $context, string $name): ?Response
	{
		$file = rtrim($context->config->path->public, '/') . '/' . $name;

		return is_file($file) ? Response::create($this->factory)->file($file) : null;
	}
}
