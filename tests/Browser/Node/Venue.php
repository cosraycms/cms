<?php

declare(strict_types=1);

namespace Cosray\Tests\Browser\Node;

use Cosray\Contract\Title;
use Cosray\Field\Text;
use Cosray\Field\Textarea;
use Cosray\Schema\Drafts;
use Cosray\Schema\Label;
use Cosray\Schema\Required;
use Cosray\Schema\Translate;

#[Label('Venue'), Drafts(false)]
class Venue implements Title
{
	#[Label('Name'), Translate, Required]
	protected Text $name;

	#[Label('Directions'), Translate]
	protected Textarea $directions;

	public function title(): string
	{
		return $this->name?->value()->raw() ?? '';
	}
}
