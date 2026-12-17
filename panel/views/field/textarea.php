<?php

use function Cosray\escape;

$field = (array) u($field);
$control = (array) u($control);
$value = u($value ?? '');
$value = is_scalar($value) ? (string) $value : '';
$iframe = ($control['name'] ?? '') === 'iframe';
$placeholder = $field['placeholder'] ?? null;
$lines = $field['lines'] ?? null;
$rows = is_int($lines) && $lines > 0 ? $lines : 1;
$fallbackPreview ??= false;
// An iframe's code has no language of its own.
$lang = $iframe ? null : u($lang ?? null);
?>
<textarea
	<?= $fallbackPreview ? 'data-fallback-input data-schema-placeholder="' . escape((string) $placeholder) . '"' : '' ?>
	class="cms-textarea<?= $iframe ? ' cms-textarea-code' : '' ?>"
	id="<?= escape($id) ?>"
	name="<?= escape($name) ?>"
	<?= is_string($placeholder) && $placeholder !== '' ? 'placeholder="' . escape($placeholder) . '"' : '' ?>
	<?= is_string($lang) && $lang !== '' ? 'lang="' . escape($lang) . '"' : '' ?>
	rows="<?= $rows ?>"
	style="--rows: <?= $rows ?>"
	<?= isset($field['descriptionId']) ? 'aria-describedby="' . escape((string) $field['descriptionId']) . '"' : '' ?>
	<?= $field['required'] ?? false ? 'required' : '' ?>
	<?= $field['immutable'] ?? false ? 'readonly' : '' ?>><?= escape($value) ?></textarea>
