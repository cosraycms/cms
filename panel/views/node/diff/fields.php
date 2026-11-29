<?php

use function Cosray\escape;

// Changed fields, each a section with its label, its changes per locale,
// named where the site has several, and its own values that changed as
// lines. Rows of blocks and entries show their fields through this view
// again, one heading level down.
// Receives: fields (Panel\Comparison field views), level (the heading's).

$fields = (array) u($fields);
$level = min(6, (int) u($level));
?>
<?php foreach ($fields as $field): ?>
	<section class="cms-diff-field">
		<h<?= $level ?> class="cms-diff-label"><?= escape((string) $field['label']) ?></h<?= $level ?>>
		<?php foreach ($field['locales'] as $locale): ?>
			<?php if (is_string($locale['name'])): ?>
				<p class="cms-diff-locale"><?= escape($locale['name']) ?></p>
			<?php endif ?>
			<?php $this->include('node/diff/detail', ['detail' => $locale['detail'], 'level' => $level]) ?>
		<?php endforeach ?>
		<?php foreach ($field['meta'] as $line): ?>
			<?php $this->include('node/diff/line', ['line' => $line]) ?>
		<?php endforeach ?>
	</section>
<?php endforeach ?>
