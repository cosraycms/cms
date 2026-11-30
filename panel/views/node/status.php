<?php

use Cosray\Panel\Icon;
use Cosray\Panel\NodeStatus;

use function Cosray\escape;

// The inspector's status tab: the node's marks as in the editor head, top to
// bottom and joined by a line, each with its name, quiet actions on the
// name's line (taking the node offline, discarding the draft, which asks only
// while there are unsaved edits it may take along, or comparing it with the
// online version) and when and by whom below at full width, the notes sites
// and plugins add below the status, the listing switch, and the earlier
// versions (node/versions).
// The unsaved mark stays in the markup while there are none, as status.js
// shows it between saves. Taking offline and the listing switch belong to
// the editor's visibility form, outside the editor form, and act at once;
// data-editor-state keeps the listing switch from marking the editor as
// edited. Rendered with the editor and again, out of band, after every save
// and switch.
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
$stages = array_column((array) ($status['stages'] ?? []), null, 'key');
$main = $stages['main'] ?? $stages['saved'] ?? ['key' => 'saved', 'state' => 'saved', 'name' => '', 'text' => ''];
$mineStage = $stages['mine'] ?? ['state' => 'none', 'text' => ''];
$mark = static fn(string $key, string $state): string => (
	'<span class="cms-stage-mark" data-stage="' . escape($key) . '" data-state="' . escape($state) . '">'
	. Icon::render(NodeStatus::icon($key, $state))
	. '</span>'
);
$notes = implode('', array_map(
	static fn(mixed $note): string => '<p class="cms-status-summary-note">' . escape((string) $note) . '</p>',
	(array) ($status['notes'] ?? []),
));
$visibility = is_array($status['visibility'] ?? null) ? $status['visibility'] : null;
$conflict = is_array($status['conflict'] ?? null) ? $status['conflict'] : null;
$mine = (string) ($status['mine'] ?? 'none');
$draft = (bool) ($status['draft'] ?? false);
$autosave = (bool) ($status['autosave'] ?? false);
$published = (bool) ($visibility['published'] ?? false);
$drafted = $draft && isset($stages['draft']);
?>
<div id="editor-status-panel" class="cms-status-summary" <?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<h2 class="cms-status-summary-heading"><?= escape(__('status:heading')) ?></h2>
	<ol class="cms-timeline cms-status-summary-marks">
		<li class="cms-timeline-item cms-status-summary-item" data-stage="<?= escape((string) $main['key']) ?>" data-state="<?= escape((string) $main['state']) ?>">
			<?= $mark((string) $main['key'], (string) $main['state']) ?>
			<p class="cms-status-summary-body">
				<span class="cms-status-summary-name"><?= escape((string) $main['name']) ?></span>
				<span class="cms-status-summary-meta"><?= escape((string) $main['text']) ?></span>
			</p>
			<?php if ($published): ?>
				<button
					class="cms-button cms-button-danger cms-button-quiet cms-button-tiny cms-status-summary-action"
					type="submit"
					form="node-editor-visibility"
					name="offline"
					value="1">
					<?= escape(__('editor:offline')) ?>
				</button>
			<?php endif ?>
			<?= $drafted ? '' : $notes ?>
		</li>
		<?php if ($drafted): ?>
			<li class="cms-timeline-item cms-status-summary-item" data-stage="draft" data-state="present">
				<?= $mark('draft', 'present') ?>
				<p class="cms-status-summary-body">
					<span class="cms-status-summary-name"><?= escape((string) $stages['draft']['name']) ?></span>
					<span class="cms-status-summary-meta"><?= escape((string) $stages['draft']['text']) ?></span>
				</p>
				<span class="cms-status-summary-actions">
					<button
						type="<?= $mine === 'none' ? 'submit' : 'button' ?>"
						class="cms-button cms-button-danger cms-button-quiet cms-button-tiny cms-status-summary-action"
						form="node-editor-discard"
						popovertarget="editor-discard-draft"
						aria-label="<?= escape(__($mine === 'none' ? 'editor:discard-draft' : 'status:discard-draft')) ?>"
						data-asks-mine
						data-name-asks="<?= escape(__('status:discard-draft')) ?>"
						data-name-now="<?= escape(__('editor:discard-draft')) ?>"
						data-label-asks="<?= escape(__('status:discard')) ?>"
						data-label-now="<?= escape(__('editor:mine-discard')) ?>">
						<span data-label><?= escape(__($mine === 'none' ? 'editor:mine-discard' : 'status:discard')) ?></span>
					</button>
					<?php if (is_string($status['compare'] ?? null)): ?>
						<button
							type="button"
							class="cms-button cms-button-secondary cms-button-quiet cms-button-tiny cms-status-summary-action"
							aria-label="<?= escape(__('history:compare-label')) ?>"
							data-history-open="<?= escape($status['compare']) ?>"
							data-history-title="<?= escape(__('history:heading')) ?>">
							<?= escape(__('history:compare')) ?>
						</button>
					<?php endif ?>
				</span>
				<?= $notes ?>
			</li>
		<?php endif ?>
		<li class="cms-timeline-item cms-status-summary-item cms-status-summary-mine" data-stage="mine" data-state="<?= escape($mine) ?>" <?= $mine === 'none' ? 'hidden' : '' ?>>
			<?= $mark('mine', $mine) ?>
			<p class="cms-status-summary-body">
				<span class="cms-status-summary-name"><?= escape(__('status:mine')) ?></span>
				<span class="cms-status-summary-meta" data-stage-text><?= escape((string) $mineStage['text']) ?></span>
			</p>
			<?php if ($autosave): ?>
				<button
					type="button"
					class="cms-button cms-button-danger cms-button-quiet cms-button-tiny cms-status-summary-action"
					popovertarget="editor-discard-mine"
					aria-label="<?= escape(__('status:discard-mine')) ?>">
					<?= escape(__('status:discard')) ?>
				</button>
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
		</li>
	</ol>
	<?php if ($autosave): ?>
		<p class="cms-status-summary-hint" data-idle-hint <?= $mine === 'none' ? '' : 'hidden' ?>>
			<?= escape(__($visibility !== null ? 'status:idle' : 'status:idle-record')) ?>
		</p>
	<?php endif ?>
	<?php if ($visibility !== null): ?>
		<label class="cms-inspector-toggle cms-status-summary-listed">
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
	<?php endif ?>
	<?php $this->include('node/versions', ['status' => $status]) ?>
</div>
