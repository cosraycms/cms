<?php

// Dispatches a control descriptor to its view. Receives: field, control,
// id, name (form input name), value (scalar for primitives, map for
// group, list for repeater), data (the full content entry, used by
// element controls) and lang (the language of a locale variant's text).

$control = (array) u($control);
$controlName = (string) ($control['name'] ?? '');

$views = [
	'text' => 'field/text',
	'number' => 'field/number',
	'date' => 'field/date',
	'time' => 'field/time',
	'datetime' => 'field/datetime',
	'color' => 'field/color',
	'hidden' => 'field/hidden',
	'textarea' => 'field/textarea',
	'iframe' => 'field/iframe',
	'youtube' => 'field/youtube',
	'checkbox' => 'field/checkbox',
	'option' => 'field/option',
	'element' => 'field/element',
	'group' => 'field/group',
	'repeater' => 'field/repeater',
	'entries' => 'field/entries',
	'blocks' => 'field/blocks',
];

$this->include($views[$controlName] ?? 'field/unknown', [
	'field' => $field,
	'control' => $control,
	'id' => $id,
	'name' => $name,
	'nameRoot' => $nameRoot ?? null,
	'value' => $value ?? null,
	'data' => $data ?? null,
	'node' => $node ?? '',
	'locales' => $locales ?? [],
	'defaultLocale' => $defaultLocale ?? '',
	'assets' => $assets ?? [],
	'fallbackPreview' => $fallbackPreview ?? false,
	'lang' => $lang ?? null,
]);
