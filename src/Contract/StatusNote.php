<?php

declare(strict_types=1);

namespace Cosray\Contract;

use Cosray\Node\Wrapper;

/**
 * A line in a node's status, below the status itself in the editor's
 * status tab, for what the status alone does not say, like what a plan
 * will do. The node is the stored one as the editor shows it, with its
 * working copy. Null adds no line. The editor draws the notes again after
 * every save and switch.
 */
interface StatusNote
{
	public function note(Wrapper $node): ?string;
}
