<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\App;
use Cosray\Contract\PublishOption;
use Cosray\Contract\StatusNote;
use Cosray\Exception\RuntimeException;
use Cosray\Node\Wrapper;
use Cosray\Panel\Publishing;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 *
 * @covers \Cosray\Panel\Publishing
 */
final class PublishingTest extends TestCase
{
	public function testAppExposesItsPublishingAsAProperty(): void
	{
		$app = App::create(dirname(__DIR__, 2));

		$this->assertInstanceOf(Publishing::class, $app->publishing->note(new TestStatusNote()));
	}

	public function testNotesMustImplementTheContract(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(stdClass::class . ' must implement ' . StatusNote::class);

		/** @phpstan-ignore argument.type */
		new Publishing()->note(stdClass::class);
	}

	public function testOptionsMustBeInstantiable(): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('must be instantiable');

		new Publishing()->option(AbstractPublishOption::class);
	}
}

abstract class AbstractPublishOption implements PublishOption {}

final class TestStatusNote implements StatusNote
{
	public function note(Wrapper $node): ?string
	{
		return null;
	}
}
