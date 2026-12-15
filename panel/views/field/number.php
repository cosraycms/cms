<?php

$control = (array) u($control);
$props = (array) ($control['props'] ?? []);
// Native number inputs can clear out-of-range values before the form is submitted.
$exact = $props['exact'] ?? false;

$this->include('field/input', [
	'field' => $field,
	'id' => $id,
	'name' => $name,
	'value' => $value ?? null,
	'type' => $exact ? 'text' : 'number',
	'attrs' => $exact ? ['inputmode' => 'decimal'] : [
		'step' => $props['step'] ?? null,
		'min' => $props['min'] ?? null,
		'max' => $props['max'] ?? null,
	],
]);
