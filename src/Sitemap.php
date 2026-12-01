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
 * types whose `#[Route]` keeps `sitemap: true`, the default.
 */
final readonly class Sitemap
{
	public function __construct(
		private Cms $cms,
		private Context $context,
		private Types $types,
		private NodeAccess $access,
	) {}

	/** @return Generator<int, array{path: string, changed: DateTimeImmutable}> */
	public function entries(): Generator
	{
		$types = $this->types();

		if ($types === []) {
			return;
		}

		$seen = [];

		foreach ($this->cms->nodes()->types(...$types)->order('uid') as $node) {
			if (!$this->access->serves(null, $node)) {
				continue;
			}

			$changed = new DateTimeImmutable((string) $node->meta('changed'));
			$paths = $node->meta('paths', []);

			foreach (is_array($paths) ? $paths : [] as $path) {
				if (!is_string($path) || $path === '' || isset($seen[$path])) {
					continue;
				}

				$seen[$path] = true;

				yield ['path' => $path, 'changed' => $changed];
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
