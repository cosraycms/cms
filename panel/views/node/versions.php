<?php

use Cosray\Panel\Icon;

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, as a
// timeline joined like the status marks above it, each with its marker
// (node/history-marker); the version visitors last saw and a discarded
// draft have their label above when. Below, at full width: by whom and the
// fields it changed. A quiet button on the first line opens the history
// dialog at the version, compared with the current state; loading it into
// the editor happens there. Below, always, the button that opens the whole
// history in the dialog.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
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
					<button
						type="button"
						class="cms-button cms-button-secondary cms-button-quiet cms-button-tiny cms-status-history-compare"
						aria-label="<?= escape(__('history:compare-version-label', ['date' => (string) $version['date']])) ?>"
						data-history-open="<?= escape((string) $version['compare']) ?>"
						data-history-title="<?= escape(__('history:heading')) ?>">
						<?= escape(__('history:compare')) ?>
					</button>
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
