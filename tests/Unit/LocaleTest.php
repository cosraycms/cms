<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Locales;
use Cosray\Tests\TestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class LocaleTest extends TestCase
{
	public function testFallbacksFollowsTheChain(): void
	{
		$locales = new Locales();
		$locales->add('es', title: 'Español', fallback: 'en');
		$locales->add('en', title: 'English', fallback: 'de');
		$locales->add('de', title: 'Deutsch');

		$this->assertSame(['en', 'de'], $locales->get('es')->fallbacks());
		$this->assertSame(['de'], $locales->get('en')->fallbacks());
		$this->assertSame([], $locales->get('de')->fallbacks());
	}

	public function testFallbacksStopsBeforeALocaleRepeats(): void
	{
		$locales = new Locales();
		$locales->add('es', title: 'Español', fallback: 'en');
		$locales->add('en', title: 'English', fallback: 'de');
		$locales->add('de', title: 'Deutsch', fallback: 'en');

		$this->assertSame(['en', 'de'], $locales->get('es')->fallbacks());
		$this->assertSame(['de'], $locales->get('en')->fallbacks());
	}

	public function testOrderedLocalesFallBackAlongTheirOrder(): void
	{
		$locales = new Locales();
		$locales->add('de', title: 'Deutsch');
		$locales->add('en', title: 'English', fallback: 'de');
		$locales->add('it', title: 'Italiano', fallback: 'en');
		$locales->add('nl', title: 'Nederlands', fallback: 'en');

		$ordered = $locales->ordered(['nl', 'it', 'xx', 'nl']);

		$this->assertSame(['nl', 'it'], $ordered->ids());
		$this->assertSame('nl', $ordered->getDefault()->id);
		$this->assertSame(['it'], $ordered->get('nl')->fallbacks());
		$this->assertSame([], $ordered->get('it')->fallbacks());
		$this->assertSame('Italiano', $ordered->get('it')->title);
		$this->assertFalse($ordered->exists('de'));
		// The configured locales stay as they are.
		$this->assertSame('de', $locales->getDefault()->id);
		$this->assertSame(['en', 'de'], $locales->get('nl')->fallbacks());
	}

	public function testFallbacksIgnoresSelfReference(): void
	{
		$locales = new Locales();
		$locales->add('de', title: 'Deutsch', fallback: 'de');

		$this->assertSame([], $locales->get('de')->fallbacks());
	}
}
