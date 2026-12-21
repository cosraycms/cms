<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Storage\Storage;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @covers \Cosray\Storage\Storage
 */
final class SlugTest extends TestCase
{
	public function testKeepsSafeNamesVerbatim(): void
	{
		$this->assertSame('logo.png', Storage::slug('logo.png'));
		$this->assertSame('report_2026-final.pdf', Storage::slug('report_2026-final.pdf'));
	}

	public function testLowercasesAndTransliterates(): void
	{
		$this->assertSame('ai-hands.jpg', Storage::slug('AI-Hands.JPG'));
		$this->assertSame('anderung.pdf', Storage::slug('Änderung.pdf'));
		$this->assertSame('uber-uns.webp', Storage::slug('Über Uns.webp'));
	}

	public function testCollapsesWhitespaceAndSeparators(): void
	{
		$this->assertSame('a-b.c.png', Storage::slug("a \t b..c...png"));
		$this->assertSame('a-b.png', Storage::slug('a -- b.png'));
	}

	public function testStripsUnsafeCharacters(): void
	{
		$this->assertSame('pic.png', Storage::slug('pic%$?.png'));
		// NTFS alternate-data-stream artifact (U+F03A private use).
		$this->assertSame(
			'pic.pngzone.identifier',
			Storage::slug("pic.png\u{F03A}Zone.Identifier"),
		);
	}

	public function testEdgeShapes(): void
	{
		$this->assertSame('', Storage::slug('☺'));
		$this->assertSame('', Storage::slug('...'));
		// The leading dot survives for the uid-stem fallback.
		$this->assertSame('.pdf', Storage::slug('☺.pdf'));
		$this->assertSame('name', Storage::slug('name.'));
	}
}
