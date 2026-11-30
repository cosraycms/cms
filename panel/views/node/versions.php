<?php

use Cosray\Panel\Icon;

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, as a
// timeline joined like the status marks above it, each with its marker
// (node/history-marker); the version visitors last saw and a discarded
// draft have their label above when. Below, at full width: by whom and the
// fields it changed. A quiet button on the first line loads the version into
// the editor (node/load-version); a locked node, or a user who may not change
// it, lists the versions without it. Below, always, the button that opens the
// whole history in a dialog.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
$actions = (bool) ($status['loads'] ?? false);
$asks = ($status['mine'] ?? 'none') !== 'none';
?>
<section class="cms-status-history" aria-labelledby="editor-history-title">
	<h3 id="editor-history-title" class="cms-status-summary-heading"><?= escape(__('history:heading')) ?></h3>
	<?php if ($versions !== []): ?>
		<ol class="cms-timeline cms-status-history-list">
			<?php foreach ($versions as $version): ?>
				<?php $kind = (string) $version['kind']; ?>
				<li class="cms-timeline-item cms-status-history-item" data-kind="<?= escape($kind) ?>">
					<?php $this->include('node/history-marker', ['marker' => match ($kind) {
						'discarded' => 'draft',
						default => $kind,
					}]) ?>
					<p class="cms-status-history-body">
						<?php if (is_string($version['label'] ?? null)): ?>
							<span class="cms-status-history-label"><?= escape($version['label']) ?></span>
						<?php endif ?>
						<span class="cms-status-history-when"><?= escape((string) $version['when']) ?></span>
						<span class="cms-status-history-meta"><?= escape(implode(' · ', array_filter(
							[$version['actor'] ?? null, (string) $version['changes']],
							static fn(mixed $part): bool => is_string($part) && $part !== '',
						))) ?></span>
					</p>
					<?php if ($actions): ?>
						<?php $this->include('node/load-version', [
							'url' => (string) $version['load'],
							'date' => (string) $version['date'],
							'question' => 'editor-history-load-' . (int) $version['revision'],
							'asks' => $asks,
							'class' => 'cms-button cms-button-secondary cms-button-quiet cms-button-tiny cms-status-history-load',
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
			class="cms-button cms-button-secondary cms-button-quiet cms-button-tiny cms-status-history-all"
			data-history-open="<?= escape($status['history']) ?>"
			data-history-title="<?= escape(__('history:heading')) ?>">
			<?= Icon::render('clock-history') ?>
			<?= escape(__('history:all')) ?>
		</button>
	<?php endif ?>
</section>
