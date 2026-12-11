<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Contract\Seo;
use Cosray\Field\Text;
use Cosray\Schema\Route;
use Cosray\Schema\Translate;
use Cosray\Seo\Meta;

#[Route('/seo-data/{uid}')]
final class SeoDataPage implements Seo
{
	#[Translate]
	protected Text $title;

	public function seo(Meta $meta): Meta
	{
		return $meta
			->withTitle('Computed: ' . $this->title->value()->raw())
			->withImage($meta->image ?? 'https://example.de/rauchbier.jpg')
			->withData(['@type' => 'Product', 'name' => $this->title->value()->raw()]);
	}
}
