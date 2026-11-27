<?php

use function Cosray\escape;

// The questions asked at the button that asks them: before discarding the
// draft or the user's unsaved edits, and before taking a node with a draft
// offline, which makes the draft its main version. Discarding the draft can
// keep the user's edits, which build on the draft and still hold its
// changes; status.js offers that only while there are some. Rendered with
// the editor and again, out of band, after every save and switch.
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
$draft = (bool) ($status['draft'] ?? false);
?>
<div id="editor-discard" class="cms-node-discard" <?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<?php if ($draft): ?>
		<div
			id="editor-discard-draft"
			class="cms-popconfirm"
			popover="auto"
			role="dialog"
			aria-labelledby="editor-discard-draft-title"
			data-confirm>
			<h2 id="editor-discard-draft-title" class="cms-popconfirm-title"><?= escape(__('editor:discard-confirm')) ?></h2>
			<p><?= escape(__('editor:discard-confirm-text')) ?></p>
			<label class="cms-popconfirm-option" data-discard-mine <?= ($status['mine'] ?? 'none') === 'none' ? 'hidden' : '' ?>>
				<input type="checkbox" class="cms-checkbox" form="node-editor-discard" name="mine" value="discard" checked />
				<span class="cms-popconfirm-copy">
					<span class="cms-popconfirm-name"><?= escape(__('editor:discard-mine-too')) ?></span>
					<span class="cms-popconfirm-help"><?= escape(__('editor:discard-mine-too-help')) ?></span>
				</span>
			</label>
			<div class="cms-popconfirm-buttons">
				<button type="button" class="cms-button cms-button-secondary" data-confirm-cancel data-confirm-focus>
					<?= escape(__('editor:cancel')) ?>
				</button>
				<button type="submit" class="cms-button cms-button-danger cms-button-solid" form="node-editor-discard">
					<?= escape(__('editor:discard-draft')) ?>
				</button>
			</div>
		</div>
	<?php endif ?>
	<?php if ($draft && ($status['published'] ?? false)): ?>
		<div
			id="editor-offline-confirm"
			class="cms-popconfirm"
			popover="auto"
			role="dialog"
			aria-labelledby="editor-offline-confirm-title"
			data-confirm
			data-align="end">
			<h2 id="editor-offline-confirm-title" class="cms-popconfirm-title"><?= escape(__('editor:offline-confirm')) ?></h2>
			<p><?= escape(__('editor:offline-confirm-text')) ?></p>
			<div class="cms-popconfirm-buttons">
				<button type="button" class="cms-button cms-button-secondary" data-confirm-cancel data-confirm-focus>
					<?= escape(__('editor:cancel')) ?>
				</button>
				<button type="submit" class="cms-button cms-button-primary" form="node-editor-visibility" name="offline" value="1">
					<?= escape(__('editor:offline')) ?>
				</button>
			</div>
		</div>
	<?php endif ?>
	<?php if ($status['autosave'] ?? false): ?>
		<div
			id="editor-discard-mine"
			class="cms-popconfirm"
			popover="auto"
			role="dialog"
			aria-labelledby="editor-discard-mine-title"
			data-confirm>
			<h2 id="editor-discard-mine-title" class="cms-popconfirm-title"><?= escape(__('editor:mine-discard-confirm')) ?></h2>
			<p><?= escape(__('editor:mine-discard-confirm-text')) ?></p>
			<div class="cms-popconfirm-buttons">
				<button type="button" class="cms-button cms-button-secondary" data-confirm-cancel data-confirm-focus>
					<?= escape(__('editor:cancel')) ?>
				</button>
				<button type="submit" class="cms-button cms-button-danger cms-button-solid" form="editor-autosave-discard">
					<?= escape(__('editor:mine-discard')) ?>
				</button>
			</div>
		</div>
	<?php endif ?>
</div>
