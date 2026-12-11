<?php

declare(strict_types=1);

namespace Cosray\Config;

final class Seo
{
	public function __construct(
		private readonly \Cosray\Config $config,
	) {}

	/** The document title of a page without its own SEO title, with `{title}` and `{site}`. */
	public string $title {
		get => (string) $this->config->get('seo.title');
	}

	/** The link preview image of a page without its own: a URL, or a path below the public directory. */
	public ?string $image {
		get {
			$image = $this->config->get('seo.image');

			return is_string($image) && trim($image) !== '' ? trim($image) : null;
		}
	}
}
