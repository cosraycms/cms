<?php

use Cosray\Panel\Icon;

use function Cosray\escape;

// The more menu's way to take a published node offline. With a draft it
// asks first, as the draft becomes the main version. Rendered with the
// editor and again, out of band, after every save and switch.
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
?>
<div id="editor-offline-item" class="cms-action-menu-part" <?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<?php if ($status['published'] ?? false): ?>
		<?php if ($status['draft'] ?? false): ?>
			<button type="button" popovertarget="editor-offline-confirm">
				<?= Icon::render('slash-circle') ?>
				<?= escape(__('editor:offline-ask')) ?>
			</button>
		<?php else: ?>
			<button type="submit" form="node-editor-visibility" name="offline" value="1">
				<?= Icon::render('slash-circle') ?>
				<?= escape(__('editor:offline')) ?>
			</button>
		<?php endif ?>
	<?php endif ?>
</div>
