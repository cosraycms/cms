<?php

use Cosray\Panel\Icon;
use Cosray\Panel\NodeStatus;

use function Cosray\escape;

// A history entry's marker on a timeline, decoration beside its text: the
// online mark for the version online now or last online, the idle draft
// mark for a draft's saved state or a discarded one, a ring for a version,
// filled for the one that created the node, and for a status change alone,
// which is no version, a small online or offline mark or a small dot.
// Receives: marker (online, draft, created, version, published, offline or
// status).

$marker = (string) u($marker);
$mark = static fn(string $stage, string $state): string => (
	'<span class="cms-stage-mark" data-stage="' . escape($stage) . '" data-state="' . escape($state) . '">'
	. Icon::render(NodeStatus::icon($stage, $state))
	. '</span>'
);
?>
<span class="cms-history-marker" data-marker="<?= escape($marker) ?>" aria-hidden="true">
	<?= match ($marker) {
		'online' => $mark('main', 'published'),
		'draft' => $mark('draft', 'none'),
		'published' => $mark('main', 'published'),
		'offline' => $mark('main', 'unpublished'),
		default => '<span class="cms-history-marker-dot"></span>',
	} ?>
</span>
