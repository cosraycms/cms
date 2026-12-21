<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Celema\Container\Container;
use Celema\Container\Exception\NotFoundException;
use Cosray\Node\Classes;
use Cosray\Tests\Fixtures\Node\TestArticle;
use Cosray\Tests\Fixtures\Node\TestPage;
use Cosray\Tests\TestCase;

final class NodeClassesTest extends TestCase
{
	public function testListsTheRegisteredClassesByHandle(): void
	{
		$container = new Container();
		$classes = new Classes($container);
		$classes->add('test-page', TestPage::class);
		$classes->add('test-article', TestArticle::class);

		$this->assertSame(
			['test-page' => TestPage::class, 'test-article' => TestArticle::class],
			new Classes($container)->all(),
		);
		$this->assertSame(TestArticle::class, $classes->get('test-article'));
	}

	public function testALaterRegistrationReplacesTheClassOfAHandle(): void
	{
		$classes = new Classes(new Container());
		$classes->add('test-page', TestPage::class);
		$classes->add('test-page', TestArticle::class);

		$this->assertSame(['test-page' => TestArticle::class], $classes->all());
	}

	public function testKnowsOnlyRegisteredHandles(): void
	{
		$container = new Container();
		$container->add('mailer', TestArticle::class);
		$classes = new Classes($container);
		$classes->add('test-page', TestPage::class);

		$this->assertTrue($classes->has('test-page'));
		$this->assertFalse($classes->has('test-article'));
		$this->assertFalse($classes->has('mailer'));
	}

	public function testRefusesAnUnknownHandle(): void
	{
		$this->throws(NotFoundException::class);

		new Classes(new Container())->get('test-page');
	}

	public function testLeavesOutAHandleWithoutAnExistingClass(): void
	{
		$classes = new Classes(new Container());
		$classes->add('test-page', TestPage::class);
		$classes->add('gone', 'App\Node\Gone');

		$this->assertSame(['test-page' => TestPage::class], $classes->all());
	}
}
