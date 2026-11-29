<?php

use function Cosray\escape;

// The history dialog, loaded into a modal by versions.js: every entry of
// the node, newest first and a page at a time, as a vertical list of tabs
// (tabs.js) on a timeline, each with its marker (node/history-marker), beside
// the chosen entry's detail, a place of its own. An entry with a revision
// can be chosen and is a card; a status change alone is a single quiet line
// that cannot. With `page`, only the next page, which the open dialog appends
// out of band. Once the oldest entries are shown, a line says when earlier
// status changes went unrecorded.
// The detail of an entry with a revision offers the baselines to compare it
// with and loads the comparison (versions.js, node-history-diff).
// Receives: title, entries (HistoryEntries rows with `load`, `diff` and
// `baselines`), chosen (the entry's id), page, more (the next page's
// address), complete, loads (the user may load a version), asks (the user
// holds unsaved edits), against (the baseline asked for).

$entries = (array) u($entries);
$chosen = u($chosen ?? null);
$page = (bool) u($page);
$more = u($more ?? null);
$complete = (bool) u($complete);
$loads = (bool) u($loads);
$asks = (bool) u($asks);
$title = (string) u($title);
$against = u($against ?? null);
$focusable = $chosen ?? (array_find($entries, static fn(array $entry): bool => $entry['revision'] !== null)['id'] ?? null);

$tabs = function () use ($entries, $chosen, $focusable, $page): void {
	foreach ($entries as $index => $entry) {
		$id = (string) $entry['id'];
		$meta = is_string($entry['actor']) && $entry['actor'] !== ''
			? "{$entry['when']} · {$entry['actor']}"
			: (string) $entry['when'];
		?>
		<li role="presentation" class="cms-timeline-item cms-history-item" <?= $entry['revision'] === null ? 'data-row="status"' : '' ?>>
			<?php $this->include('node/history-marker', ['marker' => $entry['marker']]) ?>
			<?php if ($entry['revision'] !== null): ?>
				<button
					type="button"
					role="tab"
					class="cms-history-tab"
					id="cms-history-tab-<?= escape($id) ?>"
					aria-controls="cms-history-entry-<?= escape($id) ?>"
					aria-selected="<?= $id === $chosen ? 'true' : 'false' ?>"
					tabindex="<?= $id === $focusable && !$page ? '0' : '-1' ?>"
					<?= $page && $index === 0 ? 'data-history-page' : '' ?>>
			<?php else: ?>
				<div role="tab" class="cms-history-tab" aria-disabled="true">
			<?php endif ?>
				<span class="cms-history-what"><?= escape((string) $entry['what']) ?></span>
				<span class="cms-history-meta"><?= escape($meta) ?></span>
				<?php // Shown above, named after: the tab's name keeps what happened first. ?>
				<?php if (is_string($entry['label'])): ?>
					<span class="cms-history-label" <?= $entry['marker'] === 'online' ? 'data-online' : '' ?>><?= escape($entry['label']) ?></span>
				<?php endif ?>
			<?= $entry['revision'] !== null ? '</button>' : '</div>' ?>
		</li>
		<?php
	}
};

$details = function () use ($entries, $chosen, $loads, $asks): void {
	foreach ($entries as $entry) {
		if ($entry['revision'] === null) {
			continue;
		}

		$id = (string) $entry['id'];
		?>
		<section
			role="tabpanel"
			class="cms-history-detail"
			id="cms-history-entry-<?= escape($id) ?>"
			aria-labelledby="cms-history-tab-<?= escape($id) ?>"
			<?= $id === $chosen ? '' : 'hidden' ?>>
			<div class="cms-history-detail-head">
				<?php $this->include('node/history-marker', ['marker' => $entry['marker']]) ?>
				<div class="cms-history-detail-body">
					<?php if (is_string($entry['label'])): ?>
						<span class="cms-history-label" <?= $entry['marker'] === 'online' ? 'data-online' : '' ?>><?= escape($entry['label']) ?></span>
					<?php endif ?>
					<h3 class="cms-history-detail-title"><?= escape((string) $entry['what']) ?></h3>
					<p class="cms-history-detail-meta"><?= escape(is_string($entry['actor']) && $entry['actor'] !== ''
						? "{$entry['full']} · {$entry['actor']}"
						: (string) $entry['full']) ?></p>
					<?php if (is_string($entry['saved'])): ?>
						<p class="cms-history-detail-meta"><?= escape($entry['saved']) ?></p>
					<?php endif ?>
				</div>
				<?php if ($loads && is_string($entry['load'])): ?>
					<div class="cms-history-detail-actions">
						<?php $this->include('node/load-version', [
							'url' => $entry['load'],
							'date' => (string) $entry['date'],
							'question' => 'cms-history-load-' . $id,
							'asks' => $asks,
							'class' => 'cms-button cms-button-secondary',
							'label' => __('history:load-confirm-button'),
						]) ?>
					</div>
				<?php endif ?>
			</div>
			<?php if ($entry['baselines'] !== []): ?>
				<div class="cms-diff-against">
					<span class="cms-diff-against-label" id="cms-history-against-<?= escape($id) ?>"><?= escape(__('history:against')) ?></span>
					<div class="cms-diff-switch" role="group" aria-labelledby="cms-history-against-<?= escape($id) ?>">
						<?php foreach ($entry['baselines'] as $kind => $revision): ?>
							<button
								type="button"
								class="cms-diff-switch-option"
								aria-pressed="false"
								data-against="<?= escape((string) $kind) ?>"
								data-revision="<?= (int) $revision ?>">
								<?= escape(match ($kind) {
									'previous' => __('history:against-previous'),
									'online' => __('history:against-online'),
									default => __('history:against-current'),
								}) ?>
							</button>
						<?php endforeach ?>
					</div>
				</div>
			<?php endif ?>
			<?php // What changed by name, at once; the comparison replaces it once loaded. ?>
			<div
				class="cms-history-detail-changes"
				<?= is_string($entry['diff']) && $entry['baselines'] !== [] ? 'data-diff="' . escape($entry['diff']) . '"' : '' ?>
				data-diff-failed="<?= escape(__('history:diff-failed')) ?>">
				<?php if ($entry['changes'] !== []): ?>
					<h4 class="cms-history-detail-heading"><?= escape(__('history:changed-fields')) ?></h4>
					<ul class="cms-history-detail-list">
						<?php foreach ($entry['changes'] as $name): ?>
							<li><?= escape((string) $name) ?></li>
						<?php endforeach ?>
					</ul>
				<?php elseif (is_string($entry['note'])): ?>
					<p class="cms-history-detail-note"><?= escape($entry['note']) ?></p>
				<?php endif ?>
			</div>
			<p
				class="cms-sr-only"
				role="status"
				data-diff-status
				data-loading="<?= escape(__('history:diff-loading')) ?>"
				data-loaded="<?= escape(__('history:diff-loaded')) ?>"></p>
			<?php if ($entry['online'] !== []): ?>
				<h4 class="cms-history-detail-heading"><?= escape(__('status:online')) ?></h4>
				<ul class="cms-history-detail-list">
					<?php foreach ($entry['online'] as $period): ?>
						<li><?= escape((string) $period) ?></li>
					<?php endforeach ?>
				</ul>
			<?php endif ?>
		</section>
		<?php
	}
};

$footer = function () use ($more, $complete, $page): void {
	?>
	<div id="cms-history-more" class="cms-history-more" <?= $page ? 'hx-swap-oob="true"' : '' ?>>
		<?php if (is_string($more)): ?>
			<button type="button" class="cms-button cms-button-secondary cms-button-small" hx-get="<?= escape($more) ?>" hx-swap="none">
				<?= escape(__('history:older')) ?>
			</button>
		<?php elseif (!$complete): ?>
			<p class="cms-history-incomplete"><?= escape(__('history:incomplete')) ?></p>
		<?php endif ?>
	</div>
	<?php
};
?>
<?php if ($page): ?>
	<div hx-swap-oob="beforeend:#cms-history-list"><?php $tabs() ?></div>
	<div hx-swap-oob="beforeend:#cms-history-details"><?php $details() ?></div>
	<?php $footer() ?>
<?php else: ?>
	<?php $this->include('component/modal-header', ['title' => $title]) ?>
	<div class="cms-modal-body cms-history" data-tabs data-history <?= is_string($against) ? 'data-history-against="' . escape($against) . '"' : '' ?>>
		<div class="cms-history-entries">
			<ol id="cms-history-list" class="cms-timeline cms-history-list" role="tablist" aria-orientation="vertical" aria-label="<?= escape($title) ?>">
				<?php $tabs() ?>
			</ol>
			<?php $footer() ?>
		</div>
		<div id="cms-history-details" class="cms-history-details"><?php $details() ?></div>
	</div>
<?php endif ?>
