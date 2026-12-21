<?php

declare(strict_types=1);

namespace Cosray\Tests\Architecture;

use Cosray\Context;
use Cosray\Node\Listeners;
use Cosray\Node\Store;
use Cosray\Node\View;
use PhpParser\Node;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Keeps the shared namespaces from reading the container off the context.
 * phpat only sees the classes a class names, and `$context->container`
 * names none, so PHPStan checks this by the type of the expression.
 *
 * @implements Rule<PropertyFetch>
 */
final class ContainerThroughContext implements Rule
{
	/**
	 * The classes that still resolve what an application registered this
	 * way: its node listeners and its template renderer. The list may only
	 * get shorter.
	 */
	private const array REMAINING = [
		Listeners::class,
		Store::class,
		View::class,
	];

	public function getNodeType(): string
	{
		return PropertyFetch::class;
	}

	public function processNode(Node $node, Scope $scope): array
	{
		$class = $scope->getClassReflection()?->getName();

		if (
			$class === null
			|| !$node->name instanceof Identifier
			|| $node->name->name !== 'container'
			|| in_array($class, self::REMAINING, true)
			|| !self::shared($class)
			|| !new ObjectType(Context::class)->isSuperTypeOf($scope->getType($node->var))->yes()
		) {
			return [];
		}

		return [
			RuleErrorBuilder::message("{$class} should not read the container off the context")
				->identifier('cosray.containerThroughContext')
				->tip('Ask for the service itself, or let the context hand it out as it does the node classes.')
				->build(),
		];
	}

	private static function shared(string $class): bool
	{
		return array_any(Layers::SHARED, static fn(string $namespace): bool => str_starts_with(
			$class,
			"Cosray\\{$namespace}\\",
		));
	}
}
