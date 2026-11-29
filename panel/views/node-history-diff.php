<?php

use function Cosray\escape;

// The comparison the history dialog's detail loads for its chosen entry
// (versions.js): each changed field a section with its label, in the
// editor's order (node/diff/fields), or a line where the baseline holds
// the same. Receives: fields (Panel\Comparison views), same.

$fields = (array) u($fields);
?>
<div class="cms-diff">
	<?php if ((bool) u($same)): ?>
		<p class="cms-diff-same"><?= escape(__('history:diff-none')) ?></p>
	<?php else: ?>
		<?php $this->include('node/diff/fields', ['fields' => $fields, 'level' => 4]) ?>
	<?php endif ?>
</div>
