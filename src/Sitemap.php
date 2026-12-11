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
 * types whose `#[Route]` keeps `sitemap: true`, the default, as
 * [Addresses] spells them.
 */
final readonly class Sitemap
{
	public function __construct(
		private Cms $cms,
		private Context $context,
		private Types $types,
		private NodeAccess $access,
		private Addresses $addresses,
	) {}

	/** The sitemap's own address; null without `app.url`, where the site has no sitemap. */
	public function url(): ?string
	{
		return $this->addresses->url('/sitemap.xml');
	}

	/** @return Generator<int, array{url: string, changed: DateTimeImmutable}> */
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

			foreach ($this->addresses->of($node) as $address) {
				yield ['url' => $address, 'changed' => $changed];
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
