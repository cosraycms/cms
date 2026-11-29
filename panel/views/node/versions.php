<?php

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, each
// with when and by whom, its label and the fields it changed, and a quiet
// action that loads it into the editor as the user's unsaved edits. With
// unsaved edits of the user's the action asks first, as loading replaces
// them: status.js makes it a button that opens the question while there are
// some and a submit of #node-editor-history otherwise. A locked node, or a
// user who may not change it, lists the versions without the action.
// Nothing renders without earlier versions.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
$actions = (bool) ($status['loads'] ?? false);
$asks = ($status['mine'] ?? 'none') !== 'none';
?>
<?php if ($versions !== []): ?>
	<section class="cms-status-history" aria-labelledby="editor-history-title">
		<h3 id="editor-history-title" class="cms-status-summary-heading"><?= escape(__('history:heading')) ?></h3>
		<ol class="cms-status-history-list">
			<?php foreach ($versions as $version): ?>
				<?php $question = 'editor-history-load-' . (int) $version['revision']; ?>
				<li class="cms-status-history-item">
					<p class="cms-status-history-body">
						<span class="cms-status-history-when"><?= escape((string) $version['when']) ?></span>
						<?php if (is_string($version['label'] ?? null)): ?>
							<span class="cms-status-history-label"><?= escape($version['label']) ?></span>
						<?php endif ?>
						<span class="cms-status-history-changes"><?= escape((string) $version['changes']) ?></span>
					</p>
					<?php if ($actions): ?>
						<button
							type="<?= $asks ? 'button' : 'submit' ?>"
							class="cms-status-summary-action cms-status-history-load"
							form="node-editor-history"
							formaction="<?= escape((string) $version['load']) ?>"
							popovertarget="<?= escape($question) ?>"
							aria-label="<?= escape(__('history:load-label', ['date' => (string) $version['date']])) ?>"
							data-history-load>
							<?= escape(__('history:load')) ?>
						</button>
						<div
							id="<?= escape($question) ?>"
							class="cms-popconfirm"
							popover="auto"
							role="dialog"
							aria-labelledby="<?= escape($question) ?>-title"
							data-confirm
							data-align="end">
							<h2 id="<?= escape($question) ?>-title" class="cms-popconfirm-title"><?= escape(__('history:load-confirm')) ?></h2>
							<p><?= escape(__('history:load-confirm-text', ['date' => (string) $version['date']])) ?></p>
							<div class="cms-popconfirm-buttons">
								<button type="button" class="cms-button cms-button-secondary" data-confirm-cancel data-confirm-focus>
									<?= escape(__('editor:cancel')) ?>
								</button>
								<button
									type="submit"
									class="cms-button cms-button-primary"
									form="node-editor-history"
									formaction="<?= escape((string) $version['load']) ?>">
									<?= escape(__('history:load-confirm-button')) ?>
								</button>
							</div>
						</div>
					<?php endif ?>
				</li>
			<?php endforeach ?>
		</ol>
	</section>
<?php endif ?>
