<?php

use Cosray\Panel\AssetFacts;
use Cosray\Panel\Icon;

use function Cosray\escape;

// The inspector's view of the selected file, the region htmx swaps when a
// tile is picked, the detail closes, or its form saves or deletes. Every
// locale's texts render; the content-locales behavior shows the active one.

$screen = u($screen);
$asset = u($asset ?? null);
$usage = (array) u($usage ?? []);
$blocked = u($blocked ?? null);
$saved = (bool) ($saved ?? false);
$locales = (array) u($contentLocales);
$defaultLocale = (string) $defaultLocale;
$locale = (string) ($formatLocale ?? $localeId ?? 'en');
$closeUrl = $screen->url(['file' => null]);
?>
<div id="media-detail" class="cms-media-detail" data-media-detail="<?= escape($asset->uid ?? '') ?>">
<?php if ($asset === null && $screen->file === null): ?>
	<div class="cms-media-detail-empty"><?= escape(__('media:select-hint')) ?></div>
<?php elseif ($asset === null): ?>
	<div class="cms-media-detail-sheet">
		<div class="cms-media-detail-status"><?= escape(__('media:file-load-failed')) ?></div>
		<a
			class="cms-button cms-button-secondary"
			href="<?= escape($closeUrl) ?>"
			hx-get="<?= escape($closeUrl) ?>"
			hx-target="#media-detail"
			hx-swap="outerHTML"
			hx-replace-url="true"><?= escape(__('common:close')) ?></a>
	</div>
<?php else: ?>
	<?php
	$image = $asset->kind === 'image';
	$meta = $asset->meta;
	$focal = is_array($meta['focal'] ?? null) ? $meta['focal'] : null;
	$saveUrl = $screen->url(below: rawurlencode($asset->uid));
	$deleteUrl = $screen->url(below: rawurlencode($asset->uid) . '/delete');
	$texts = [
		'alt' => __('image:alt-text-long'),
		'title' => __('common:title'),
		'caption' => __('image:caption'),
	];

	// Alt text describes image content; other kinds have none. A file's title
	// is its display name; an image's has no effect on the page.
	unset($texts[$image ? 'title' : 'alt']);
	?>
	<form
		class="cms-media-detail-sheet"
		method="post"
		action="<?= escape($saveUrl) ?>"
		hx-post="<?= escape($saveUrl) ?>"
		hx-target="#media-detail"
		hx-swap="outerHTML">
		<?php $this->include('component/csrf') ?>
		<header class="cms-media-detail-head">
			<h2 title="<?= escape($asset->filename) ?>"><?= escape($asset->filename) ?></h2>
			<a
				class="cms-media-detail-close"
				href="<?= escape($closeUrl) ?>"
				hx-get="<?= escape($closeUrl) ?>"
				hx-target="#media-detail"
				hx-swap="outerHTML"
				hx-replace-url="true"
				aria-label="<?= escape(__('common:close')) ?>"><?= Icon::render('x-lg') ?></a>
		</header>

		<div class="cms-media-detail-body">
			<?php if ($image): ?>
				<?php // A click sets the focal point; keyboard activation has no position and leaves it. ?>
				<button
					type="button"
					class="cms-media-detail-preview"
					title="<?= escape(__('image:set-focus-hint')) ?>"
					data-media-focal>
					<img src="<?= escape($asset->resizable() ? $asset->sizePath('preview') : $asset->path()) ?>" alt="<?= escape($asset->filename) ?>" />
					<span
						class="cms-media-detail-focal"
						style="left: <?= $focal ? $focal['x'] * 100 : 50 ?>%; top: <?= $focal ? $focal['y'] * 100 : 50 ?>%"
						<?= $focal ? '' : 'hidden' ?>
						data-media-focal-marker></span>
				</button>
			<?php else: ?>
				<div class="cms-media-detail-preview">
					<span class="cms-media-detail-preview-icon"><?= Icon::render('file-earmark-richtext') ?></span>
				</div>
			<?php endif ?>

			<dl class="cms-media-detail-meta">
				<div>
					<dt><?= escape(__('common:type')) ?></dt>
					<dd><?= escape($asset->mime ?? $asset->kind) ?></dd>
				</div>
				<?php if ($asset->width && $asset->height): ?>
					<div>
						<dt><?= escape(__('image:size')) ?></dt>
						<dd><?= escape("{$asset->width} × {$asset->height} px") ?></dd>
					</div>
				<?php endif ?>
				<div>
					<dt><?= escape(__('media:file-size')) ?></dt>
					<dd><?= escape($asset->bytes === null ? '—' : AssetFacts::size($asset->bytes, $locale)) ?></dd>
				</div>
				<div>
					<dt><?= escape(__('image:original')) ?></dt>
					<dd><a href="<?= escape($asset->path()) ?>" target="_blank" rel="noopener" hx-boost="false"><?= escape(
						__('common:open'),
					) ?></a></dd>
				</div>
			</dl>

			<?php if ($image): ?>
				<div class="cms-media-detail-focal-controls">
					<span
						data-media-focal-text
						data-label="<?= escape(__('image:focus')) ?>"
						data-empty="<?= escape(__('image:no-focus')) ?>"><?= escape(
						$focal
							? __('image:focus') . ': ' . round($focal['x'] * 100) . '% / ' . round($focal['y'] * 100) . '%'
							: __('image:no-focus'),
					) ?></span>
					<button
						type="button"
						class="cms-button cms-button-secondary cms-button-small"
						<?= $focal ? '' : 'hidden' ?>
						data-media-focal-clear><?= escape(__('image:focus-remove')) ?></button>
					<input type="hidden" name="meta[focal][x]" value="<?= escape((string) ($focal['x'] ?? '')) ?>" data-media-focal-x />
					<input type="hidden" name="meta[focal][y]" value="<?= escape((string) ($focal['y'] ?? '')) ?>" data-media-focal-y />
				</div>
			<?php endif ?>

			<div class="cms-media-detail-fields">
				<?php foreach ($texts as $key => $label): ?>
					<?php $id = "media-meta-{$key}" ?>
					<div class="cms-media-detail-field">
						<label for="<?= escape("{$id}-{$defaultLocale}") ?>" data-locale-label-for="<?= escape($id) ?>"><?= escape(
							$label,
						) ?></label>
						<?php foreach ($locales as $entry): ?>
							<?php
							$value = $meta[$key][$entry['id']] ?? '';
							$value = is_array($value) ? (string) json_encode($value) : (string) $value;
							$name = "meta[{$key}][{$entry['id']}]";
							?>
							<div class="cms-locale-variant" data-locale="<?= escape($entry['id']) ?>" <?= $entry['id'] === $defaultLocale ? '' : 'hidden' ?>>
								<?php if ($key === 'caption'): ?>
									<input type="hidden" id="<?= escape("{$id}-{$entry['id']}") ?>" name="<?= escape($name) ?>" value="<?= escape($value) ?>" data-media-caption />
								<?php else: ?>
									<input class="cms-input" type="text" id="<?= escape("{$id}-{$entry['id']}") ?>" name="<?= escape($name) ?>" value="<?= escape($value) ?>" />
								<?php endif ?>
							</div>
						<?php endforeach ?>
					</div>
				<?php endforeach ?>
				<div class="cms-media-detail-field">
					<label for="media-meta-attribution"><?= escape(__('image:attribution')) ?></label>
					<input
						class="cms-input"
						type="text"
						id="media-meta-attribution"
						name="meta[attribution]"
						value="<?= escape(is_string($meta['attribution'] ?? null) ? $meta['attribution'] : '') ?>" />
				</div>
			</div>

			<section class="cms-media-detail-usage">
				<h3><?= escape(__('media:usage')) ?></h3>
				<?php if ($usage === []): ?>
					<p class="cms-media-detail-hint"><?= escape(__('media:unused')) ?></p>
				<?php else: ?>
					<ul>
						<?php foreach ($usage as $owner): ?>
							<li>
								<span><?= escape($owner['title'] ?: $owner['ownerUid']) ?></span>
								<span class="cms-media-detail-usage-kind">
									<?= escape($owner['nodeType'] ?? $owner['ownerType']) ?>
									<?php if ($owner['ownerType'] === 'draft'): ?>
										· <?= escape(__('media:usage-changes')) ?>
									<?php elseif ($owner['published'] === false): ?>
										· <?= escape(__('node:unpublished')) ?>
									<?php endif ?>
								</span>
							</li>
						<?php endforeach ?>
					</ul>
				<?php endif ?>
			</section>
		</div>

		<footer class="cms-media-detail-foot">
			<?php // The id keeps focus here when a refused delete swaps the detail. ?>
			<button type="submit" class="cms-button cms-button-danger" id="media-detail-delete-button" form="media-detail-delete">
				<?= Icon::render('trash3') ?>
				<?= escape(__('common:delete')) ?>
			</button>
			<button type="button" class="cms-button cms-button-secondary" data-media-replace>
				<?= Icon::render('arrow-counterclockwise') ?>
				<?= escape(__('media:replace-file')) ?>
			</button>
			<input
				type="file"
				hidden
				form=""
				data-media-replace-input
				data-url="<?= escape($screen->url(below: rawurlencode($asset->uid) . '/replace')) ?>" />
			<div class="cms-media-detail-foot-right">
				<?php if ($saved): ?>
					<span class="cms-media-detail-saved" role="status"><?= escape(__('common:saved')) ?></span>
				<?php endif ?>
				<button type="submit" class="cms-button cms-button-primary">
					<?= Icon::render('floppy') ?>
					<?= escape(__('common:save')) ?>
				</button>
			</div>
		</footer>

		<?php if (is_array($blocked)): ?>
			<div class="cms-media-detail-blocked" role="alert">
				<p><?= escape(__('media:delete-in-use')) ?></p>
				<ul>
					<?php foreach ($blocked as $owner): ?>
						<li><?= escape(($owner['title'] ?: $owner['ownerUid']) . ' (' . ($owner['nodeType'] ?? $owner['ownerType']) . ')') ?></li>
					<?php endforeach ?>
				</ul>
			</div>
		<?php endif ?>
	</form>

	<?php // Its own form: forms cannot nest. ?>
	<form
		id="media-detail-delete"
		method="post"
		action="<?= escape($deleteUrl) ?>"
		hx-post="<?= escape($deleteUrl) ?>"
		hx-target="#media-detail"
		hx-swap="outerHTML"
		hx-confirm="<?= escape(__('media:confirm-delete', ['name' => $asset->filename])) ?>"
		data-confirm-action="<?= escape(__('media:delete')) ?>"
		data-confirm-tone="danger"
		hidden><?php $this->include('component/csrf') ?></form>
<?php endif ?>
</div>
