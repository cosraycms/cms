<?php

declare(strict_types=1);

namespace Cosray\Tests\Browser\Node;

use Cosray\Contract\Title;
use Cosray\Field\Blocks;
use Cosray\Field\Date;
use Cosray\Field\Image;
use Cosray\Field\Option;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Schema\Label;
use Cosray\Schema\Limit;
use Cosray\Schema\Options;
use Cosray\Schema\Render;
use Cosray\Schema\Required;
use Cosray\Schema\Route;

#[Label('Article'), Route('/{title}'), Render('article')]
class Article implements Title
{
	#[Label('Title'), Required]
	protected Text $title;

	#[Label('Date'), Required]
	protected Date $date;

	#[Label('Category'), Options(['announcement' => 'Announcement', 'event' => 'Event'])]
	protected Option $category;

	#[Label('Teaser')]
	protected Textarea $teaser;

	#[Label('Body')]
	protected RichText $body;

	#[Label('Cover'), Limit(1)]
	protected Image $cover;

	#[Label('Sections')]
	protected Blocks $sections;

	public function title(): string
	{
		return $this->title?->value()->raw() ?? '';
	}
}
