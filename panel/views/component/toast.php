<?php

use function Cosray\escape;

// A toast a response adds to the document's region out of band; lib/toast.js
// turns it into a closable one, and on a full page load moves it there first.
// An action, given, is its one button, whose attributes say what it does,
// such as opening the history at a version.
// Receives: kind (success, info, warning or error), message, action
// (optional: label and attributes).

$kind = (string) u($kind ?? 'info');
$message = (string) u($message);
$action = u($action ?? null);
?>
<div hx-swap-oob="beforeend:#cms-toasts" hidden>
	<div data-toast="<?= escape($kind) ?>"><?= escape($message) ?><?php if (is_array($action)): ?><button
			type="button"
			<?php foreach ((array) ($action['attributes'] ?? []) as $name => $value): ?>
				<?= escape((string) $name) ?>="<?= escape((string) $value) ?>"
			<?php endforeach ?>><?= escape((string) ($action['label'] ?? '')) ?></button><?php endif ?></div>
</div>
