<?php

use function Cosray\escape;

// Above the fields while the user's edits started from an older state than
// the one someone saved meanwhile: the one banner of the node editor. Saving
// anyway overwrites that state; discarding the edits loads it. The button
// before that shows how the two differ (edits-diff.js).
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
$conflict = is_array($status['conflict'] ?? null) ? $status['conflict'] : null;
?>
<div
	id="editor-conflict"
	class="cms-node-conflict"
	<?= $conflict === null ? 'hidden' : 'role="alert"' ?>
	<?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<?php if ($conflict !== null): ?>
		<div class="cms-node-conflict-copy">
			<p class="cms-node-conflict-title"><?= escape(__($conflict['draft'] ? 'editor:conflict-draft' : 'editor:conflict-entry')) ?></p>
			<p class="cms-node-conflict-help"><?= escape(__('editor:conflict-help', [
				'editor' => $conflict['editor'] !== '' ? $conflict['editor'] : __('editor:conflict-someone'),
				'time' => $conflict['time'],
			])) ?></p>
		</div>
		<div class="cms-node-conflict-actions">
			<button
				type="button"
				class="cms-button cms-button-secondary cms-button-small"
				data-edits-diff="<?= escape((string) $conflict['diff']) ?>"
				data-edits-diff-title="<?= escape(__('editor:conflict-diff-title')) ?>">
				<?= escape(__('editor:conflict-diff')) ?>
			</button>
			<button type="button" class="cms-button cms-button-secondary cms-button-small" popovertarget="editor-discard-mine">
				<?= escape(__('editor:mine-discard')) ?>
			</button>
		</div>
	<?php endif ?>
</div>
