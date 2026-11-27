<?php

declare(strict_types=1);

namespace Cosray\Plugin;

use Celema\Container\Entry;
use Closure;
use Cosray\Bootstrap;
use Cosray\Collection\Ref;
use Cosray\Collection\Schema\Handler as CollectionHandler;
use Cosray\Config;
use Cosray\Contract\Block;
use Cosray\Contract\DashboardCard;
use Cosray\Contract\InspectorSection;
use Cosray\Contract\NodeListener;
use Cosray\Contract\PublishOption;
use Cosray\Contract\StatusNote;
use Cosray\Field\Schema\Handler as FieldHandler;
use Cosray\Node\Schema\Handler as NodeHandler;
use Cosray\Panel\Extras;
use Cosray\Section;
use Cosray\SystemNav;

/**
 * Registration facade handed to each plugin during boot.
 */
final class Registrar
{
	public function __construct(
		private readonly Bootstrap $bootstrap,
		public readonly string $id,
		public readonly Config $config,
	) {}

	/**
	 * An app-config option from this plugin's namespace: option('currency')
	 * reads the '{plugin-id}.currency' settings key. Returns $default when
	 * the app configures nothing — a plugin must work with zero
	 * configuration, so defaults live at the read site, not in the app.
	 */
	public function option(string $key, mixed $default = null): mixed
	{
		return $this->config->get("{$this->id}.{$key}", $default);
	}

	/** @param class-string<\Cosray\Field\Field> $class */
	public function field(string $class, string ...$aliases): void
	{
		$this->bootstrap->fields()->add($class, ...$aliases);
	}

	/** @param class-string $attribute */
	public function fieldSchema(string $attribute, FieldHandler $handler): void
	{
		$this->bootstrap->fieldSchemas()->register($attribute, $handler);
	}

	/** @param class-string $attribute */
	public function nodeSchema(string $attribute, NodeHandler $handler): void
	{
		$this->bootstrap->nodeSchemas()->register($attribute, $handler);
	}

	/** @param class-string $attribute */
	public function collectionSchema(string $attribute, CollectionHandler $handler): void
	{
		$this->bootstrap->collectionSchemas()->registry()->register($attribute, $handler);
	}

	/** @param class-string $class */
	public function node(string $class): void
	{
		$this->bootstrap->node($class);
	}

	public function section(string $name): Section
	{
		return $this->bootstrap->section($name);
	}

	/** @param class-string $class */
	public function collection(string $class): Ref
	{
		return $this->bootstrap->collection($class);
	}

	public function system(): SystemNav
	{
		return $this->bootstrap->system();
	}

	/** @param class-string<DashboardCard>|DashboardCard $card */
	public function dashboardCard(string|DashboardCard $card): void
	{
		$this->bootstrap->dashboard->add($card);
	}

	/**
	 * A section in the status tab of the node editor's inspector; see
	 * Cosray\Contract\InspectorSection.
	 *
	 * @param class-string<InspectorSection>|InspectorSection $section
	 */
	public function inspectorSection(string|InspectorSection $section): void
	{
		$this->bootstrap->inspector->add($section);
	}

	/**
	 * A line in a node's status in the editor; see Cosray\Contract\StatusNote.
	 *
	 * @param class-string<StatusNote>|StatusNote $note
	 */
	public function statusNote(string|StatusNote $note): void
	{
		$this->bootstrap->publishing->note($note);
	}

	/**
	 * An entry of the menu beside the editor's publish button; see
	 * Cosray\Contract\PublishOption.
	 *
	 * @param class-string<PublishOption>|PublishOption $option
	 */
	public function publishOption(string|PublishOption $option): void
	{
		$this->bootstrap->publishing->option($option);
	}

	/**
	 * A listener that hears of every node write, in the write's transaction;
	 * see Cosray\Contract\NodeListener.
	 *
	 * @param class-string<NodeListener>|NodeListener $listener
	 */
	public function nodeListener(string|NodeListener $listener): void
	{
		$this->bootstrap->nodeListener($listener);
	}

	/** @param class-string<\Cosray\User> $class */
	public function user(string $class): void
	{
		$this->bootstrap->user($class);
	}

	public function role(string $name, string $label): void
	{
		$this->bootstrap->policy()->role($name, $label);
	}

	/**
	 * Principals are 'everyone', 'authenticated', 'role:{name}',
	 * 'type:{handle}' and 'user:{uid}'.
	 */
	public function allow(string $principal, string ...$permissions): void
	{
		$this->bootstrap->policy()->allow($principal, ...$permissions);
	}

	/**
	 * The plugin's translation domain `{id}`, with catalogs named
	 * `{id}.{locale}.php` in $dir. It is searched after the app's domains
	 * and before Cosray's. With `$scripts`, the panel also sends it to its
	 * scripts, embedded in every full page load.
	 */
	public function translations(string $dir, bool $scripts = false): void
	{
		$this->bootstrap->addTranslations($this->id, $dir, $scripts);
	}

	/**
	 * The SVG files in $dir as icons `{id}:{name}`, such as
	 * `acme-shop:truck` for `truck.svg`. A site's own icon files of the
	 * same id come first, Iconify's last.
	 */
	public function icons(string $dir): void
	{
		$this->bootstrap->addIcons($this->id, $dir);
	}

	/**
	 * Migrations in the namespace named after this plugin, recorded as
	 * `{id}:{file}`. `db:migrations --apply` runs them after the site's and
	 * Cosray's, in plugin registration order, in the same transaction.
	 *
	 * The plugin's tables never go into Cosray's database namespace: its
	 * SQL names them through the placeholder `{id}.prefix`, and indexes
	 * and triggers through `{id}.obj`. Cosray creates the schema.
	 */
	public function migrations(string $dir): void
	{
		$this->bootstrap->addMigrations($this->id, $dir);
	}

	public function sql(string $dir): void
	{
		$this->bootstrap->addSql($this->id, $dir);
	}

	/**
	 * Serve prebuilt plugin assets from $dir under the panel revision, at
	 * `{panel}/assets/{revision}/plugins/{id}/...`, which `panel:publish`
	 * copies with the panel's own files.
	 */
	public function assets(string $dir): void
	{
		$this->bootstrap->addAssets($this->id, $dir);
	}

	/**
	 * Add a block type to the default offer list of Blocks fields.
	 *
	 * @param class-string<Block> $class
	 */
	public function blockType(string $class): void
	{
		$this->bootstrap->blockType($class);
	}

	/**
	 * Register a named custom control rendered by a custom element.
	 * Fields (from any plugin or the project) can then use the name in
	 * their control() definition. Later registrations win, so a plugin
	 * may replace a built-in editor. The module is a path in this plugin's
	 * asset dir, served under the panel revision, or an http(s) URL.
	 */
	public function control(string $name, string $tag, string $module): void
	{
		$url = preg_match('~\Ahttps?://~', $module) === 1;
		$this->bootstrap->controls()->register($name, $tag, $url ? $module : "{$this->id}/{$module}");
	}

	/**
	 * Register $dir as template namespace `{pluginId}:` for the given
	 * renderer ('panel' or 'view'). Templates are addressed as
	 * '{pluginId}:template/path'.
	 */
	public function templates(string $dir, string $renderer = 'panel'): void
	{
		$this->bootstrap->addTemplates($this->id, $dir, $renderer);
	}

	/**
	 * Routes of this plugin inside the panel, under `{panel.path}/{id}`: the
	 * panel's session, locale, CSRF check and sign-in apply as for built-in
	 * pages. Controllers extend Cosray\Controller\Panel\Panel.
	 *
	 * @param Closure(PanelRoutes): void $routes
	 */
	public function panel(Closure $routes): void
	{
		$this->bootstrap->addPanelRoutes($this->id, $routes);
	}

	/** The URL of a page below this plugin's panel routes: panelUrl('/orders'). */
	public function panelUrl(string $path = ''): string
	{
		return rtrim($this->config->panel->path, '/') . '/' . $this->id . $path;
	}

	/**
	 * A stylesheet loaded on every panel page: a path in this plugin's asset
	 * directory, served under the panel revision, or a URL, which starts
	 * with `/` or a scheme. App-wide chrome styling only — field controls
	 * load their assets lazily via element descriptors.
	 */
	public function css(string $path): void
	{
		$this->bootstrap->panelExtras()->addCss($path, Extras::isUrl($path) ? null : $this->id);
	}

	/**
	 * A script loaded once per full panel document and NOT re-run across
	 * htmx navigations: write delegated, idempotent listeners — see
	 * "Panel scripts across navigation" in the README. Paths resolve as
	 * for css().
	 */
	public function js(string $path, bool $module = true): void
	{
		$this->bootstrap->panelExtras()->addJs($path, $module, Extras::isUrl($path) ? null : $this->id);
	}

	/**
	 * @param non-empty-string $key
	 * @param class-string|object $value
	 */
	public function register(string $key, object|string $value): Entry
	{
		return $this->bootstrap->addService($key, $value);
	}

	/**
	 * Console commands, as Cosray\Console\Commands::add() takes them: class
	 * names, autowired in the console scope, or keyed factories.
	 *
	 * @param array<mixed>|object|string ...$commands
	 */
	public function commands(array|object|string ...$commands): void
	{
		foreach ($commands as $command) {
			$this->bootstrap->addCommands($command);
		}
	}

	/** @param Closure(\Celema\Core\App): void $routes */
	public function routes(Closure $routes): void
	{
		$this->bootstrap->addRoutes($routes);
	}
}
