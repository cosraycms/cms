<?php

declare(strict_types=1);

namespace Cosray\Value;

use Cosray\Richtext\Renderer;
use Override;

class RichLine extends RichText
{
	/** The line's HTML without a paragraph around it. */
	#[Override]
	protected function render(Renderer $renderer, array $doc): string
	{
		return $renderer->inline($doc);
	}
}
