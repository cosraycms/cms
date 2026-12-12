<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Field\Blocks;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Schema\Fieldset;
use Cosray\Schema\Route;
use Cosray\Schema\Translate;
use Cosray\Seo\SeoFields;

#[Route('/seo/{uid}')]
class SeoPage
{
	#[Translate]
	protected Text $title;

	#[Translate]
	protected Text $lead;

	protected Blocks $blocks;

	#[Translate]
	protected RichText $body;

	#[Fieldset]
	protected SeoFields $seo;
}
