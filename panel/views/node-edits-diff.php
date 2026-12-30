<?php

use function Cosray\escape;

// The dialog the conflict banner opens (edits-diff.js): how the user's
// unsaved edits differ from the state someone saved meanwhile, in the look
// of the history's comparison. Receives: title, fields (Panel\Comparison
// views), same.

$fields = (array) u($fields);
?>
<?php $this->include('component/modal-header', ['title' => (string) $title]) ?>
<div class="cms-modal-body cms-edits-diff" tabindex="-1" data-edits-diff-body>
	<?php if ((bool) u($same)): ?>
		<p class="cms-edits-diff-help"><?= escape(__('history:diff-none')) ?></p>
	<?php else: ?>
		<p class="cms-edits-diff-help"><?= escape(__('editor:conflict-diff-help')) ?></p>
		<div class="cms-diff">
			<?php $this->include('node/diff/fields', ['fields' => $fields, 'level' => 3]) ?>
		</div>
	<?php endif ?>
</div>
