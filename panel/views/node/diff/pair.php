<?php

use function Cosray\escape;

// A value before and after, old → new, the old one removed and the new one
// added; an empty side says so. Removed and added text is <del> and <ins>
// with hidden words that say so, which screen readers announce reliably.
// Receives: before, after (each null or text, color, code).

$before = u($before ?? null);
$after = u($after ?? null);
$said = ['del' => __('history:diff-removed'), 'ins' => __('history:diff-added')];
$value = function (mixed $value, string $tag) use ($said): void {
	if (!is_array($value)) {
		?><span class="cms-diff-empty"><?= escape(__('history:diff-empty')) ?></span><?php

		return;
	}

	$text = (string) $value['text'];
	?><<?= $tag ?> class="cms-diff-mark"><span class="cms-sr-only"><?= escape($said[$tag]) ?> </span><?php if (is_string($value['color'] ?? null)): ?><span class="cms-diff-swatch" style="background-color: <?= escape($value['color']) ?>"></span><?php endif ?><?= ($value['code'] ?? false) ? '<code>' . escape($text) . '</code>' : escape($text) ?></<?= $tag ?>><?php
};
?>
<?php $value($before, 'del') ?> <span class="cms-diff-arrow" aria-hidden="true">→</span> <?php $value($after, 'ins') ?>
