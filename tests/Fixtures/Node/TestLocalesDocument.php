<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Contract\Title;
use Cosray\Field\Blocks;
use Cosray\Field\Decimal;
use Cosray\Field\Entries;
use Cosray\Field\RichText;
use Cosray\Field\Text;
use Cosray\Schema\Allows;
use Cosray\Schema\Columns;
use Cosray\Schema\Label;
use Cosray\Schema\Required;
use Cosray\Schema\Translate;
use Cosray\Schema\TranslateMode;

#[Label('Test Locales Document')]
class TestLocalesDocument implements Title
{
	#[Label('Code')]
	public Text $code;

	#[Label('Price')]
	public Decimal $price;

	#[Label('Name'), Required, Translate]
	public Text $name;

	#[Label('Body'), Translate]
	public RichText $body;

	#[Label('Sections'), Columns(12), Translate(TranslateMode::Asymmetric)]
	public Blocks $sections;

	#[Label('Rows'), Allows(TestEntry::class)]
	public Entries $rows;

	public function title(): string
	{
		return $this->name->value()->raw();
	}
}
