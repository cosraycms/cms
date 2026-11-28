<?php

use Cosray\Panel\Icon;
use Cosray\Panel\NodeStatus;

use function Cosray\escape;

// The inspector's status tab: the node's marks as in the editor head, a row
// each with what it holds, the notes sites and plugins add to the status,
// and what changes the node's visibility at once.
// The unsaved line stays in the markup while there are none, as status.js
// shows it between saves. The controls below belong to the editor's
// visibility form, outside the editor form, and act at once;
// data-editor-state keeps the listing switch from marking the editor as
// edited. Rendered with the editor and again, out of band, after every save
// and switch.
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
$stages = array_column((array) ($status['stages'] ?? []), null, 'key');
$main = $stages['main'] ?? $stages['saved'] ?? ['key' => 'saved', 'state' => 'saved', 'name' => '', 'text' => ''];
$mineStage = $stages['mine'] ?? ['state' => 'none', 'text' => ''];
$row = static fn(array $stage): string => (
	'<p class="cms-status-summary-line" data-stage="' . escape((string) $stage['key']) . '">'
	. '<span class="cms-stage-mark" data-stage="' . escape((string) $stage['key']) . '" data-state="' . escape((string) $stage['state']) . '">'
	. Icon::render(NodeStatus::icon((string) $stage['key'], (string) $stage['state']))
	. '</span>'
	. '<span class="cms-status-summary-text"><strong>' . escape((string) $stage['name']) . '</strong> · '
	. escape((string) $stage['text']) . '</span>'
	. '</p>'
);
$visibility = is_array($status['visibility'] ?? null) ? $status['visibility'] : null;
$conflict = is_array($status['conflict'] ?? null) ? $status['conflict'] : null;
$mine = (string) ($status['mine'] ?? 'none');
$draft = (bool) ($status['draft'] ?? false);
$autosave = (bool) ($status['autosave'] ?? false);
$published = (bool) ($visibility['published'] ?? false);
?>
<div id="editor-status-panel" class="cms-status-summary" <?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<h2 class="cms-status-summary-heading"><?= escape(__('status:heading')) ?></h2>
	<?= $row($main) ?>
	<?php if ($draft && isset($stages['draft'])): ?>
		<?= $row($stages['draft']) ?>
		<p class="cms-status-summary-actions">
			<button type="button" class="cms-status-summary-discard" popovertarget="editor-discard-draft">
				<?= escape(__('status:discard-draft')) ?>
			</button>
		</p>
	<?php endif ?>
	<?php foreach ((array) ($status['notes'] ?? []) as $note): ?>
		<p class="cms-status-summary-note"><?= escape((string) $note) ?></p>
	<?php endforeach ?>
	<div class="cms-status-summary-mine" data-stage="mine" data-state="<?= escape($mine) ?>" <?= $mine === 'none' ? 'hidden' : '' ?>>
		<p class="cms-status-summary-line">
			<span class="cms-stage-mark" data-stage="mine" data-state="<?= escape($mine) ?>">
				<?= Icon::render(NodeStatus::icon('mine')) ?>
			</span>
			<span class="cms-status-summary-text">
				<strong><?= escape(__('status:mine')) ?></strong>
				· <span data-stage-text><?= escape((string) $mineStage['text']) ?></span>
			</span>
		</p>
		<?php if ($autosave): ?>
			<p class="cms-status-summary-actions">
				<button type="button" class="cms-status-summary-discard" popovertarget="editor-discard-mine">
					<?= escape(__('status:discard-mine')) ?>
				</button>
			</p>
		<?php endif ?>
		<?php if ($conflict !== null): ?>
			<div class="cms-status-summary-notice">
				<?= Icon::render('exclamation-triangle') ?>
				<p><?= escape(__('editor:conflict-help', [
					'editor' => $conflict['editor'] !== '' ? $conflict['editor'] : __('editor:conflict-someone'),
					'time' => $conflict['time'],
				])) ?></p>
			</div>
		<?php endif ?>
	</div>
	<?php if ($autosave): ?>
		<p class="cms-status-summary-hint" data-idle-hint <?= $mine === 'none' ? '' : 'hidden' ?>>
			<?= escape(__($visibility !== null ? 'status:idle' : 'status:idle-record')) ?>
		</p>
	<?php endif ?>
	<?php if ($visibility !== null): ?>
		<div class="cms-status-summary-visibility">
			<div class="cms-status-summary-bar">
				<h3 class="cms-status-summary-heading"><?= escape(__('status:visibility')) ?></h3>
				<span class="cms-status-summary-instant"><?= Icon::render('lightning') ?><?= escape(__('status:instant')) ?></span>
			</div>
			<div class="cms-inspector-toggle">
				<span class="cms-inspector-copy">
					<span class="cms-inspector-title"><?= escape(__($published ? 'status:online' : 'status:offline')) ?></span>
					<span class="cms-inspector-help"><?= escape(__($published ? 'status:online-help' : 'status:offline-help')) ?></span>
				</span>
				<?php if ($published): ?>
					<button
						class="cms-button cms-button-secondary cms-button-small"
						<?= $draft
							? 'type="button" popovertarget="editor-offline-confirm"'
							: 'type="submit" form="node-editor-visibility" name="offline" value="1"' ?>>
						<?= escape(__($draft ? 'editor:offline-ask' : 'editor:offline')) ?>
					</button>
				<?php endif ?>
			</div>
			<label class="cms-inspector-toggle">
				<span class="cms-inspector-copy">
					<span class="cms-inspector-title" id="editor-listed-title"><?= escape(__('editor:listed-label')) ?></span>
					<span class="cms-inspector-help" id="editor-listed-help"><?= escape(__('editor:listed-help')) ?></span>
				</span>
				<input
					type="checkbox"
					role="switch"
					class="cms-switch"
					aria-labelledby="editor-listed-title"
					aria-describedby="editor-listed-help"
					form="node-editor-visibility"
					name="listed"
					value="1"
					data-editor-state
					<?= $visibility['hidden'] ? '' : 'checked' ?> />
			</label>
		</div>
	<?php endif ?>
</div>
