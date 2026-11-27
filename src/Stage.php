<?php

declare(strict_types=1);

namespace Cosray;

/**
 * What a status column shows of a node: whether it is online, the draft
 * the editorial team saved, and the current user's unsaved changes, which
 * lists show as a badge. A record shows its saved state; records have no
 * draft.
 */
enum Stage: string
{
	case Main = 'main';
	case Draft = 'draft';
	case Mine = 'mine';
}
