<?php

use Cosray\Panel\EntrySummary;

$index = u($index);
$rowData = u($rowData ?? null);
$rowData = is_array($rowData) ? $rowData : null;
$entryType = (array) u($entryType);
$name = (string) u($name);
$id = (string) u($id);
$assets = (array) (u($assets ?? null) ?? []);
$defaultLocale = (string) u($defaultLocale);

$rowName = "{$name}[{$index}]";
$rowId = "{$id}-{$index}";
$uid = is_string($rowData['uid'] ?? null) ? $rowData['uid'] : '';
$fieldsData = is_array($rowData['fields'] ?? null) ? $rowData['fields'] : [];
$label = (string) ($entryType['label'] ?? __('field:item'));
$summary = EntrySummary::of($entryType, $fieldsData, $assets, $defaultLocale);

// Stored rows start collapsed; a stamped row is empty and wants input.
$open = $rowData === null;
$readonly = (bool) (u($readonly ?? null) ?? false);
?>
<div class="cms-entries-row" data-repeater-row data-row-label="<?= $this->escape($label) ?>">
	<div class="cms-entries-summary">
		<?php if (!$readonly): ?>
			<span class="cms-entries-grip" data-repeater-grip title="<?= $this->escape(__('field:drag-item')) ?>">
				<?= \Cosray\Panel\Icon::render('grip-vertical') ?>
			</span>
		<?php endif ?>
		<button
			type="button"
			class="cms-entries-opener"
			data-repeater-collapse
			aria-expanded="<?= $open ? 'true' : 'false' ?>"
			aria-controls="<?= $this->escape("{$rowId}-form") ?>">
			<?php if ($summary->hasImage): ?>
				<span class="cms-entries-thumb">
					<?php if ($summary->thumb !== null): ?>
						<img src="<?= $this->escape($summary->thumb) ?>" alt="" />
					<?php endif ?>
				</span>
			<?php endif ?>
			<span class="cms-entries-texts">
				<?php // Each line names the sub-field it came from, so the

				// behavior refreshes only that line while its input changes. ?>
				<span
					class="cms-entries-title"
					data-repeater-title="<?= $this->escape((string) $summary->primaryField) ?>"
					data-fallback="<?= $this->escape($label) ?>"><?= $this->escape(
						$summary->primary ?? $label,
					) ?></span>
				<span
					class="cms-entries-subtitle"
					data-repeater-subtitle="<?= $this->escape((string) $summary->secondaryField) ?>"><?= $this->escape(
						(string) $summary->secondary,
					) ?></span>
			</span>
		</button>
		<?php if (!$readonly): ?>
			<button type="button" class="cms-entries-kebab"
				popovertarget="<?= $this->escape("{$rowId}-actions") ?>"
				aria-haspopup="menu" aria-label="<?= $this->escape(__('field:item-actions')) ?>">
				<?= \Cosray\Panel\Icon::render('three-dots-vertical') ?>
			</button>
			<div id="<?= $this->escape("{$rowId}-actions") ?>" class="cms-action-menu"
				popover="auto" data-action-menu data-align="end">
					<button type="button" data-repeater-move="up">
						<?= $this->escape(__('common:move-up')) ?>
					</button>
					<button type="button" data-repeater-move="down">
						<?= $this->escape(__('common:move-down')) ?>
					</button>
					<button type="button" class="cms-action-menu-danger" data-repeater-remove>
						<?= $this->escape(__('field:remove-item')) ?>
					</button>
			</div>
		<?php endif ?>
	</div>
	<input
		type="hidden"
		data-repeater-uid
		name="<?= $this->escape("{$rowName}[uid]") ?>"
		value="<?= $this->escape($uid) ?>" />
	<input
		type="hidden"
		name="<?= $this->escape("{$rowName}[type]") ?>"
		value="<?= $this->escape((string) $entryType['type']) ?>" />
	<div
		class="cms-entries-form"
		id="<?= $this->escape("{$rowId}-form") ?>"
		data-repeater-body
		<?= $open ? '' : 'hidden' ?>>
		<div class="cms-fields">
			<?php $this->include('field/row-fields', [
				'type' => $entryType,
				'fieldsData' => $fieldsData,
				'rowName' => $rowName,
				'rowId' => $rowId,
				'readonly' => $readonly,
			]) ?>
		</div>
	</div>
</div>
