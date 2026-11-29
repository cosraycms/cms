<?php

use function Cosray\escape;

// A text as segments, read in order: equal text as it is, removed text as
// <del> and added text as <ins>, each with hidden words that say so; an
// inline image as its thumbnail.
// Receives: segments (kind, text, thumb).

$segments = (array) u($segments);
$said = ['del' => __('history:diff-removed'), 'ins' => __('history:diff-added')];

foreach ($segments as $segment) {
	$tag = match ($segment['kind']) {
		'removed' => 'del',
		'added' => 'ins',
		default => null,
	};
	$content = is_string($segment['thumb'] ?? null)
		? ($segment['thumb'] === ''
			? '<span class="cms-diff-gone">' . escape(__('history:diff-gone')) . '</span>'
			: '<img class="cms-diff-inline-image" src="' . escape($segment['thumb']) . '" alt="" />')
		: escape((string) $segment['text']);

	if ($tag === null) {
		echo $content;
	} else {
		echo '<' . $tag . ' class="cms-diff-mark"><span class="cms-sr-only">'
			. escape($said[$tag])
			. ' </span>' . $content . '</' . $tag . '>';
	}
}
