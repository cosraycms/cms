<?php

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, each
// with when and by whom, its label and the fields it changed, and a quiet
// action that loads it into the editor (node/load-version). A locked node,
// or a user who may not change it, lists the versions without the action.
// Below, always, the button that opens the whole history in a dialog.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
$actions = (bool) ($status['loads'] ?? false);
$asks = ($status['mine'] ?? 'none') !== 'none';
?>
<section class="cms-status-history" aria-labelledby="editor-history-title">
	<h3 id="editor-history-title" class="cms-status-summary-heading"><?= escape(__('history:heading')) ?></h3>
	<?php if ($versions !== []): ?>
		<ol class="cms-status-history-list">
			<?php foreach ($versions as $version): ?>
				<li class="cms-status-history-item">
					<p class="cms-status-history-body">
						<span class="cms-status-history-when"><?= escape((string) $version['when']) ?></span>
						<?php if (is_string($version['label'] ?? null)): ?>
							<span class="cms-status-history-label"><?= escape($version['label']) ?></span>
						<?php endif ?>
						<span class="cms-status-history-changes"><?= escape((string) $version['changes']) ?></span>
					</p>
					<?php if ($actions): ?>
						<?php $this->include('node/load-version', [
							'url' => (string) $version['load'],
							'date' => (string) $version['date'],
							'question' => 'editor-history-load-' . (int) $version['revision'],
							'asks' => $asks,
							'class' => 'cms-status-summary-action cms-status-history-load',
							'label' => __('history:load'),
						]) ?>
					<?php endif ?>
				</li>
			<?php endforeach ?>
		</ol>
	<?php endif ?>
	<?php if (is_string($status['history'] ?? null)): ?>
		<button
			type="button"
			class="cms-button cms-button-secondary cms-button-small cms-status-history-all"
			data-history-open="<?= escape($status['history']) ?>"
			data-history-title="<?= escape(__('history:heading')) ?>">
			<?= escape(__('history:all')) ?>
		</button>
	<?php endif ?>
</section>
