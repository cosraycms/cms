<?php

declare(strict_types=1);

namespace Cosray\Contract;

use Cosray\Node\Wrapper;
use Cosray\Panel\Inspector\Section;

/**
 * An entry of the menu beside the editor's publish button, which opens a
 * dialog, like planning to publish. The section's title names the entry
 * and the dialog, its template draws the dialog's body and footer, and its
 * form posts to the action. The node is the stored one as the editor shows
 * it, with its working copy. Null leaves the entry out. The editor draws
 * the entries again after every save and switch.
 */
interface PublishOption
{
	public function option(Wrapper $node): ?Section;
}
