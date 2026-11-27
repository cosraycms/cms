<?php

use function Cosray\escape;

$form = (string) u($form);
?>
<div class="cms-modal-body">
	<label for="test-plugin-plan">When</label>
	<input id="test-plugin-plan" class="cms-input" type="datetime-local" name="due" data-test-online="<?= u($online)
		? 'yes'
		: 'no' ?>" />
</div>
<footer class="cms-modal-footer">
	<button type="submit" class="cms-button cms-button-primary" form="<?= escape($form) ?>">Plan</button>
</footer>
