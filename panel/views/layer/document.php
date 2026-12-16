<?php

use function Cosray\escape;

$catalog = (array) u(
	$messages ?? ['locale' => (string) ($localeId ?? 'en'), 'domains' => []],
);
$importMap = (array) u($importMap ?? []);
$liveReload = u($liveReload ?? null);
$theme = u($panelCookie ?? null)?->choice('theme');
// The compact layout stacks the shell and scrolls the page as a whole, on a
// narrow or a low screen. A frame its host sizes to the editor's content is
// as low as the layout makes it, so there only the width decides.
$compact = ($fitFrame ?? false) ? '(width < 40rem)' : '(width < 40rem), (height < 30rem)';
$embedding = ($embedded ?? false) ? (($fitFrame ?? false) ? ' data-embedded="fit"' : ' data-embedded') : '';
$jsonFlags = JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT;

?>
<!DOCTYPE html>
<html lang="<?= escape(str_replace('_', '-', (string) ($formatLocale ?? $localeId ?? 'en'))) ?>"<?php if (isset($timezone)): ?> data-timezone="<?= escape((string) $timezone) ?>"<?php endif ?><?php if ($theme !== null): ?> data-theme="<?= escape(
	$theme,
) ?>"<?php endif ?><?= $embedding ?>>
<head>
	<meta charset="UTF-8" />
	<meta name="viewport" content="width=device-width, initial-scale=1.0" />
	<?php // The canvas takes the scheme before the stylesheets load. ?>
	<meta name="color-scheme" content="<?= escape($theme ?? 'light dark') ?>">
	<?php /* Stylesheets and scripts take the compact layout from data-compact,
	 * which this sets before the first paint, so one media query decides it. */ ?>
	<script>(() => {
		const compact = matchMedia(<?= json_encode($compact, $jsonFlags) ?>);
		const update = () => document.documentElement.toggleAttribute('data-compact', compact.matches);

		update();
		compact.addEventListener('change', update);
	})();</script>
	<title><?= escape(__('panel:title')) ?></title>
	<meta name="csrf-token" content="<?= escape((string) ($csrfToken ?? '')) ?>">
<?php if (is_string($liveReload) && $liveReload !== ''): ?>
	<?php /* Morphing would strip the markup the element controls render
	 * themselves, so the dev server's live reload reloads the panel. */ ?>
	<meta name="celema-live-reload" content="reload">
<?php endif ?>
	<style>@layer tokens, reset, panel, plugin, theme;</style>
<?php if (($importMap['imports'] ?? []) !== []): ?>
	<script type="importmap"><?= json_encode($importMap, $jsonFlags) ?></script>
<?php endif ?>
<?php foreach ($modulePreloads ?? [] as $preload): ?>
	<link rel="modulepreload" href="<?= escape((string) $preload) ?>">
<?php endforeach ?>
<?php foreach ($stylesheets as $stylesheet): ?>
	<link rel="stylesheet" href="<?= escape((string) $stylesheet) ?>">
<?php endforeach ?>
</head>

<body hx-boost:inherited="true">
	<?= $this->slot() ?>
	<div id="cms-toasts" class="cms-toasts" role="region" aria-label="<?= escape(__('common:notifications')) ?>" aria-live="polite"></div>

	<?php $this->component('component/dialog', [
		'name' => 'csrf-expired',
		'size' => 'compact',
		'title' => __('auth:expired-title'),
	]) ?>
		<div class="cms-modal-body">
			<p><?= escape(__('auth:csrf-expired')) ?></p>
		</div>
		<footer class="cms-modal-footer">
			<button type="button" class="cms-button cms-button-secondary" data-dialog-close><?= escape(__(
				'common:close',
			)) ?></button>
			<button type="button" class="cms-button cms-button-primary" data-csrf-reload data-dialog-focus><?= escape(
				__('auth:expired-reload'),
			) ?></button>
		</footer>
	<?php $this->end() ?>

	<script id="verba-catalog" type="application/json"><?= json_encode($catalog, $jsonFlags) ?></script>

	<?php /* The runtime module reads these bases once, when the first panel
	 * module loads; element controls resolve their modules and the script-built
	 * icons against them. They are inline globals of the document because a
	 * boosted navigation upgrades the custom elements in the swapped markup as
	 * it is inserted, before any swap handler could pass them along. */ ?>
	<script>window.COSRAY_BASE_PATH = <?= json_encode(
		(string) $panelBase,
		$jsonFlags,
	) ?>;
	window.COSRAY_ASSETS_PATH = <?= json_encode((string) $assetsBase, $jsonFlags) ?>;</script>

<?php foreach ($scripts as $script): ?>
	<script src="<?= escape((string) $script) ?>"></script>
<?php endforeach ?>
<?php foreach ($moduleScripts as $script): ?>
	<script type="module" src="<?= escape((string) $script) ?>"></script>
<?php endforeach ?>
<?php if (is_string($liveReload) && $liveReload !== ''): ?>
	<script src="<?= escape($liveReload) ?>" defer></script>
<?php endif ?>
</body>
</html>
