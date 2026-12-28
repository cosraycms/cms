<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Tests\TestCase;
use Cosray\Util\Html;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 *
 * @coversNothing
 */
final class HtmlExcerptTest extends TestCase
{
	/** @return iterable<string, array{string, int, string, string}> */
	public static function excerpts(): iterable
	{
		yield 'words with umlauts stay whole' => [
			'<p>Wir öffnen heute für alle Gäste die Tür</p>',
			4,
			'',
			'Wir öffnen heute für …',
		];
		yield 'a word may start with an umlaut' => ['<p>Größe und Übung zählen</p>', 3, '', 'Größe und Übung …'];
		yield 'numbers are words' => ['<p>Am 24. Dezember ab 10 Uhr</p>', 3, '', 'Am 24. Dezember …'];
		yield 'an entity is no word and stays whole' => [
			'<p>Fish &amp; Chips &amp; Peas</p>',
			2,
			'',
			'Fish &amp; Chips &amp; …',
		];
		yield 'an entity inside a word does not split it' => ['<p>Don&#039;t stop now</p>', 2, '', 'Don&#039;t stop …'];
		yield 'a dash is no word' => ['<p>Monday – Friday, all day</p>', 2, '', 'Monday – Friday, …'];
		yield 'a text of just the limit is not cut' => ['<p>Größe und Übung</p>', 3, '', 'Größe und Übung'];
		yield 'no words' => ['<p></p>', 3, '', ''];
		yield 'tags and their attributes are no words' => [
			'<p>See <a href="/a b" title="one two three">our menu</a> of today</p>',
			3,
			'<a>',
			'See <a href="/a b" title="one two three">our menu</a> …',
		];
		yield 'a tag inside a word does not split it' => [
			'<p>re<em>open</em>ed again soon</p>',
			2,
			'<em>',
			're<em>open</em>ed again …',
		];
		yield 'a cut element is closed' => [
			'<p>See <a href="https://example.org/menu.html">our new menu</a></p>',
			3,
			'<p><a>',
			'<p>See <a href="https://example.org/menu.html">our new …</a></p>',
		];
		yield 'elements whose names start alike are told apart' => [
			'<p><s>old <strong>price</strong> list</s></p>',
			2,
			'<s><strong>',
			'<s>old <strong>price</strong> …</s>',
		];
		yield 'an element inside one of its kind is closed' => [
			'<ul><li><p>one</p><ul><li><p>two</p></li></ul></li><li><p>three four</p></li></ul>',
			3,
			'<ul><li>',
			'<ul><li>one <ul><li>two </li> </ul></li> <li>three …</li></ul>',
		];
		yield 'a line break needs no end tag' => ['<p>one<br>two three</p>', 2, '<p><br>', '<p>one<br> two …</p>'];
	}

	#[DataProvider('excerpts')]
	public function testExcerpt(string $html, int $words, string $allowedTags, string $expected): void
	{
		$this->assertSame($expected, Html::excerpt($html, $words, $allowedTags));
	}
}
