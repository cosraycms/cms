<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Celema\Core\Request;
use Celema\Verba\Translator;
use Celema\Verba\Verba;
use Cosray\Column;
use Cosray\Context;
use Cosray\Field\Schema\Registry;
use Cosray\Field\Services;
use Cosray\Locales;
use Cosray\Node\Factory;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\Tests\Fixtures\Node\TestLabelledOptions;
use Cosray\Tests\TestCase;
use Cosray\Uid;

final class OptionValueTest extends TestCase
{
	public function testAnOptionReadsAsTheLabelTheFieldGivesIt(): void
	{
		$node = $this->node(['room' => 'double', 'size' => 'l', 'color' => 'green']);

		$this->assertSame('Double room', $node->room->label());
		$this->assertSame('Large', $node->size->label());
		$this->assertSame('green', $node->color->label());
	}

	public function testAValueTheFieldNoLongerOffersReadsAsItself(): void
	{
		$this->assertSame('suite', $this->node(['room' => 'suite'])->room->label());
	}

	public function testATextColumnShowsAnOptionsTranslatedLabel(): void
	{
		$dir = sys_get_temp_dir() . '/cosray-option-' . bin2hex(random_bytes(4));
		mkdir($dir);
		file_put_contents($dir . '/app.de.php', "<?php return ['messages' => ['Double room' => 'Doppelzimmer']];");
		Verba::activate(new Translator('de', ['app' => $dir]));

		try {
			$node = $this->node(['room' => 'double']);

			$this->assertSame('Doppelzimmer', Column::text('Room', 'room')->get($node)['value']);
			$this->assertNull(Column::text('Size', 'size')->get($node)['value']);
		} finally {
			Verba::deactivate();
			unlink($dir . '/app.de.php');
			rmdir($dir);
		}
	}

	/** @param array<string, string> $values */
	private function node(array $values): Wrapper
	{
		$types = new Types();
		$container = $this->container();
		$factory = new Factory(
			$container,
			new Services(Registry::withDefaults(), $types),
			new Uid(Uid::ALPHABET_LOWERCASE_WORD_SAFE, 13),
		);
		$locales = new Locales();
		$locales->add('en', title: 'English', domains: ['www.example.com']);
		$context = new Context(
			$this->db(),
			new Request(
				$this
					->psrRequest()
					->withAttribute('locales', $locales)
					->withAttribute('locale', $locales->get('en'))
					->withAttribute('defaultLocale', $locales->getDefault()),
			),
			$this->config(),
			$container,
			$this->factory(),
		);
		$node = $factory->create(TestLabelledOptions::class, $context, $this->createStub(\Cosray\Cms::class), [
			'uid' => 'labelled-options',
			'content' => array_map(static fn(string $value): array => ['value' => ['zxx' => $value]], $values),
		]);

		return new Wrapper($node, Factory::fieldNamesFor($node), $types);
	}
}
