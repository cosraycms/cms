<?php

// An editor framed by another application: the document without masthead
// and navigation, so only the form shows. Every request in it renders whole.
// The document says it is embedded, so a theme can style only embedded editors.

use function Cosray\escape;

$this->layout('layer/document', ['embedded' => true]);

?>
<main id="main" class="cms-embed" hx-target:inherited="#main">
	<?php $this->include('component/maintenance') ?>
	<?= $this->slot() ?>
</main>

<?php // Opened over the editor once a request finds its session over, so what was typed stays to copy. ?>
<?php $this->component('component/dialog', [
	'name' => 'embed-expired',
	'size' => 'compact',
	'title' => __('auth:expired-title'),
]) ?>
	<div class="cms-modal-body">
		<p><?= escape(__('auth:embed-expired')) ?></p>
		<p><?= escape(__('auth:embed-expired-unsaved')) ?></p>
	</div>
	<footer class="cms-modal-footer">
		<button type="button" class="cms-button cms-button-primary" data-dialog-close data-dialog-focus><?= escape(__(
			'common:close',
		)) ?></button>
	</footer>
<?php $this->end() ?>
