<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Block\Heading;
use Cosray\Block\RichText as RichTextBlock;
use Cosray\Contract\Title;
use Cosray\Field\Blocks;
use Cosray\Field\Checkbox;
use Cosray\Field\Image;
use Cosray\Field\Option;
use Cosray\Field\Reference;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Schema\Allows;
use Cosray\Schema\Label;
use Cosray\Schema\Options;
use Cosray\Schema\Route;
use Cosray\Schema\Translate;
use Cosray\Tests\Fixtures\Field\TestGrade;

/** A page with a field of each kind the history dialog compares. */
#[Label('Test Compared Page'), Route('/compared/{uid}')]
class TestComparedPage implements Title
{
	#[Label('Title'), Translate]
	public Text $title;

	#[Label('Category'), Options(['event' => 'Event', 'news' => 'News'])]
	public Option $category;

	#[Label('Featured')]
	public Checkbox $featured;

	#[Label('Teaser')]
	public Textarea $teaser;

	#[Label('Body'), Translate]
	public RichText $body;

	#[Label('Cover')]
	public Image $cover;

	#[Label('Related')]
	public Reference $related;

	#[Label('Sections'), Allows(RichTextBlock::class, Heading::class)]
	public Blocks $sections;

	#[Label('Grade')]
	public TestGrade $grade;

	public function title(): string
	{
		return $this->title?->value()->raw() ?? 'Test Compared Page';
	}
}
