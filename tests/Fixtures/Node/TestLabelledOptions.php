<?php

declare(strict_types=1);

namespace Cosray\Tests\Fixtures\Node;

use Cosray\Field\Option;
use Cosray\Schema\Label;
use Cosray\Schema\Options;

#[Label('Test Labelled Options')]
final class TestLabelledOptions
{
	#[Options([
		['value' => 'single', 'label' => 'Single room'],
		['value' => 'double', 'label' => 'Double room'],
	])]
	protected Option $room;

	#[Options(['s' => 'Small', 'l' => 'Large'])]
	protected Option $size;

	#[Options(['red', 'green'])]
	protected Option $color;
}
