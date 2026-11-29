<?php

use Cosray\Panel\Icon;
use Cosray\Panel\NodeStatus;

use function Cosray\escape;

// The status tab's history: the node's earlier versions, newest first, as a
// timeline joined like the status marks above it. A version's marker is a
// ring, filled for the one that created the node; the version visitors last
// saw has the online mark, a discarded draft the idle draft mark, each with
// its label above when. Below when: by whom and the fields it changed. A
// small button loads the version into the editor (node/load-version); a
// locked node, or a user who may not change it, lists the versions without
// it. Below, always, the button that opens the whole history in a dialog.
// Receives: status (the editor's status view).

$status = (array) u($status);
$versions = (array) ($status['versions'] ?? []);
$actions = (bool) ($status['loads'] ?? false);
$asks = ($status['mine'] ?? 'none') !== 'none';
$mark = static fn(string $stage, string $state): string => (
	'<span class="cms-stage-mark" data-stage="' . escape($stage) . '" data-state="' . escape($state) . '">'
	. Icon::render(NodeStatus::icon($stage, $state))
	. '</span>'
);
?>
<section class="cms-status-history" aria-labelledby="editor-history-title">
	<h3 id="editor-history-title" class="cms-status-summary-heading"><?= escape(__('history:heading')) ?></h3>
	<?php if ($versions !== []): ?>
		<ol class="cms-status-summary-marks cms-status-history-list">
			<?php foreach ($versions as $version): ?>
				<?php $kind = (string) $version['kind']; ?>
				<li class="cms-status-summary-item cms-status-history-item" data-kind="<?= escape($kind) ?>">
					<span class="cms-status-history-marker" aria-hidden="true">
						<?php if ($kind === 'online'): ?>
							<?= $mark('main', 'published') ?>
						<?php elseif ($kind === 'discarded'): ?>
							<?= $mark('draft', 'none') ?>
						<?php else: ?>
							<span class="cms-status-history-dot"></span>
						<?php endif ?>
					</span>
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
							'class' => 'cms-button cms-button-secondary cms-button-small cms-status-history-load',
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
			<?= Icon::render('clock-history') ?>
			<?= escape(__('history:all')) ?>
		</button>
	<?php endif ?>
</section>
