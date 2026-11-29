<?php

// Out-of-band response of going offline and the listing switch: the status
// in the head and the inspector, with the controls that follow it, and a
// toast saying what changed, with its action where it has one.

$message = u($message ?? null);
?>
<?php $this->include('component/status-dots', [
	'status' => $status,
	'id' => 'editor-status-dots',
	'oob' => true,
]) ?>
<?php $this->include('node/status', ['status' => $status, 'oob' => true]) ?>
<?php $this->include('node/sections', ['status' => $status, 'oob' => true]) ?>
<?php $this->include('node/discard', ['status' => $status, 'oob' => true]) ?>
<?php $this->include('node/actions', ['status' => $status, 'oob' => true]) ?>
<?php $this->include('node/offline-item', ['status' => $status, 'oob' => true]) ?>
<?php if (is_string($message) && $message !== ''): ?>
	<?php $this->include('component/toast', ['kind' => $kind, 'message' => $message, 'action' => $action ?? null]) ?>
<?php endif ?>
