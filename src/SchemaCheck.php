<?php

declare(strict_types=1);

namespace Cosray;

use Celema\Quma\Exception\ConnectionFailed;
use Closure;
use Cosray\Collection\Listing;
use Cosray\Collection\Ref;
use Cosray\Collection\Schemas;
use Cosray\Contract\Init;
use Cosray\Exception\RequestUnavailable;
use Cosray\Field\Blocks;
use Cosray\Field\Definitions;
use Cosray\Field\Entries;
use Cosray\Field\Field;
use Cosray\Field\FieldHydrator;
use Cosray\Field\Services;
use Cosray\Node\Classes;
use Cosray\Node\Factory;
use Cosray\Node\FieldOwner;
use Cosray\Node\Serializer;
use Cosray\Node\Types;
use Cosray\Panel\BlockChoices;
use Cosray\User\Fields as UserFields;
use Cosray\User\Types as UserTypes;
use Throwable;

/**
 * Builds a blank entry of every registered type as the panel does, so that
 * a mistake in a class shows before an editor opens it. It holds no rules
 * of its own: what it reports are the exceptions the panel would run into.
 *
 * A mistake on the class itself, such as an unknown name in `#[FieldOrder]`,
 * already fails its registration, before any check can run.
 *
 * A finding is a failure, or something the check had to skip because it
 * needs a database that is not reachable or an HTTP request.
 *
 * @phpstan-type Finding array{class: string, field: ?string, status: 'fail'|'skip', message: string}
 * @phpstan-type Report array{status: 'ok'|'fail', nodes: int, collections: int, users: int, fields: int, findings: list<Finding>}
 */
final class SchemaCheck
{
	private readonly Factory $factory;
	private readonly FieldHydrator $hydrator;
	private readonly FieldOwner $owner;

	public function __construct(
		private readonly Context $context,
		private readonly Cms $cms,
		private readonly Classes $classes,
		private readonly Types $types,
		private readonly UserTypes $userTypes,
		private readonly Services $services,
		private readonly Navigation $navigation,
		private readonly Schemas $schemas,
	) {
		$this->factory = $cms->nodeFactory();
		$this->hydrator = $this->factory->hydrator();
		$this->owner = new FieldOwner($context, 'schema-check');
	}

	/** @return Report */
	public function report(): array
	{
		$nodes = array_values($this->classes->all());
		$users = $this->userTypes->handles();
		$collections = array_values($this->navigation->refs());
		$types = [...$nodes, ...array_map($this->userTypes->class(...), $users)];

		$findings = self::unique(array_merge(
			...array_map($this->node(...), $nodes),
			...array_map($this->user(...), $users),
			...array_map($this->collection(...), $collections),
		));

		return [
			'status' => in_array('fail', array_column($findings, 'status'), true) ? 'fail' : 'ok',
			'nodes' => count($nodes),
			'collections' => count($collections),
			'users' => count($users),
			'fields' => array_sum(array_map(self::countFields(...), $types)),
			'findings' => $findings,
		];
	}

	/**
	 * @param class-string $class
	 * @return list<Finding>
	 */
	private function node(string $class): array
	{
		$serializer = new Serializer($this->types, $this->factory->uid());

		return $this->build(
			$class,
			fn(): object => $this->factory->blueprint($class, $this->context, $this->cms),
			Factory::fieldsFor(...),
			fn(object $node): array => $serializer->blueprint(
				$node,
				Factory::fieldNamesFor($node),
				$this->context->locales(),
			),
		);
	}

	/** @return list<Finding> */
	private function user(string $handle): array
	{
		$fields = new UserFields($this->services, $this->context);

		return $this->build(
			$this->userTypes->class($handle),
			fn(): User => $this->userTypes->blank($handle),
			$fields->hydrate(...),
			$fields->form(...),
		);
	}

	/** @return list<Finding> */
	private function collection(Ref $ref): array
	{
		try {
			$listing = Listing::of($ref->class, $this->context, $this->cms, $this->schemas, $this->types);

			foreach ($listing->blueprints as $class) {
				$this->types->schemaOf($class);
			}
		} catch (Throwable $e) {
			return [self::finding($ref->class, null, $e)];
		}

		return [];
	}

	/**
	 * Building a type stops at its first mistake and may not say where it
	 * is, so each field is also looked at on its own.
	 *
	 * @template T of object
	 * @param class-string $class
	 * @param Closure(): T $create
	 * @param Closure(T): array<string, Field> $hydrate
	 * @param Closure(T): mixed $serialize
	 * @return list<Finding>
	 */
	private function build(string $class, Closure $create, Closure $hydrate, Closure $serialize): array
	{
		try {
			$entry = $create();
			$fields = $hydrate($entry);
		} catch (Throwable $e) {
			return self::explained($this->declared($class), $class, null, $e);
		}

		$findings = $this->described($class, $fields);

		try {
			$serialize($entry);
		} catch (Throwable $e) {
			return self::explained($findings, $class, null, $e);
		}

		return $findings;
	}

	/**
	 * The mistakes in the fields of a class that could not be built.
	 *
	 * @param class-string $class
	 * @return list<Finding>
	 */
	private function declared(string $class): array
	{
		try {
			$definitions = Definitions::for($class);
		} catch (Throwable) {
			return [];
		}

		$fields = [];
		$findings = [];

		foreach ($definitions->fields() as $name => $definition) {
			try {
				$fields[$name] = $this->hydrator->initField(
					$definition->property,
					$definition->type,
					[],
					$this->owner,
				);
			} catch (Throwable $e) {
				$findings[] = self::finding($class, $name, $e);
			}
		}

		// An init() that did not run may set what a field's description needs.
		foreach ([$class, ...array_column($definitions->embedded(), 'type')] as $type) {
			if (is_a($type, Init::class, true)) {
				return $findings;
			}
		}

		return [...$findings, ...$this->described($class, $fields)];
	}

	/**
	 * The mistakes that show once the panel describes the fields.
	 *
	 * @param array<string, Field> $fields
	 * @return list<Finding>
	 */
	private function described(string $class, array $fields): array
	{
		$findings = [];

		foreach ($fields as $name => $field) {
			try {
				$control = $field->properties()['control'] ?? null;

				if (is_array($control) && ($control['name'] ?? null) === 'blocks') {
					new BlockChoices($name, (array) ($control['props'] ?? []));
				}
			} catch (Throwable $e) {
				array_push($findings, ...self::explained($this->rows($field), $class, $name, $e));
			}
		}

		return $findings;
	}

	/**
	 * The mistakes in the row types of a field, each under its own class.
	 *
	 * @return list<Finding>
	 */
	private function rows(Field $field): array
	{
		if (!$field instanceof Entries && !$field instanceof Blocks) {
			return [];
		}

		try {
			$types = $field instanceof Entries ? $field->allowedEntryTypes() : $field->allowedBlockTypes();
		} catch (Throwable) {
			return [];
		}

		$findings = [];

		foreach ($types as $type) {
			try {
				$fields = $field instanceof Entries ? $field->entryFields($type) : $field->blockFields($type);
			} catch (Throwable $e) {
				array_push($findings, ...self::explained($this->declared($type), $type, null, $e));

				continue;
			}

			array_push($findings, ...$this->described($type, $fields));
		}

		return $findings;
	}

	/**
	 * The findings, with an exception on top unless one of them is its cause.
	 *
	 * @param list<Finding> $findings
	 * @return list<Finding>
	 */
	private static function explained(array $findings, string $class, ?string $field, Throwable $e): array
	{
		$finding = self::finding($class, $field, $e);

		return (
			in_array($finding['message'], array_column($findings, 'message'), true)
				? $findings
				: [...$findings, $finding]
		);
	}

	/** @return Finding */
	private static function finding(string $class, ?string $field, Throwable $e): array
	{
		$missing = self::missing($e);

		return [
			'class' => $class,
			'field' => $field,
			'status' => $missing === null ? 'fail' : 'skip',
			'message' => $missing ?? trim((string) preg_replace('/\s+/', ' ', $e->getMessage())),
		];
	}

	/** What the check lacked, if that and no mistake made the code throw. */
	private static function missing(Throwable $e): ?string
	{
		for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
			if ($cause instanceof ConnectionFailed) {
				return 'Needs the database, which is not reachable.';
			}

			if ($cause instanceof RequestUnavailable) {
				return 'Needs an HTTP request.';
			}
		}

		return null;
	}

	/**
	 * A row type that several fields offer is reported once.
	 *
	 * @param list<Finding> $findings
	 * @return list<Finding>
	 */
	private static function unique(array $findings): array
	{
		return array_values(array_unique($findings, SORT_REGULAR));
	}

	/** @param class-string $class */
	private static function countFields(string $class): int
	{
		try {
			return count(Definitions::for($class)->names());
		} catch (Throwable) {
			return 0;
		}
	}
}
