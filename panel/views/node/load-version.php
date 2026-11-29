<?php

use function Cosray\escape;

// The action that loads an earlier version into the editor as the user's
// unsaved edits, and the question it asks first while the user holds some,
// as loading replaces them: status.js makes it a button that opens the
// question then and a submit of #node-editor-history otherwise.
// Receives: url (where loading posts), date (the version's, as "the version
// of" names it), question (the question's id), asks (whether the user holds
// unsaved edits), class and label (the button's).

$url = (string) u($url);
$date = (string) u($date);
$question = (string) u($question);
$asks = (bool) u($asks);
?>
<button
	type="<?= $asks ? 'button' : 'submit' ?>"
	class="<?= escape((string) u($class)) ?>"
	form="node-editor-history"
	formaction="<?= escape($url) ?>"
	popovertarget="<?= escape($question) ?>"
	aria-label="<?= escape(__('history:load-label', ['date' => $date])) ?>"
	data-asks-mine
	data-history-load>
	<?= escape((string) u($label)) ?>
</button>
<div
	id="<?= escape($question) ?>"
	class="cms-popconfirm"
	popover="auto"
	role="dialog"
	aria-labelledby="<?= escape($question) ?>-title"
	data-confirm
	data-align="end">
	<h2 id="<?= escape($question) ?>-title" class="cms-popconfirm-title"><?= escape(__('history:load-confirm')) ?></h2>
	<p><?= escape(__('history:load-confirm-text', ['date' => $date])) ?></p>
	<div class="cms-popconfirm-buttons">
		<button type="button" class="cms-button cms-button-secondary" data-confirm-cancel data-confirm-focus>
			<?= escape(__('editor:cancel')) ?>
		</button>
		<button type="submit" class="cms-button cms-button-primary" form="node-editor-history" formaction="<?= escape($url) ?>">
			<?= escape(__('history:load-confirm-button')) ?>
		</button>
	</div>
</div>
