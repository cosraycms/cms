<?php

declare(strict_types=1);

namespace Cosray;

use Cosray\Node\Types;
use Cosray\Security\NodeAccess;
use Cosray\Seo\Resolver;
use DateTimeImmutable;
use Generator;

/**
 * The addresses a site offers search engines: every active path of the
 * published, visible nodes an anonymous visitor may read, of the routable
 * types whose `#[Route]` keeps `sitemap: true`, the default, as
 * [Addresses] spells them. A node's addresses in locales it is not
 * translated in and the addresses of noindex nodes are left out, as
 * [Resolver] decides; each entry names the others as its alternates.
 */
final readonly class Sitemap
{
	public function __construct(
		private Cms $cms,
		private Context $context,
		private Types $types,
		private NodeAccess $access,
		private Addresses $addresses,
		private Resolver $seo,
	) {}

	/** The sitemap's own address; null without `app.url`, where the site has no sitemap. */
	public function url(): ?string
	{
		return $this->addresses->url('/sitemap.xml');
	}

	/** @return Generator<int, array{url: string, changed: DateTimeImmutable, alternates: array<string, string>}> */
	public function entries(): Generator
	{
		$types = $this->types();

		if ($this->addresses->url() === null || $types === []) {
			return;
		}

		foreach ($this->cms->nodes()->types(...$types)->order('uid') as $node) {
			if (!$this->access->serves(null, $node)) {
				continue;
			}

			$changed = new DateTimeImmutable((string) $node->meta('changed'));

			$indexed = $this->seo->indexed($node);
			$alternates = $this->seo->alternates($indexed);

			foreach ($indexed as $address) {
				yield ['url' => $address, 'changed' => $changed, 'alternates' => $alternates];
			}
		}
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
