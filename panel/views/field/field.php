<?php

use function Cosray\escape;

// Wrapper for a single field: label, control variants and description.
// Cross-cutting concerns live here — control views only render their
// input. Receives: field, data, locales, defaultLocale.

$field = (array) u($field);
$data = (array) (u($data ?? null) ?? []);
$locales = (array) u($locales);
$defaultLocale = (string) $defaultLocale;
$node = (string) ($node ?? '');
$assets = (array) (u($assets ?? null) ?? []);
$gridStyle = (string) ($gridStyle ?? '');
$pathSource = (bool) (u($pathSource ?? null) ?? false);
$changed = (bool) (u($changed ?? null) ?? false);

$control = $field['control'] ?? ['name' => '', 'props' => []];
$controlName = (string) ($control['name'] ?? '');
$fieldName = (string) ($field['name'] ?? '');

// Entries rows re-enter this wrapper with a deeper root; top-level
// fields keep the default derivation from the field name.
$nameRoot = (string) ($nameRoot ?? "content[{$fieldName}]");
$idRoot = (string) ($idRoot ?? "field-{$fieldName}");
$value = $data['value'] ?? [];
$value = is_array($value) ? $value : [];

// Primitives render once per locale and the screen's content-language
// selector shows one variant; element controls receive the whole locale
// map and handle locales internally. A blocks field has one row list per
// locale only in asymmetric mode; a symmetric list is shared and its rows
// translate their own sub-fields. The only field of a block renders its
// label for screen readers only — the block's own label already names it.
// A block also takes its sub-fields' meta groups into its settings dialog,
// so a sub-field renders no meta button there.
$ownMeta = (bool) (u($ownMeta ?? null) ?? true);
$bareLabel = (bool) (u($bareLabel ?? null) ?? false);
$localized = ['text', 'textarea', 'iframe', 'youtube'];
$translate = (bool) ($field['translate'] ?? false);
$asymmetric = $controlName === 'blocks' && ($field['translateMode'] ?? null) === 'asymmetric';
$variants = $translate && (in_array($controlName, $localized, true) || $asymmetric);
$fallbackPreview = $translate && in_array($controlName, $localized, true);
$neutral = 'zxx';
$columns = $controlName === 'blocks'
	? \Cosray\Field\Blocks::storedColumns($data['columns'] ?? null, (int) ($control['props']['columns'] ?? 1))
	: 0;

$labelFor = $idRoot . '-' . ($variants ? $defaultLocale : $neutral);
$description = $field['description'] ?? null;

// Controls point aria-describedby at the description; element controls
// read the id from their field.
if (is_string($description) && $description !== '') {
	$field['descriptionId'] = "{$idRoot}-description";
}
$required = (bool) ($field['required'] ?? false);
$immutable = (bool) ($field['immutable'] ?? false);
$when = $field['when'] ?? null;
$metaControl = $ownMeta ? $field['metaControl'] ?? null : null;
// Controls that report being required themselves, so the label's word
// would be announced twice.
$announcesRequired = in_array(
	$controlName,
	['text', 'number', 'date', 'time', 'datetime', 'color', 'textarea', 'iframe', 'youtube', 'checkbox', 'option'],
	true,
) || in_array($control['props']['tag'] ?? null, ['cosray-richtext', 'cosray-code', 'cosray-reference'], true);
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
?>

<div
	class="cms-field<?= $pathSource ? ' cms-path-source' : '' ?>"
	<?= $gridStyle !== '' ? 'style="' . escape($gridStyle) . '"' : '' ?>
	data-field="<?= escape($fieldName) ?>"
	<?= $fallbackPreview && is_scalar($value[$neutral] ?? null)
		? 'data-fallback-neutral="' . escape((string) $value[$neutral]) . '"'
		: '' ?>
	data-meta-owner
	<?= $required ? 'data-required="true"' : '' ?>
	<?= $immutable ? 'data-readonly="true"' : '' ?>
	<?= is_array($when) ? "data-when='" . json_encode($when, $jsonFlags) . "'" : '' ?>>
	<?php // Kept in the tree when hidden: the control needs its name. The
	// buttons stay outside the label, which would otherwise name the control. ?>
	<div class="cms-field-label<?= $bareLabel && !is_array($metaControl) ? ' cms-sr-only' : '' ?>">
		<label
			id="<?= escape($labelFor) ?>-label"
			for="<?= escape($labelFor) ?>"
			<?= $variants ? 'data-locale-label-for="' . escape($idRoot) . '"' : '' ?>
			<?= $bareLabel ? 'class="cms-sr-only"' : '' ?>>
			<span class="cms-field-name"><?= escape((string) ($field['label'] ?? $fieldName)) ?></span>
			<?php // A field the editor cannot change is never also required of them. ?>
			<?php if ($immutable): ?>
				<span class="cms-field-state"><?= escape(__('field:readonly')) ?></span>
			<?php elseif ($required): ?>
				<span class="cms-field-requirement"<?= $announcesRequired ? ' aria-hidden="true"' : '' ?>><?= escape(
					__('field:required'),
				) ?></span>
			<?php endif ?>
			<?php if ($changed): ?>
				<span class="cms-changed" data-restored-mark><?= escape(__('editor:changed')) ?></span>
			<?php endif ?>
		</label>
		<?php if (is_array($metaControl)): ?>
			<button type="button" class="cms-field-button" data-dialog-open="meta">
				<?= escape(__('field:meta')) ?>
			</button>
		<?php endif ?>
		<?php if ($controlName === 'blocks'): ?>
			<?php // The layout-preview behavior posts the form and opens the shared dialog. ?>
			<button type="button" class="cms-field-button cms-field-layout-preview" data-layout-preview="<?= escape($fieldName) ?>">
				<?= escape(__('editor:layout-preview')) ?>
			</button>
		<?php endif ?>
	</div>
	<div class="cms-field-body">
		<?php if ($controlName === 'blocks'): ?>
			<?php // The grid the blocks were placed on is saved with them. ?>
			<input
				type="hidden"
				name="<?= escape("{$nameRoot}[columns]") ?>"
				value="<?= $columns ?>" />
		<?php endif ?>
		<div class="cms-field-control">
			<?php if ($variants): ?>
				<?php foreach ($locales as $locale): ?>
					<div
						class="cms-locale-variant"
						data-locale="<?= escape($locale['id']) ?>"
						<?= $asymmetric ? 'data-blocks-locale' : '' ?>
						<?= $locale['id'] === $defaultLocale ? '' : 'hidden' ?>>
						<?php // Required applies to the default locale only — the same

						// rule the server-side shape validates. ?>
						<?php $this->include('field/control', [
							'field' => ['required' => $locale['id'] === $defaultLocale && $required] + $field,
							'control' => $control,
							'id' => "{$idRoot}-{$locale['id']}",
							'name' => "{$nameRoot}[value][{$locale['id']}]",
							'nameRoot' => $nameRoot,
							'value' => $value[$locale['id']] ?? null,
							'data' => $data,
							'node' => $node,
							'locales' => $locales,
							'defaultLocale' => $defaultLocale,
							'assets' => $assets,
							'fallbackPreview' => $fallbackPreview,
							// Spelling, hyphenation and speech follow the text's language, not the panel's.
							'lang' => str_replace('_', '-', (string) $locale['id']),
						]) ?>
						<?php if ($fallbackPreview): ?>
							<span
								class="cms-locale-variant-source"
								data-fallback-source
								data-template="<?= escape(__('field:fallback-from', ['language' => '{language}'])) ?>"
								data-neutral="<?= escape(__('field:fallback-shared')) ?>"
								hidden></span>
						<?php elseif ($asymmetric): ?>
							<span
								class="cms-locale-variant-source"
								data-blocks-fallback-source
								data-template="<?= escape(__('field:fallback-from', ['language' => '{language}'])) ?>"
								hidden></span>
						<?php endif ?>
					</div>
				<?php endforeach ?>
			<?php else: ?>
				<?php $this->include('field/control', [
					'field' => $field,
					'control' => $control,
					'id' => "{$idRoot}-{$neutral}",
					'name' => "{$nameRoot}[value][{$neutral}]",
					'nameRoot' => $nameRoot,
					'value' => $value[$neutral] ?? null,
					'data' => $data,
					'node' => $node,
					'locales' => $locales,
					'defaultLocale' => $defaultLocale,
					'assets' => $assets,
					'fallbackPreview' => false,
				]) ?>
			<?php endif ?>
		</div>
		<?php if (is_string($description) && $description !== ''): ?>
			<div class="cms-field-description" id="<?= escape($idRoot) ?>-description"><?= escape($description) ?></div>
		<?php endif ?>
	</div>
	<?php if (is_array($metaControl)): ?>
		<?php $this->component('component/dialog', [
			'name' => 'meta',
			'size' => 'compact',
			'title' => ($field['label'] ?? $fieldName) . ' — ' . __('field:meta'),
		]) ?>
			<div class="cms-modal-body cms-settings">
			<?php $this->include('field/meta', [
				'field' => $field,
				'control' => $metaControl,
				'meta' => $data['meta'] ?? null,
				'id' => "{$idRoot}-meta",
				'nameRoot' => $nameRoot,
			]) ?>
			</div>
		<?php $this->end() ?>
	<?php endif ?>
</div>
