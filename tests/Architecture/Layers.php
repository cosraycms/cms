<?php

declare(strict_types=1);

namespace Cosray\Tests\Architecture;

use PHPat\Selector\Selector;
use PHPat\Selector\SelectorInterface;
use PHPat\Test\Builder\Rule;
use PHPat\Test\PHPat;

/**
 * Dependency directions between the namespaces of `src`, checked by PHPStan
 * through phpat. Fix a violation instead of ignoring it, or change the rule
 * when the design changes. A rule that `src` does not follow everywhere yet
 * names the classes left to change, and that list may only get shorter.
 */
final class Layers
{
	/** The content model and the services around it, which every way into Cosray uses. */
	public const array SHARED = [
		'Assets',
		'Block',
		'Collection',
		'Field',
		'Finder',
		'Fulltext',
		'Node',
		'References',
		'Richtext',
		'Seo',
		'Storage',
		'SystemInfo',
		'Text',
		'Title',
		'Validation',
		'Value',
	];

	/** The namespaces that serve the panel, the HTTP API and the console. */
	private const array DELIVERY = [
		'Api',
		'Commands',
		'Console',
		'Controller',
		'Middleware',
		'Panel',
	];

	public function testSharedNamespacesDoNotDependOnDelivery(): Rule
	{
		return PHPat::rule()
			->classes(...self::namespaces(self::SHARED))
			->shouldNot()
			->dependOn()
			->classes(...self::namespaces(self::DELIVERY))
			->because('the console, the panel, the HTTP API and other callers share them');
	}

	/** ContainerThroughContext covers the container a class reads off the context. */
	public function testSharedNamespacesDoNotTakeTheContainer(): Rule
	{
		return PHPat::rule()
			->classes(...self::namespaces(self::SHARED))
			// It refuses an embedded type that is also a service of the application.
			->excluding(Selector::classname('Cosray\Node\Factory'))
			->shouldNot()
			->dependOn()
			->classes(Selector::classname('Celema\Container\Container'))
			->because('a class that takes the container hides what it needs: it asks for the service itself');
	}

	public function testOnlyTheCompositionRootUsesBootstrap(): Rule
	{
		return PHPat::rule()
			->classes(self::outside(
				'Testing',
				Selector::classname('Cosray\App'),
				Selector::classname('Cosray\Bootstrap'),
				Selector::classname('Cosray\Plugin\Registrar'),
			))
			->shouldNot()
			->dependOn()
			->classes(Selector::classname('Cosray\Bootstrap'))
			->because('it wires the application, so a class that uses it depends on everything it wires');
	}

	public function testControllersAreOnlyRouted(): Rule
	{
		return PHPat::rule()
			->classes(self::outside('Controller', Selector::classname('Cosray\Routes')))
			->shouldNot()
			->dependOn()
			->classes(Selector::inNamespace('Cosray\Controller'))
			->because('a controller is a thin caller of services, and shared behavior belongs in a service');
	}

	public function testCommandsAreOnlyRegisteredByTheConsole(): Rule
	{
		return PHPat::rule()
			->classes(self::outside('Commands', Selector::inNamespace('Cosray\Console')))
			->shouldNot()
			->dependOn()
			->classes(Selector::inNamespace('Cosray\Commands'))
			->because('a command is a thin caller of services, and shared behavior belongs in a service');
	}

	public function testConsoleDoesNotDependOnHttpDelivery(): Rule
	{
		return PHPat::rule()
			->classes(...self::namespaces(['Commands', 'Console']))
			->shouldNot()
			->dependOn()
			->classes(...self::namespaces(['Api', 'Controller', 'Middleware']))
			->because('a command runs without a request');
	}

	public function testTestingSupportStaysOutOfTheRuntime(): Rule
	{
		return PHPat::rule()
			->classes(self::outside('Testing'))
			->shouldNot()
			->dependOn()
			->classes(Selector::inNamespace('Cosray\Testing'))
			->because('site tests build on it and it needs PHPUnit, which a running site does not install');
	}

	public function testStorageDoesNotDependOnAssets(): Rule
	{
		return PHPat::rule()
			->classes(Selector::inNamespace('Cosray\Storage'))
			->shouldNot()
			->dependOn()
			->classes(Selector::inNamespace('Cosray\Assets'))
			->because('assets are stored through it, and it deals in keys and files only');
	}

	public function testExceptionsDependOnNoOtherNamespace(): Rule
	{
		return PHPat::rule()
			->classes(Selector::inNamespace('Cosray\Exception'))
			->shouldNot()
			->dependOn()
			->classes(self::outside('Exception'))
			->because('every namespace throws them, so an exception that uses one of them closes a cycle');
	}

	public function testSchemaAttributesOnlyDependOnExceptions(): Rule
	{
		return PHPat::rule()
			->classes(Selector::inNamespace('Cosray\Schema'))
			->shouldNot()
			->dependOn()
			->classes(self::outside('Schema', Selector::inNamespace('Cosray\Exception')))
			->because('attributes declare configuration, and the handlers that read them hold the behavior');
	}

	public function testUtilitiesOnlyDependOnExceptions(): Rule
	{
		return PHPat::rule()
			->classes(Selector::inNamespace('Cosray\Util'))
			->shouldNot()
			->dependOn()
			->classes(self::outside('Util', Selector::inNamespace('Cosray\Exception')))
			->because('every namespace may use a utility, so a utility that uses one of them closes a cycle');
	}

	public function testContractsAreInterfaces(): Rule
	{
		return PHPat::rule()
			->classes(Selector::inNamespace('Cosray\Contract'))
			->should()
			->beInterface()
			->because('contracts describe behavior that plain classes implement');
	}

	/**
	 * @param list<string> $names
	 * @return list<SelectorInterface>
	 */
	private static function namespaces(array $names): array
	{
		return array_map(
			static fn(string $name): SelectorInterface => Selector::inNamespace('Cosray\\' . $name),
			$names,
		);
	}

	/** Selects Cosray's classes outside the given namespace, apart from the given exceptions. */
	private static function outside(string $namespace, SelectorInterface ...$except): SelectorInterface
	{
		return Selector::AllOf(
			Selector::inNamespace('Cosray'),
			Selector::Not(Selector::inNamespace('Cosray\\' . $namespace)),
			...array_map(Selector::Not(...), $except),
		);
	}
}
