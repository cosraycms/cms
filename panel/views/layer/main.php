<?php

use function Cosray\escape;

// The content region alone: what navigating inside an area swaps. Every panel
// page lays out against this and lets the layer decide how much wraps it.

$layer = (string) $layer;

if ($layer !== 'main') {
	$this->layout('layer/frame');
}

?>
<?= $this->slot() ?>
<?php if (in_array($layer, ['main', 'frame'], true)): ?>
	<?php /* The document keeps the modules it loaded; refresh.js reloads it for a page of newer ones. */ ?>
	<meta name="panel-assets" content="<?= escape((string) $assetsBase) ?>">
	<?php $this->include('component/maintenance', ['oob' => true]) ?>
<?php endif ?>
<?php if ($layer === 'main'): ?>
	<?php $this->include('component/rail-nav', ['oob' => true]) ?>
<?php endif ?>
