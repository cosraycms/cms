<?php

// The response of an action that reports only a toast and changes nothing on
// the page. Receives: kind, message, action (optional, see component/toast).

$this->include('component/toast', [
	'kind' => $kind ?? 'info',
	'message' => $message ?? '',
	'action' => $action ?? null,
]);
