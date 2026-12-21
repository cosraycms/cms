<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Context;
use Cosray\Exception\RuntimeException;
use Cosray\Node\Classes;
use Cosray\Tests\Fixtures\Node\TestArticle;
use Cosray\Tests\Fixtures\Node\TestPage;
use Cosray\Tests\TestCase;

final class NodeClassesTest extends TestCase
{
	public function testListsTheRegisteredClassesByHandle(): void
	{
		$classes = new Classes();
		$classes->add('test-page', TestPage::class);
		$classes->add('test-article', TestArticle::class);

		$this->assertSame(['test-page' => TestPage::class, 'test-article' => TestArticle::class], $classes->all());
		$this->assertSame(TestArticle::class, $classes->get('test-article'));
	}

	public function testALaterRegistrationReplacesTheClassOfAHandle(): void
	{
		$classes = new Classes();
		$classes->add('test-page', TestPage::class);
		$classes->add('test-page', TestArticle::class);

		$this->assertSame(['test-page' => TestArticle::class], $classes->all());
	}

	public function testKnowsOnlyRegisteredHandles(): void
	{
		$classes = new Classes();
		$classes->add('test-page', TestPage::class);

		$this->assertTrue($classes->has('test-page'));
		$this->assertFalse($classes->has('test-article'));
	}

	public function testRefusesAnUnknownHandle(): void
	{
		$this->throws(RuntimeException::class, "No node class is registered for the type 'test-page'");

		new Classes()->get('test-page');
	}

	public function testTheContextHandsOutTheRegisterOfItsContainer(): void
	{
		$container = $this->container();
		$container->instance(Classes::class)->add('test-page', TestPage::class);
		$context = new Context($this->db(), $this->request(), $this->config(), $container, $this->factory());

		$this->assertSame(['test-page' => TestPage::class], $context->nodeClasses()->all());
	}
}
