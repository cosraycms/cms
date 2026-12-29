<?php

use Cosray\Maintenance\Notice;
use Cosray\Panel\Icon;

use function Cosray\escape;

// Says that maintenance mode is on and whether this browser can save. It is
// in every document, hidden while the mode is off, so that a page swap can
// patch it and maintenance.js can show it once a request is refused.

$notice = u($maintenance ?? null);
$notice = $notice instanceof Notice ? $notice : null;
$passes = $notice->passes ?? false;
$message = $notice->message ?? null;
$oob = (bool) ($oob ?? false);

?>
<div
	id="cms-maintenance"
	class="cms-maintenance"
	role="status"
	<?= $passes ? 'data-passes' : '' ?>
	<?= $notice === null ? 'hidden' : '' ?>
	<?= $oob ? 'hx-swap-oob="true"' : '' ?>>
	<?= Icon::render('exclamation-triangle') ?>
	<p>
		<?= escape($passes ? __('maintenance:passes') : __('maintenance:refuses')) ?>
		<?php if ($message !== null): ?>
			<span class="cms-maintenance-message"><?= escape($message) ?></span>
		<?php endif ?>
	</p>
</div>
