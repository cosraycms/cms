<?php

// Where an embedded editor lands once its session is unknown or over. The
// embed behavior tells the frame, which can open a new session.

use function Cosray\escape;

$this->layout('layer/embed');
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;

?>
<div class="cms-login">
	<section
		class="cms-login-card"
		aria-labelledby="embed-expired-title"
		data-embed
		data-embed-expired
		data-embed-origins='<?= json_encode(u($origins ?? []), $jsonFlags) ?>'>
		<header class="cms-login-head">
			<h1 id="embed-expired-title"><?= escape(__('auth:expired-title')) ?></h1>
		</header>
		<p class="cms-login-intro" role="status"><?= escape(__('auth:embed-expired')) ?></p>
	</section>
</div>
