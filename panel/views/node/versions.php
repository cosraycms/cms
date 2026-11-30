<?php

use Cosray\Panel\Icon;

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, as a
// timeline joined like the status marks above it, each with its marker
// (node/history-marker); the version visitors last saw and a discarded
// draft have their label above when. Below, at full width: by whom and the
// fields it changed. A quiet button on the first line opens the history
// dialog at the version, compared with the current state; loading it into
// the editor happens there. The timeline ends, always, in a row that tells
// how many entries the history has, with the button that opens all of it
// in the dialog.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
$history = is_string($status['history'] ?? null) ? $status['history'] : null;
?>
<section class="cms-status-history" aria-labelledby="editor-history-title">
	<h3 id="editor-history-title" class="cms-status-summary-heading"><?= escape(__('history:heading')) ?></h3>
	<?php if ($versions !== [] || $history !== null): ?>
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
			<?php if ($history !== null): ?>
				<li class="cms-timeline-item cms-status-history-whole">
					<span class="cms-history-marker" data-marker="whole" aria-hidden="true"><?= Icon::render('clock-history') ?></span>
					<span class="cms-status-history-total"><?= escape(__n(
						'history:total',
						'history:total-plural',
						(int) ($status['entries'] ?? 0),
					)) ?></span>
					<button
						type="button"
						class="cms-button cms-button-secondary cms-button-quiet cms-button-tiny cms-status-history-all"
						data-history-open="<?= escape($history) ?>"
						data-history-title="<?= escape(__('history:heading')) ?>">
						<?= escape(__('history:all')) ?>
					</button>
				</li>
			<?php endif ?>
		</ol>
	<?php endif ?>
</section>
