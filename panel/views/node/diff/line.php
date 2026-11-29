<?php

use function Cosray\escape;

// One of a field's, item's or row's own values that changed, such as an
// image's alternative text: its name, then old → new.
// Receives: line (label, before, after).

$line = (array) u($line);
?>
<p class="cms-diff-line">
	<span class="cms-diff-line-label"><?= escape((string) $line['label']) ?>:</span>
	<?php $this->include('node/diff/pair', ['before' => $line['before'], 'after' => $line['after']]) ?>
</p>
