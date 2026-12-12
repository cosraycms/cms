<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Contract\Seo;
use Cosray\Field\Text;
use Cosray\Schema\Route;
use Cosray\Schema\Translate;
use Cosray\Seo\Meta;

#[Route('/seo-hidden/{uid}')]
final class SeoHiddenPage implements Seo
{
	#[Translate]
	protected Text $title;

	public function seo(Meta $meta): Meta
	{
		return $meta->withRobots(['noindex']);
	}
}
