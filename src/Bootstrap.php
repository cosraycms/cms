<?php

declare(strict_types=1);

namespace Cosray;

use Celema\Container\Container;
use Celema\Container\Entry;
use Celema\Core\App;
use Celema\Core\Factory\Factory;
use Celema\Core\Plugin as CorePlugin;
use Celema\Log\Logger as FileLogger;
use Celema\Quma\Connection;
use Celema\Quma\Database;
use Celema\Quma\Delimiters;
use Celema\Quma\Execution;
use Celema\Router\Route;
use Closure;
use Cosray\Block\Registry as BlockRegistry;
use Cosray\Collection\AllContent;
use Cosray\Collection\Ref as CollectionRef;
use Cosray\Collection\Schema\Registry as CollectionSchemaRegistry;
use Cosray\Collection\Schemas as CollectionSchemas;
use Cosray\Contract\Block;
use Cosray\Contract\NodeListener;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Control\Registry as Controls;
use Cosray\Field\Index as FieldIndex;
use Cosray\Field\Schema\Registry as FieldSchemas;
use Cosray\Field\Services as FieldServices;
use Cosray\Icons\Iconify;
use Cosray\Icons\Local;
use Cosray\Icons\Plugins as PluginIcons;
use Cosray\Icons\Provider as IconProvider;
use Cosray\Middleware\MaintenanceMode;
use Cosray\Middleware\NoIndex;
use Cosray\Migration\PublicationCheck;
use Cosray\Migration\Schemas;
use Cosray\Node\Classes;
use Cosray\Node\Listeners as NodeListeners;
use Cosray\Node\Schema\Registry as NodeSchemas;
use Cosray\Node\Types;
use Cosray\Panel\Dashboard as PanelDashboard;
use Cosray\Panel\Extras as PanelExtras;
use Cosray\Panel\Inspector as PanelInspector;
use Cosray\Panel\Publishing as PanelPublishing;
use Cosray\Plugin\Assets as PluginAssets;
use Cosray\Plugin\Namespaces as PluginNamespaces;
use Cosray\Plugin\PanelRoutes;
use Cosray\Plugin\Plugin;
use Cosray\Plugin\Registrar;
use Cosray\Queue\Runner;
use Cosray\Security\Policy;
use Cosray\User\Types as UserTypes;
use Cosray\View\Boiler\Renderer as BoilerRenderer;
use Override;
use PDO;
use Psr\Log\LoggerInterface as Logger;
use ReflectionClass;

class Bootstrap implements CorePlugin
{
	// The request's worker stays busy meanwhile, and PHP's time limit still applies.
	private const int JOBS_AFTER_RESPONSE = 10;
	private const float SECONDS_AFTER_RESPONSE = 10.0;

	protected Factory $factory;
	protected Container $container;
	protected Database $db;
	protected Connection $connection;
	protected Routes $routes;
	protected readonly Types $types;
	protected readonly FieldSchemas $fieldSchemas;
	protected readonly FieldServices $fieldServices;
	protected readonly FieldIndex $fields;
	protected readonly BlockRegistry $blocks;
	protected readonly Controls $controls;
	protected readonly CollectionSchemas $collectionSchemas;
	protected readonly PanelDashboard $dashboardCards;
	protected readonly NodeListeners $nodeListeners;
	protected readonly PanelInspector $inspectorSections;
	protected readonly PanelPublishing $publishingExtras;
	protected readonly Policy $policy;
	protected readonly UserTypes $userTypes;

	public PanelDashboard $dashboard {
		get => $this->dashboardCards;
	}

	public PanelInspector $inspector {
		get => $this->inspectorSections;
	}

	public PanelPublishing $publishing {
		get => $this->publishingExtras;
	}

	/** @var array<Entry> */
	protected array $renderers = [];

	protected readonly Navigation $navigation;
	protected readonly SystemNav $systemNav;
	/** @var array<non-empty-string, class-string> */
	protected array $nodes = [];

	/** @var list<class-string<IconProvider>|IconProvider> */
	protected array $customIconProviders = [];
	protected bool $replaceDefaultIconProviders = false;

	/** @var list<class-string<Plugin>|Plugin> */
	protected array $plugins = [];

	/** @var array<string, true> */
	protected array $pluginIds = [];

	/** @var array<non-empty-string, list<non-empty-string>> plugin id => migration directories */
	protected array $pluginMigrations = [];

	/** @var list<non-empty-string> */
	protected array $pluginSql = [];

	/** @var array<string, true> the ids of the plugins with migrations or SQL */
	protected array $pluginDatabases = [];

	protected PluginNamespaces $pluginNamespaces;

	/** @var list<Closure> */
	protected array $pluginRoutes = [];

	/** @var list<array<mixed>|object|string> */
	protected array $pluginCommands = [];

	/** @var array<string, array{dir: string, scripts: bool}> */
	protected array $pluginTranslations = [];

	/** @var array<string, string> plugin id => icon directory */
	protected array $pluginIcons = [];

	protected readonly PluginAssets $pluginAssets;
	protected readonly PanelExtras $panelExtras;

	/** @var array<string, array<string, string>> */
	protected array $pluginTemplates = [
		'panel' => [],
		'view' => [],
	];

	/** @var list<array{id: string, routes: Closure(PanelRoutes): void}> */
	protected array $pluginPanels = [];

	public function __construct(
		protected readonly Config $config,
		?Types $types = null,
	) {
		$this->types = $types ?? new Types();
		$this->fieldSchemas = FieldSchemas::withDefaults();
		$this->blocks = BlockRegistry::withDefaults();
		$this->controls = Controls::withDefaults();
		$this->fieldServices = new FieldServices(
			$this->fieldSchemas,
			$this->types,
			$this->blocks,
			$this->controls,
		);
		$this->fields = FieldIndex::withDefaults();
		$this->pluginAssets = new PluginAssets();
		$this->panelExtras = new PanelExtras();
		$this->collectionSchemas = new CollectionSchemas(CollectionSchemaRegistry::withDefaults());
		$this->navigation = new Navigation($this->collectionSchemas);
		// Registered first so it leads the content rail above every section.
		$this->navigation->collection(AllContent::class);
		$this->systemNav = new SystemNav();
		$this->dashboardCards = PanelDashboard::withDefaults();
		$this->nodeListeners = new NodeListeners()->add(Webhooks::class);
		$this->inspectorSections = new PanelInspector();
		$this->publishingExtras = new PanelPublishing();
		$this->policy = Policy::withDefaults();
		$this->userTypes = new UserTypes();
	}

	#[Override]
	public function load(App $app): void
	{
		$this->factory = $app->factory();
		$this->container = $app->container();

		$this->loadPlugins();
		$this->addTranslationsTo($this->container);

		$this->addPanelRenderer();
		$this->addViewRenderer();

		$this->collect();
		$this->database();
		$app->teardown($this->releaseDatabase(...));

		$this->container->add($this->container::class, $this->container);
		$this->container->add(self::class, $this);
		$this->container->add(Config::class, $this->config);
		$this->container->add($this->config::class, $this->config);
		$this->container->add(Connection::class, $this->connection);
		$this->container->add(Database::class, $this->db);
		$this->container->add(Factory::class, $this->factory);
		$this->container->add(Types::class, $this->types);
		$this->container->add(NodeSchemas::class, $this->types->registry());
		$this->container->add(FieldSchemas::class, $this->fieldSchemas);
		$this->container->add(FieldServices::class, $this->fieldServices);
		$this->container->add(FieldIndex::class, $this->fields);
		$this->container->add(BlockRegistry::class, $this->blocks);
		$this->container->add(Controls::class, $this->controls);
		$this->container->add(CollectionSchemas::class, $this->collectionSchemas);
		$this->container->add(CollectionSchemaRegistry::class, $this->collectionSchemas->registry());
		$this->container->add(PanelDashboard::class, $this->dashboardCards)->value();
		$this->container->add(NodeListeners::class, $this->nodeListeners)->value();
		$this->container->add(PanelInspector::class, $this->inspectorSections)->value();
		$this->container->add(PanelPublishing::class, $this->publishingExtras)->value();
		$this->container->add(PluginAssets::class, $this->pluginAssets);
		$this->container->add(PanelExtras::class, $this->panelExtras);
		$this->container->add(Policy::class, $this->policy);
		$this->container->add(UserTypes::class, $this->userTypes);
		$users = new Users($this->db, $this->userTypes);
		$this->container->add(Users::class, $users);
		$this->container->add(IconProvider::class, Icons::class);
		// A constructed instance: the argument resolver would otherwise try
		// to build the defaulted Uid parameter and fail on its string args.
		$this->container->add(Menus::class, new Menus($this->db));

		// Services can depend on a logger whether or not the application
		// registers one, before or after boot; logger() replaces this entry.
		if (!$this->container->has(Logger::class)) {
			$file = $this->config->log->file;
			$this->container->add(
				Logger::class,
				$file === null ? new ErrorLog() : new FileLogger($file, $this->config->log->level),
			);
		}

		if (!$this->container->has(Webhooks::class)) {
			$this->container->add(Webhooks::class, Webhooks::fromConfig($this->config, $this->db));
		}

		$app->teardown($this->runJobs(...));

		$maintenance = Maintenance::of($this->config);
		$this->container->add(Maintenance::class, $maintenance);
		$app->middleware(new MaintenanceMode($this->config, $maintenance, $this->factory));

		if ($this->config->app->disallowRobots) {
			$app->middleware(new NoIndex($this->factory, $this->config->app->urlPrefix));
		}

		$this->routes = new Routes(
			$this->config,
			$this->db,
			$this->factory,
			$this->policy,
			$users,
			$this->pluginRoutes,
			$this->pluginPanels,
			new ContainerLogger($this->container),
		);
		$this->routes->add($app);
	}

	/** @param class-string<Plugin>|Plugin $plugin */
	public function plugin(string|Plugin $plugin): void
	{
		$this->plugins[] = $plugin;
	}

	protected function loadPlugins(): void
	{
		$configured = (array) $this->config->get('plugins', []);

		foreach ([...$configured, ...$this->plugins] as $plugin) {
			if (is_string($plugin)) {
				if (!is_a($plugin, Plugin::class, true)) {
					throw new RuntimeException('Plugins must implement ' . Plugin::class . ": {$plugin}");
				}

				$constructor = new ReflectionClass($plugin)->getConstructor();

				if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
					throw new RuntimeException(
						"Plugin {$plugin} must be constructible without arguments. Read options"
							. " from the app config instead — the Registrar's option() reads the"
							. " plugin's '{id}.{option}' keys — or register a pre-built instance:"
							. ' $app->plugin(new '
							. $plugin
							. '(...)).',
					);
				}

				$plugin = new $plugin();
			}

			if (!$plugin instanceof Plugin) {
				throw new RuntimeException('Plugins must implement ' . Plugin::class);
			}

			$id = $plugin->id();

			// Like custom element names, plugin ids need a dash: dashless
			// names stay reserved for cosray's own config keys, so the
			// plugin's '{id}.{option}' config namespace can never collide.
			if (!preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)+$/', $id)) {
				throw new RuntimeException(
					"Invalid plugin id '{$id}' ("
						. $plugin::class
						. '): ids consist of'
						. ' lowercase letters, digits and dashes, start with a letter and'
						. " contain at least one dash, e.g. 'acme-shop'.",
				);
			}

			if (isset($this->pluginIds[$id])) {
				throw new RuntimeException("Duplicate plugin id: {$id}");
			}

			$this->pluginIds[$id] = true;
			$plugin->register(new Registrar($this, $id, $this->config));
		}
	}

	/** Plugin catalogs reach the translators through the app's Locales, loaded before boot. */
	protected function addTranslationsTo(Container $container): void
	{
		if ($this->pluginTranslations === [] || !$container->has(Locales::class)) {
			return;
		}

		$locales = $container->get(Locales::class);

		if (!$locales instanceof Locales) {
			return;
		}

		foreach ($this->pluginTranslations as $domain => $catalog) {
			$locales->pluginCatalog($domain, $catalog['dir'], $catalog['scripts']);
		}
	}

	/** Adds a migration directory to the namespace named after the plugin. */
	public function addMigrations(string $id, string $dir): void
	{
		if ($dir === '' || $id === '') {
			throw new RuntimeException('Plugin migration directory is empty');
		}

		$this->pluginMigrations[$id][] = $dir;
		$this->pluginDatabases[$id] = true;
	}

	public function addSql(string $id, string $dir): void
	{
		if ($dir === '' || $id === '') {
			throw new RuntimeException('Plugin SQL directory is empty');
		}

		$this->pluginSql[] = $dir;
		$this->pluginDatabases[$id] = true;
	}

	public function addAssets(string $id, string $dir): void
	{
		$this->pluginAssets->add($id, $dir);
	}

	/** @param class-string<Block> $class */
	public function blockType(string $class): void
	{
		$this->blocks->register($class);
	}

	public function controls(): Controls
	{
		return $this->controls;
	}

	public function addTemplates(string $namespace, string $dir, string $renderer): void
	{
		if (!array_key_exists($renderer, $this->pluginTemplates)) {
			throw new RuntimeException("Unknown template renderer '{$renderer}'. Use 'panel' or 'view'.");
		}

		$this->pluginTemplates[$renderer][$namespace] = $dir;
	}

	/** @param Closure(PanelRoutes): void $routes */
	public function addPanelRoutes(string $id, Closure $routes): void
	{
		$this->pluginPanels[] = ['id' => $id, 'routes' => $routes];
	}

	public function panelExtras(): PanelExtras
	{
		return $this->panelExtras;
	}

	public function policy(): Policy
	{
		return $this->policy;
	}

	/** @param class-string<NodeListener>|NodeListener $listener */
	public function nodeListener(string|NodeListener $listener): void
	{
		$this->nodeListeners->add($listener);
	}

	/** @param class-string<User> $class */
	public function user(string $class): void
	{
		$this->userTypes->add($class);
	}

	/**
	 * @param non-empty-string $key
	 * @param class-string|object $value
	 */
	public function addService(string $key, object|string $value): Entry
	{
		return $this->container->add($key, $value);
	}

	public function addTranslations(string $domain, string $dir, bool $scripts): void
	{
		if (!is_dir($dir)) {
			throw new RuntimeException("Translation directory of {$domain} not found: {$dir}");
		}

		$this->pluginTranslations[$domain] = ['dir' => rtrim($dir, '/'), 'scripts' => $scripts];
	}

	public function addIcons(string $id, string $dir): void
	{
		if (!is_dir($dir)) {
			throw new RuntimeException("Icon directory of {$id} not found: {$dir}");
		}

		$this->pluginIcons[$id] = $dir;
	}

	/** @param array<mixed>|object|string $commands */
	public function addCommands(array|object|string $commands): void
	{
		$this->pluginCommands[] = $commands;
	}

	/**
	 * The console commands plugins registered, in registration order.
	 *
	 * @return list<array<mixed>|object|string>
	 */
	public function commands(): array
	{
		return $this->pluginCommands;
	}

	/** @param Closure(App): void $routes */
	public function addRoutes(Closure $routes): void
	{
		$this->pluginRoutes[] = $routes;
	}

	protected function collect(): void
	{
		$this->container->add(Navigation::class, $this->navigation)->value();
		$this->container->add(SystemNav::class, $this->systemNav)->value();

		// A container handed to the application may hold a register already.
		if (!$this->container->has(Classes::class)) {
			$this->container->add(Classes::class, new Classes());
		}

		$classes = $this->container->instance(Classes::class);

		foreach ($this->nodes as $handle => $class) {
			$classes->add($handle, $class);
		}

		foreach ($this->renderers as $entry) {
			$this->container
				->tag(Renderer::class)
				->addEntry($entry);
		}

		$providers = $this->customIconProviders;

		if (!$this->replaceDefaultIconProviders) {
			$providers[] = new Local($this->localIconPaths());
		}

		// Before Iconify, whose dashed set names a plugin id may share.
		if ($this->pluginIcons !== []) {
			$providers[] = new PluginIcons($this->pluginIcons);
		}

		if (!$this->replaceDefaultIconProviders) {
			$providers[] = Iconify::class;
		}

		foreach ($providers as $index => $provider) {
			$this->container
				->tag(IconProvider::class)
				->add(sprintf('icons.%d', $index), $provider);
		}
	}

	public function section(string $name): Section
	{
		return $this->navigation->section($name);
	}

	/** @param class-string $class */
	public function collection(string $class): CollectionRef
	{
		return $this->navigation->collection($class);
	}

	/**
	 * @param class-string<IconProvider>|IconProvider $icons
	 */
	public function icons(string|IconProvider $icons, bool $replace = false): void
	{
		if (is_string($icons) && !is_a($icons, IconProvider::class, true)) {
			throw new RuntimeException('Icon providers must implement ' . IconProvider::class);
		}

		// Icons is the composite the container resolves for the port; as a
		// provider it would ask itself for the icon.
		if ($icons === Icons::class || $icons instanceof Icons) {
			throw new RuntimeException(Icons::class . ' cannot be registered as an icon provider');
		}

		if ($replace) {
			$this->customIconProviders = [];
			$this->replaceDefaultIconProviders = true;
		}

		array_unshift($this->customIconProviders, $icons);
	}

	public function navigation(): Navigation
	{
		return $this->navigation;
	}

	public function system(): SystemNav
	{
		return $this->systemNav;
	}

	public function meta(): Types
	{
		return $this->types;
	}

	public function fieldSchemas(): FieldSchemas
	{
		return $this->fieldSchemas;
	}

	public function nodeSchemas(): NodeSchemas
	{
		return $this->types->registry();
	}

	public function fieldServices(): FieldServices
	{
		return $this->fieldServices;
	}

	public function fields(): FieldIndex
	{
		return $this->fields;
	}

	public function collectionSchemas(): CollectionSchemas
	{
		return $this->collectionSchemas;
	}

	/** @param class-string $class */
	public function node(string $class): void
	{
		$handle = (string) $this->types->get($class, 'handle');

		if ($handle === '') {
			throw new RuntimeException('Node has no handle: ' . $class);
		}

		if (isset($this->nodes[$handle])) {
			throw new RuntimeException('Duplicate node handle: ' . $handle);
		}

		$this->nodes[$handle] = $class;
	}

	/**
	 * Every registered node type class, in registration order.
	 *
	 * @return list<class-string>
	 */
	public function nodeClasses(): array
	{
		return array_values($this->nodes);
	}

	/**
	 * Every block type offered by default, Cosray's own included.
	 *
	 * @return list<class-string<Block>>
	 */
	public function blockClasses(): array
	{
		return $this->blocks->all();
	}

	/** @return list<string> */
	protected function localIconPaths(): array
	{
		return $this->config->icons->localPaths;
	}

	protected function database(): void
	{
		$this->pluginNamespaces = new PluginNamespaces($this->config->db, array_keys($this->pluginDatabases));
		$this->connection = $this->createConnection();
		$this->db = $this->createDatabase($this->connection);
	}

	protected function createConnection(): Connection
	{
		$root = dirname(__DIR__);
		$config = $this->config->db;
		$sql = array_merge(
			[$root . '/db/sql'],
			$config->sql,
			$this->pluginSql,
		);
		// `db:add-migration` writes into the first directory, which has to be the site's.
		$migrations = [
			'default' => $config->migrations,
			'cms' => [$root . '/db/migrations/update'],
			'install' => [$root . '/db/migrations/install'],
			...$this->pluginMigrations,
		];

		$connection = new Connection(
			$config->dsn ?? throw new RuntimeException('No database configured: set DATABASE_URL or db.dsn'),
			$sql,
		)
			->migrations($migrations)
			// Plugins build on Cosray's schema and the site on both; `install` only runs on its own.
			->migrationOrder(['cms', ...array_keys($this->pluginMigrations), 'default'])
			->beforeMigrations(new Schemas($config, $this->pluginNamespaces)->create(...))
			->afterMigrations(new PublicationCheck($this->container)->run(...))
			->fetch(PDO::FETCH_ASSOC)
			->options($config->options)
			->placeholders(Delimiters::comments(), $this->pluginNamespaces->placeholders());

		if ($config->slow !== null) {
			$connection->onExecute(self::slowStatements($config->slow, new ContainerLogger($this->container)));
		}

		return $connection;
	}

	/** @return Closure(Execution): void */
	private static function slowStatements(float $seconds, Logger $logger): Closure
	{
		return static function (Execution $execution) use ($seconds, $logger): void {
			if ($execution->duration < $seconds) {
				return;
			}

			$logger->warning('Slow database statement took {duration} s: {statement}', [
				'duration' => round($execution->duration, 3),
				'statement' => $execution->script ?? $execution->sql,
				'rows' => $execution->rowCount,
			]);
		};
	}

	protected function createDatabase(Connection $connection): Database
	{
		return new Database($connection);
	}

	/**
	 * Runs a few due jobs once the response is out, so that sites without
	 * cron or a queue daemon get their jobs done too. It runs after the
	 * release left the connection clean and releases it again.
	 */
	protected function runJobs(): void
	{
		// Jobs write content, which maintenance mode holds back.
		if (!$this->config->queue->afterResponse || Maintenance::of($this->config)->state() !== null) {
			return;
		}

		try {
			Runner::scoped($this->db, new ContainerLogger($this->container), $this->container)->run(
				jobs: self::JOBS_AFTER_RESPONSE,
				seconds: self::SECONDS_AFTER_RESPONSE,
			);
		} finally {
			$this->releaseDatabase();
		}
	}

	/**
	 * Runs after every request. A worker keeps the connection for its next
	 * request, with a transaction the request left open rolled back; with
	 * `db.reuse` off it disconnects instead.
	 */
	protected function releaseDatabase(): void
	{
		if ($this->config->db->reuse) {
			$this->db->reset();

			return;
		}

		$this->db->disconnect();
	}

	/**
	 * Catchall for node url paths.
	 *
	 * Should be the last one
	 */
	public function catchallRoute(): Route
	{
		return $this->routes->catchallRoute();
	}

	/** @param non-empty-string $id */
	public function renderer(string $id, string $class): Entry
	{
		if (is_a($class, Renderer::class, true)) {
			$entry = new Entry($id, $class);
			$this->renderers[] = $entry;

			return $entry;
		}

		throw new RuntimeException('Renderers must imlement the `Cosray\\Renderer` interface');
	}

	protected function synchronizeNodes(): void
	{
		if (!$this->db->sys->isInitialized()->one()['value']) {
			return;
		}

		$types = array_map(
			static fn($record) => $record['handle'],
			$this->db
				->nodes
				->types()
				->all(),
		);

		foreach ($this->nodes as $handle => $class) {
			if (in_array($handle, $types, true)) {
				continue;
			}

			$this->db->nodes->addType([
				'handle' => $handle,
			])->run();
		}
	}

	protected function addPanelRenderer(): void
	{
		$root = dirname(__DIR__);
		$this->renderer('panel', BoilerRenderer::class)->args(
			// The cosray dir must come first: un-namespaced lookups
			// (e.g. the 'panel' layout) search the dirs in order.
			dirs: ['cosray' => "{$root}/panel/views", ...$this->pluginTemplates['panel']],
			autoescape: true,
		);
	}

	protected function addViewRenderer(): void
	{
		if ($this->hasRenderer('view')) {
			return;
		}

		$this->renderer('view', BoilerRenderer::class)->args(
			dirs: ['app' => $this->viewPath(), ...$this->pluginTemplates['view']],
			autoescape: true,
		);
	}

	protected function hasRenderer(string $id): bool
	{
		foreach ($this->renderers as $entry) {
			if ($entry->id === $id) {
				return true;
			}
		}

		return false;
	}

	protected function viewPath(): string
	{
		$path = $this->config->path;

		return rtrim($path->root, '/') . '/' . ltrim($path->views, '/');
	}
}
