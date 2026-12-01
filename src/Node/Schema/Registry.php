<?php

declare(strict_types=1);

namespace Cosray\Node\Schema;

use Cosray\Schema\Children;
use Cosray\Schema\Deletable;
use Cosray\Schema\Drafts;
use Cosray\Schema\Editor;
use Cosray\Schema\FieldOrder;
use Cosray\Schema\Handle;
use Cosray\Schema\Icon;
use Cosray\Schema\Label;
use Cosray\Schema\Labels;
use Cosray\Schema\Permission;
use Cosray\Schema\Record;
use Cosray\Schema\Render;
use Cosray\Schema\Route;
use Cosray\Schema\Title;
use Cosray\Security\NodeAccess;

class Registry
{
	/** @var array<class-string, Handler> */
	private array $handlers = [];

	/** @var array<string, callable(class-string, array<string, mixed>): mixed> */
	private array $defaults = [];

	private int $revision = 0;

	public function __construct()
	{
		$this->registerDefaultProperties();
	}

	/** @param class-string $schema */
	public function register(string $schema, Handler $handler): void
	{
		$this->handlers[$schema] = $handler;
		$this->revision++;
	}

	/** Moves with every handler and default added, so schemas resolved before can be told apart. */
	public function revision(): int
	{
		return $this->revision;
	}

	public function getHandler(object $schema): ?Handler
	{
		return $this->handlers[$schema::class] ?? null;
	}

	/**
	 * @param callable(class-string, array<string, mixed>): mixed $resolver
	 */
	public function default(string $key, callable $resolver): void
	{
		$this->defaults[$key] = $resolver;
		$this->revision++;
	}

	/**
	 * @param class-string $nodeClass
	 * @param array<string, mixed> $resolved
	 * @return array<string, mixed>
	 */
	public function resolveDefaults(string $nodeClass, array $resolved): array
	{
		$properties = $resolved;

		foreach ($this->defaults as $key => $resolver) {
			if (array_key_exists($key, $properties)) {
				continue;
			}

			$properties[$key] = $resolver($nodeClass, $properties);
		}

		return $properties;
	}

	/** @return list<string> */
	public function defaultKeys(): array
	{
		return array_keys($this->defaults);
	}

	public static function withDefaults(): self
	{
		$registry = new self();
		$registry->register(Handle::class, new HandleHandler());
		$registry->register(Label::class, new LabelHandler());
		$registry->register(Icon::class, new IconHandler());
		$registry->register(Route::class, new RouteHandler());
		$registry->register(Render::class, new RenderHandler());
		$registry->register(Permission::class, new PermissionHandler());
		$registry->register(Title::class, new TitleHandler());
		$registry->register(FieldOrder::class, new FieldOrderHandler());
		$registry->register(Deletable::class, new DeletableHandler());
		$registry->register(Labels::class, new LabelsHandler());
		$registry->register(Children::class, new ChildrenHandler());
		$registry->register(Editor::class, new EditorHandler());
		$registry->register(Record::class, new RecordHandler());
		$registry->register(Drafts::class, new DraftsHandler());

		return $registry;
	}

	private function registerDefaultProperties(): void
	{
		$this->default('handle', static fn(
			string $nodeClass,
			array $properties,
		): string => self::deriveHandle(self::className($nodeClass)));
		$this->default('label', static fn(
			string $nodeClass,
			array $properties,
		): string => self::className($nodeClass));
		$this->default('icon', static fn(string $nodeClass, array $properties): ?array => null);
		$this->default(
			'renderer',
			static fn(string $nodeClass, array $properties): string => (string) ($properties['handle'] ?? ''),
		);
		$this->default('route', static fn(string $nodeClass, array $properties): string => '');
		$this->default('routable', static fn(string $nodeClass, array $properties): bool => false);
		$this->default('sitemap', static fn(string $nodeClass, array $properties): bool => false);
		$this->default(
			'renderable',
			static fn(string $nodeClass, array $properties): bool => $properties['routable'] ?? false,
		);
		$this->default('permission', static fn(string $nodeClass, array $properties): array => NodeAccess::defaults(
			(bool) ($properties['routable'] ?? false),
		));
		$this->default('titleField', static fn(string $nodeClass, array $properties): ?string => null);
		$this->default('titleEmbedded', static fn(string $nodeClass, array $properties): ?string => null);
		$this->default('fieldOrder', static fn(string $nodeClass, array $properties): ?array => null);
		$this->default('deletable', static fn(string $nodeClass, array $properties): bool => true);
		$this->default('record', static fn(string $nodeClass, array $properties): bool => false);
		$this->default(
			'drafts',
			static fn(string $nodeClass, array $properties): bool => !($properties['record'] ?? false),
		);
		$this->default('children', static fn(string $nodeClass, array $properties): array => []);
		$this->default('sortableChildren', static fn(string $nodeClass, array $properties): bool => false);
	}

	/**
	 * @param class-string $nodeClass
	 */
	private static function className(string $nodeClass): string
	{
		return basename(str_replace('\\', '/', $nodeClass));
	}

	private static function deriveHandle(string $className): string
	{
		return ltrim(
			strtolower(preg_replace(
				'/[A-Z]([A-Z](?![a-z]))*/',
				'-$0',
				$className,
			) ?? $className),
			'-',
		);
	}
}
