<?php

// What an embedded editor shows in place of a page it refuses or does not
// know. The button, like Escape, asks the frame to close the editor. The
// card is the login page's, whose styles its wrapper brings along.

use function Cosray\escape;

$this->layout('layer/embed');
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;
$uid = u($uid ?? null);

?>
<div class="cms-login">
	<section
		class="cms-login-card"
		aria-labelledby="embed-unavailable-title"
		data-embed
		<?php if (is_string($uid)): ?>
			data-embed-uid="<?= escape($uid) ?>"
		<?php endif ?>
		data-embed-origins='<?= json_encode(u($origins ?? []), $jsonFlags) ?>'>
		<header class="cms-login-head">
			<h1 id="embed-unavailable-title"><?= escape(__('auth:embed-unavailable-title')) ?></h1>
		</header>
		<p class="cms-login-intro" role="status"><?= escape(__('auth:embed-unavailable')) ?></p>
		<button class="cms-button cms-button-primary cms-login-submit" type="button" data-embed-cancel><?= escape(__(
			'common:close',
		)) ?></button>
	</section>
</div>
