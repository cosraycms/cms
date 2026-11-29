<?php

use function Cosray\escape;

// How one locale of a field changed: values old → new, a text with its
// removed and added words, rich text by paragraph with unchanged runs
// collapsed, items by thumbnail or name, rows of blocks or entries with
// their own changed fields.
// Receives: detail (a Panel\Comparison detail view), level (the field
// heading's, for the fields of rows).

$detail = (array) u($detail);
$level = (int) u($level);
$said = ['del' => __('history:diff-removed'), 'ins' => __('history:diff-added'), 'span' => ''];
$rule = __('history:diff-rule');
$chip = static fn(string $text, string $tone = ''): string => (
	'<span class="cms-diff-chip"' . ($tone === '' ? '' : ' data-tone="' . escape($tone) . '"') . '>' . escape($text) . '</span>'
);
?>
<?php if ($detail['kind'] === 'values'): ?>
	<p class="cms-diff-values"><?php $this->include('node/diff/pair', ['before' => $detail['before'], 'after' => $detail['after']]) ?></p>
<?php elseif ($detail['kind'] === 'words'): ?>
	<?php if ($detail['whole']): ?>
		<?php foreach ($detail['segments'] as $segment): ?>
			<p class="cms-diff-text" data-block><?php $this->include('node/diff/segments', ['segments' => [$segment]]) ?></p>
		<?php endforeach ?>
	<?php else: ?>
		<p class="cms-diff-text" <?= $detail['block'] ? 'data-block' : '' ?>><?php $this->include('node/diff/segments', ['segments' => $detail['segments']]) ?></p>
	<?php endif ?>
<?php elseif ($detail['kind'] === 'document'): ?>
	<div class="cms-diff-document">
		<?php foreach ($detail['blocks'] as $block): ?>
			<?php if (isset($block['run'])): ?>
				<p class="cms-diff-run"><?= escape(__n('history:diff-unchanged-parts', 'history:diff-unchanged-parts-plural', (int) $block['run'])) ?></p>
			<?php else: ?>
				<div
					class="cms-diff-part"
					data-type="<?= escape((string) $block['type']) ?>"
					data-kind="<?= escape((string) $block['kind']) ?>"
					<?= is_int($block['level']) ? 'data-level="' . $block['level'] . '"' : '' ?>
					<?= $block['quote'] ? 'data-quote' : '' ?>>
					<?php if ($block['list'] !== null): ?>
						<span class="cms-diff-bullet" aria-hidden="true"><?= $block['number'] === null ? '•' : escape($block['number'] . '.') ?></span>
					<?php endif ?>
					<?php if ($block['type'] === 'horizontalRule'): ?>
						<?php $tag = match ($block['kind']) { 'removed' => 'del', 'added' => 'ins', default => 'span' }; ?>
						<<?= $tag ?> class="cms-diff-rule"><span class="cms-sr-only"><?= escape(trim($said[$tag] . ' ' . $rule)) ?></span></<?= $tag ?>>
					<?php else: ?>
						<span class="cms-diff-part-text"><?php $this->include('node/diff/segments', ['segments' => $block['segments']]) ?></span>
					<?php endif ?>
					<?php if ($block['kind'] === 'formatted'): ?>
						<?= $chip(__('history:diff-formatted')) ?>
					<?php endif ?>
				</div>
			<?php endif ?>
		<?php endforeach ?>
	</div>
<?php elseif ($detail['kind'] === 'items'): ?>
	<?php if ($detail['reordered']): ?>
		<p class="cms-diff-note"><?= $chip(__('history:diff-reordered')) ?></p>
	<?php endif ?>
	<?php if ($detail['items'] !== []): ?>
		<ul class="cms-diff-items">
			<?php foreach ($detail['items'] as $item): ?>
				<?php $tag = match ($item['kind']) { 'removed' => 'del', 'added' => 'ins', default => 'span' }; ?>
				<li class="cms-diff-item" data-kind="<?= escape((string) $item['kind']) ?>">
					<<?= $tag ?> class="cms-diff-item-name">
						<?php if ($tag !== 'span'): ?>
							<span class="cms-sr-only"><?= escape($said[$tag]) ?></span>
						<?php endif ?>
						<?php if (is_string($item['thumb'])): ?>
							<img class="cms-diff-thumb" src="<?= escape($item['thumb']) ?>" alt="" />
						<?php endif ?>
						<span><?= escape((string) $item['name']) ?></span>
						<?php if ($item['gone']): ?>
							<span class="cms-diff-gone"><?= escape(__('history:diff-gone')) ?></span>
						<?php endif ?>
					</<?= $tag ?>>
					<?php foreach ($item['meta'] as $line): ?>
						<?php $this->include('node/diff/line', ['line' => $line]) ?>
					<?php endforeach ?>
				</li>
			<?php endforeach ?>
		</ul>
	<?php endif ?>
<?php elseif ($detail['kind'] === 'rows'): ?>
	<ul class="cms-diff-rows">
		<?php foreach ($detail['rows'] as $row): ?>
			<li class="cms-diff-row" data-kind="<?= escape((string) $row['kind']) ?>">
				<?php
				$head = '<span class="cms-diff-row-name">' . escape((string) $row['label']) . '</span>'
					. match ($row['kind']) {
						'added' => $chip(__('history:diff-added-chip'), 'added'),
						'removed' => $chip(__('history:diff-removed-chip'), 'removed'),
						'changed' => $chip(__('history:diff-changed-chip')),
						default => '',
					}
					. ($row['moved'] ? $chip(__('history:diff-moved-chip')) : '')
					. ($row['layout'] ? '<span class="cms-diff-row-note">' . escape(__('history:diff-layout')) . '</span>' : '');
				?>
				<?php if (in_array($row['kind'], ['added', 'removed'], true) && $row['fields'] !== []): ?>
					<details class="cms-diff-row-content">
						<summary class="cms-diff-row-head"><?= $head ?></summary>
						<?php $this->include('node/diff/fields', ['fields' => $row['fields'], 'level' => $level + 1]) ?>
					</details>
				<?php else: ?>
					<div class="cms-diff-row-head"><?= $head ?></div>
					<?php if (is_array($row['retyped'])): ?>
						<?php $this->include('node/diff/line', ['line' => $row['retyped']]) ?>
					<?php endif ?>
					<?php $this->include('node/diff/fields', ['fields' => $row['fields'], 'level' => $level + 1]) ?>
				<?php endif ?>
				<?php foreach ($row['meta'] as $line): ?>
					<?php $this->include('node/diff/line', ['line' => $line]) ?>
				<?php endforeach ?>
			</li>
		<?php endforeach ?>
	</ul>
	<?php if ($detail['unchanged'] > 0): ?>
		<p class="cms-diff-run"><?= escape(__n('history:diff-unchanged-rows', 'history:diff-unchanged-rows-plural', (int) $detail['unchanged'])) ?></p>
	<?php endif ?>
<?php endif ?>
