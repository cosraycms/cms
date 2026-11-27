<?php

declare(strict_types=1);

namespace Cosray;

use BadMethodCallException;
use Celema\Container\Container;
use Celema\Container\Entry;
use Celema\Core\App as CoreApp;
use Celema\Core\Factory\Factory;
use Celema\Core\Factory\Nyholm;
use Celema\Core\Plugin as CorePlugin;
use Celema\Router\AddsRoutes;
use Celema\Router\After;
use Celema\Router\Before;
use Celema\Router\Route;
use Celema\Router\RouteAdder;
use Celema\Router\Router;
use Closure;
use Cosray\Contract\NodeListener;
use Cosray\Icons\Provider as IconProvider;
use Cosray\Node\Types;
use Cosray\Panel\Dashboard;
use Cosray\Panel\Inspector;
use Cosray\Panel\Publishing;
use Cosray\View\Boiler\Error\Handler as ErrorHandler;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Log\LoggerInterface as Logger;

/**
 * Convenience facade for CMS applications.
 */
class App implements RouteAdder
{
	use AddsRoutes;

	protected readonly CoreApp $core;
	protected readonly Bootstrap $bootstrap;
	protected bool $booted = false;

	/** @var ?Closure(Config): Bootstrap */
	private static ?Closure $createBootstrap = null;

	public function __construct(
		public readonly Config $config,
		Factory $factory,
		Router $router,
		Container $container,
	) {
		$this->core = new CoreApp($factory, $router, $container);
		$this->bootstrap = self::$createBootstrap !== null ? (self::$createBootstrap)($config) : new Bootstrap($config);
		$container->add(self::class, $this);
		$this->addErrorHandler($container, $factory);
	}

	protected function addErrorHandler(Container $container, Factory $factory): void
	{
		if ($this->config->error->enabled) {
			$this->core->errorHandler(
				new ErrorHandler($this->config, $factory, new ContainerLogger($container))->create(),
			);
		}
	}

	/**
	 * Apps created while $create runs get their bootstrap from $bootstrap,
	 * as the test kit builds a site's app from its unchanged boot file.
	 *
	 * @internal
	 *
	 * @template T
	 *
	 * @param Closure(Config): Bootstrap $bootstrap
	 * @param Closure(): T $create
	 * @return T
	 */
	public static function createdWith(Closure $bootstrap, Closure $create): mixed
	{
		$previous = self::$createBootstrap;
		self::$createBootstrap = $bootstrap;

		try {
			return $create();
		} finally {
			self::$createBootstrap = $previous;
		}
	}

	/** @param array<string, mixed> $settings */
	public static function create(string $root, array $settings = []): self
	{
		$config = new Config($root, $settings);

		return new self(
			$config,
			new Nyholm(),
			new Router($config->app->urlPrefix),
			new Container(),
		);
	}

	public function boot(): self
	{
		if (!$this->booted) {
			$this->core->load($this->bootstrap);
			$this->core->addRoute($this->bootstrap->catchallRoute());
			$this->booted = true;
		}

		return $this;
	}

	public function run(?Request $request = null): Response|false
	{
		$this->boot();

		return $this->core->run($request);
	}

	/**
	 * The front controller's entry point: handles requests until the worker
	 * retires when started as a FrankenPHP worker, otherwise the current
	 * request. See Celema\Core\App::serve() for the limits.
	 */
	public function serve(?int $maxRequests = null, ?int $maxMemory = null): Response|false
	{
		$this->boot();

		return $this->core->serve($maxRequests, $maxMemory);
	}

	public function config(): Config
	{
		return $this->config;
	}

	public function core(): CoreApp
	{
		return $this->core;
	}

	public function bootstrap(): Bootstrap
	{
		return $this->bootstrap;
	}

	/** @param class-string<Plugin\Plugin>|Plugin\Plugin $plugin */
	public function plugin(string|Plugin\Plugin $plugin): self
	{
		$this->bootstrap->plugin($plugin);

		return $this;
	}

	public function section(string $name): Section
	{
		return $this->bootstrap->section($name);
	}

	/** @param class-string $class */
	public function collection(string $class): Collection\Ref
	{
		return $this->bootstrap->collection($class);
	}

	public function system(): SystemNav
	{
		return $this->bootstrap->system();
	}

	/** @param class-string<IconProvider>|IconProvider $icons */
	public function icons(string|IconProvider $icons, bool $replace = false): self
	{
		$this->bootstrap->icons($icons, $replace);

		return $this;
	}

	public Dashboard $dashboard {
		get => $this->bootstrap->dashboard;
	}

	/** The sections the node editor's inspector shows below the status. */
	public Inspector $inspector {
		get => $this->bootstrap->inspector;
	}

	/** The notes in a node's status and the entries of the menu beside the editor's publish button. */
	public Publishing $publishing {
		get => $this->bootstrap->publishing;
	}

	public function navigation(): Navigation
	{
		return $this->bootstrap->navigation();
	}

	public function meta(): Types
	{
		return $this->bootstrap->meta();
	}

	public function role(string $name, string $label): self
	{
		$this->bootstrap->policy()->role($name, $label);

		return $this;
	}

	public function allow(string $principal, string ...$permissions): self
	{
		$this->bootstrap->policy()->allow($principal, ...$permissions);

		return $this;
	}

	/** @param class-string<User> $class */
	public function user(string $class): self
	{
		$this->bootstrap->user($class);

		return $this;
	}

	/** @param class-string $class */
	public function node(string $class): self
	{
		$this->bootstrap->node($class);

		return $this;
	}

	/**
	 * A listener that hears of every node write, in the write's transaction.
	 *
	 * @param class-string<NodeListener>|NodeListener $listener
	 */
	public function nodeListener(string|NodeListener $listener): self
	{
		$this->bootstrap->nodeListener($listener);

		return $this;
	}

	/**
	 * @param non-empty-string $id
	 * @param class-string<Renderer> $class
	 */
	public function renderer(string $id, string $class): Entry
	{
		return $this->bootstrap->renderer($id, $class);
	}

	public function load(CorePlugin $plugin): self
	{
		$this->core->load($plugin);

		return $this;
	}

	#[Override]
	public function addRoute(Route $route): Route
	{
		return $this->core->addRoute($route);
	}

	#[Override]
	public function group(
		string $patternPrefix,
		Closure $createClosure,
		string $namePrefix = '',
	): void {
		$this->core->group($patternPrefix, $createClosure, $namePrefix);
	}

	public function staticRoute(string $prefix, string $path, string $name = ''): self
	{
		$this->core->staticRoute($prefix, $path, $name);

		return $this;
	}

	public function before(Before $beforeHandler): self
	{
		$this->core->before($beforeHandler);

		return $this;
	}

	public function after(After $afterHandler): self
	{
		$this->core->after($afterHandler);

		return $this;
	}

	/** @return list<Middleware> */
	public function getMiddleware(): array
	{
		return $this->core->getMiddleware();
	}

	public function middleware(Middleware ...$middleware): self
	{
		$this->core->middleware(...$middleware);

		return $this;
	}

	public function logger(Logger|callable $logger): self
	{
		$this->core->logger($logger);

		return $this;
	}

	public function container(): Container
	{
		return $this->core->container();
	}

	public function factory(): Factory
	{
		return $this->core->factory();
	}

	public function router(): Router
	{
		return $this->core->router();
	}

	/**
	 * @param non-empty-string $key
	 * @param class-string|object $value
	 */
	public function register(string $key, object|string $value): Entry
	{
		return $this->core->register($key, $value);
	}

	/** @param list<mixed> $args */
	public function __call(string $method, array $args): mixed
	{
		$coreCallable = is_callable([$this->core, $method]);
		$bootstrapCallable = is_callable([$this->bootstrap, $method]);

		if ($coreCallable && $bootstrapCallable) {
			throw new BadMethodCallException("Ambiguous CMS app method: {$method}");
		}

		if ($bootstrapCallable) {
			return $this->bootstrap->{$method}(...$args);
		}

		if ($coreCallable) {
			return $this->core->{$method}(...$args);
		}

		throw new BadMethodCallException("Unknown CMS app method: {$method}");
	}
}
