<?php

use Cosray\Panel\Icon;
use Cosray\Panel\Inspector\Section;

use function Cosray\escape;

// The head's buttons for the node's status: saving, and publishing the
// latest state, the user's edits and the draft included. A published node
// of a type with drafts saves into its draft; every other node saves its
// main version, which a published node without drafts shows at once and so
// has no button to publish. Publishing waits while there is nothing to
// publish and for edits on an outdated state. The menu beside it holds the
// entries sites and plugins add, each with its dialog, which stays here so
// its entry finds it, and what else concerns the draft. status.js follows
// the user's edits between saves. Rendered with the editor and again, out
// of band, after every save and switch.
// Receives: status (the editor's status view), oob.

$status = (array) u($status);
$oob = (bool) (u($oob ?? null) ?? false);
$publication = (bool) ($status['publication'] ?? true);
$drafts = (bool) ($status['drafts'] ?? true);
$published = (bool) ($status['published'] ?? false);
$draft = (bool) ($status['draft'] ?? false);
$mine = (string) ($status['mine'] ?? 'none');
$drafting = $drafts && $published;
$publishes = $publication && !($published && !$drafts);
$saveLabel = match (true) {
	!$drafting => 'editor:save',
	$draft => 'editor:save-draft',
	default => 'editor:save-as-draft',
};
$waiting = $mine === 'conflict' || $published && !$draft && $mine === 'none';
/** @var list<Section> $options */
$options = $publication ? (array) ($status['options'] ?? []) : [];
$menu = $draft || $options !== [];
?>
<div
	id="editor-actions"
	class="cms-node-actions"
	data-published="<?= $published ? 'true' : 'false' ?>"
	data-draft="<?= $draft ? 'true' : 'false' ?>"
	<?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<button
		class="cms-button <?= $publishes ? 'cms-button-secondary' : 'cms-button-primary' ?>"
		type="submit"
		form="node-editor-form"
		data-editor-submit
		data-needs="mine"
		<?= $mine === 'none' ? 'disabled' : '' ?>>
		<?= Icon::render('floppy') ?>
		<span
			data-save-label
			data-normal="<?= escape(__($saveLabel)) ?>"
			data-conflict="<?= escape(__('editor:save-anyway')) ?>"><?= escape(__(
			$mine === 'conflict' ? 'editor:save-anyway' : $saveLabel,
		)) ?></span>
	</button>
	<?php if ($publishes): ?>
		<div <?= $menu ? 'class="cms-split-button"' : '' ?>>
			<button
				class="cms-button cms-button-primary"
				type="submit"
				form="node-editor-form"
				name="apply"
				value="publish"
				data-editor-submit
				data-publish
				<?= $waiting ? 'disabled' : '' ?>>
				<?= Icon::render('cloud-upload') ?>
				<?= escape(__($published && $draft ? 'editor:publish-changes' : 'editor:publish')) ?>
			</button>
			<?php if ($menu): ?>
				<button
					class="cms-button cms-button-primary cms-split-button-toggle"
					type="button"
					popovertarget="editor-publish-menu"
					aria-haspopup="menu"
					aria-label="<?= escape(__('editor:publish-options')) ?>">
					<?= Icon::render('chevron-down') ?>
				</button>
				<div id="editor-publish-menu" class="cms-action-menu" popover="auto" data-action-menu data-align="end">
					<?php foreach ($options as $option): ?>
						<button type="button" data-dialog-open="publish-option-<?= escape($option->key) ?>">
							<?= escape($option->title) ?>…
						</button>
					<?php endforeach ?>
					<?php if ($draft): ?>
						<button
							type="<?= $mine === 'none' ? 'submit' : 'button' ?>"
							class="cms-action-menu-danger"
							form="node-editor-discard"
							popovertarget="editor-discard-draft"
							data-asks-mine
							data-label-asks="<?= escape(__('status:discard-draft')) ?>"
							data-label-now="<?= escape(__('editor:discard-draft')) ?>">
							<?= Icon::render('trash3') ?>
							<span data-label><?= escape(__($mine === 'none' ? 'editor:discard-draft' : 'status:discard-draft')) ?></span>
						</button>
					<?php endif ?>
				</div>
			<?php endif ?>
		</div>
	<?php endif ?>
	<?php foreach ($options as $option): ?>
		<?php $this->component('component/dialog', [
			'name' => "publish-option-{$option->key}",
			'size' => 'compact',
			'title' => $option->title,
		]) ?>
			<?php // Outside the editor form, so the option's form can post on its own. ?>
			<?php $form = "cms-publish-form-{$option->key}"; ?>
			<form
				id="<?= escape($form) ?>"
				method="post"
				action="<?= escape((string) $option->action) ?>"
				hx-swap="none"
				data-dirty-bypass>
				<?php $this->include('component/csrf') ?>
				<?php $this->include($option->template, [...$option->context, 'form' => $form]) ?>
			</form>
		<?php $this->end() ?>
	<?php endforeach ?>
</div>
