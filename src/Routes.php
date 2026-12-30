<?php

declare(strict_types=1);

namespace Cosray;

use Celema\Core\App;
use Celema\Core\Factory\Factory;
use Celema\Core\Response;
use Celema\Quma\Database;
use Celema\Router\Group;
use Celema\Router\Route;
use Closure;
use Cosray\Controller\Media;
use Cosray\Controller\Node;
use Cosray\Controller\Panel;
use Cosray\Controller\Sitemap;
use Cosray\Middleware\EmbedSession;
use Cosray\Middleware\InitRequest;
use Cosray\Middleware\NoIndex;
use Cosray\Middleware\PanelAuth;
use Cosray\Middleware\PanelFraming;
use Cosray\Middleware\PanelLocale;
use Cosray\Middleware\PanelPlugin;
use Cosray\Middleware\Session;
use Cosray\Middleware\VerifyCsrf;
use Cosray\Panel\EmbedSessions;
use Cosray\Plugin\PanelRoutes;
use Cosray\Security\Policy;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Log\LoggerInterface as Logger;
use Psr\Log\NullLogger;

class Routes
{
	protected string $panelPath;
	protected InitRequest $initRequestMiddleware;
	protected Session $session;
	protected bool $frontendSession;

	/**
	 * @param list<Closure(App): void> $pluginRoutes
	 * @param list<array{id: string, routes: Closure(PanelRoutes): void}> $pluginPanels
	 */
	public function __construct(
		protected Config $config,
		protected Database $db,
		protected Factory $factory,
		protected Policy $policy,
		protected Users $users,
		protected array $pluginRoutes = [],
		protected array $pluginPanels = [],
		protected Logger $logger = new NullLogger(),
	) {
		$this->panelPath = $config->panel->path;
		$this->frontendSession = $config->session->enabled;
		$this->initRequestMiddleware = new InitRequest();
		$this->session = new Session($this->config, $this->users);
	}

	public function add(App $app): void
	{
		$sessionIfEnabled = [
			$app->get('/', [Node::class, 'catchall'], 'cms.index.get'),
			$app->post('/', [Node::class, 'catchall'], 'cms.index.post'),
			$app->put('/', [Node::class, 'catchall'], 'cms.index.put'),
			$app->delete('/', [Node::class, 'catchall'], 'cms.index.delete'),
		];

		$app->get(
			'/preview/{uid:[A-Za-z0-9-_.]{1,64}}',
			[Node::class, 'preview'],
			'cms.preview',
		)->middleware(new NoIndex($this->factory), $this->session);

		$app->get('/sitemap.xml', [Sitemap::class, 'sitemap'], 'cms.sitemap');
		$app->get('/robots.txt', [Sitemap::class, 'robots'], 'cms.robots');

		// Rendition fallback: the web server serves existing cache files
		// natively; only misses reach PHP and get generated once.
		$app->get(
			'/' . trim($this->config->path->cache, '/') . '/...slug',
			[Media::class, 'cache'],
			'cms.media.cache',
		);

		$this->addPanel($app);
		$this->addApi($app);

		foreach ($this->pluginRoutes as $addRoutes) {
			$addRoutes($app);
		}

		if ($this->frontendSession) {
			foreach ($sessionIfEnabled as $route) {
				$route->middleware($this->session);
			}
		}
	}

	public function catchallRoute(): Route
	{
		$catchallRoute = Route::map(
			['GET', 'POST', 'PUT', 'DELETE'],
			'/...slug',
			[Node::class, 'catchall'],
			'cms.catchall',
		)->middleware($this->initRequestMiddleware);

		if ($this->frontendSession) {
			$catchallRoute->middleware($this->session);
		}

		return $catchallRoute;
	}

	protected function verifyCsrf(): VerifyCsrf
	{
		return new VerifyCsrf($this->config, $this->users, $this->factory, $this->logger);
	}

	protected function addApi(App $app): void
	{
		$path = $this->config->api->path;

		if ($path === null) {
			return;
		}

		$responses = new Api\Responses($this->factory);
		new Api\Routes(
			new Api\Headers($responses, $this->config->api->origins, $this->config->api->maxAge),
			new Api\Problems($responses, $this->logger, $this->config->debug()),
			$this->users,
			$this->config->api->anonymous,
		)->add($app, $path);
	}

	protected function addPanel(App $app): void
	{
		// A page loads a hundred of the panel's files, and none of them needs
		// the session or the user the panel's middleware would load for each.
		$app->group(
			$this->panelPath,
			static function (Group $files): void {
				$files->get('/assets/{version:[a-z0-9]{1,40}}/...slug', [Panel\Assets::class, 'asset'], 'asset');
				$files->get(
					'/vendor/{plugin:[a-z0-9-]{1,64}}/...slug',
					[Panel\Assets::class, 'vendor'],
					'vendor.asset',
				);
				// The router trims a trailing slash off a literal pattern, not off a parameter.
				$files->get(
					'{trailing:/}',
					static function (Request $request, Factory $factory): Response {
						$path = rtrim($request->getUri()->getPath(), '/');
						$query = $request->getUri()->getQuery();

						return Response::create($factory)->redirect($query === '' ? $path : "{$path}?{$query}", 301);
					},
					'index.slash',
				);
			},
			'cms.panel.',
		);
		$app->group(
			$this->panelPath,
			function (Group $panel) use ($app) {
				$renderers = new PanelRenderers($app);
				$panelAuth = new PanelAuth(
					$this->config,
					$this->users,
					$this->factory,
					$this->policy,
				);
				// PanelLocale runs after Session so the user attribute (and
				// with it the stored panel language preference) is available,
				// and before VerifyCsrf, whose refusal is in that language.
				$panel->middleware(
					new NoIndex($this->factory),
					new PanelFraming($this->config->panel->embed),
					$this->session,
					new PanelLocale($this->config),
					$this->verifyCsrf(),
				);

				$panel
					->get('/login', [Panel\Login::class, 'login'], 'login')
					->after($renderers->get('login'));
				$panel
					->post('/login', [Panel\Login::class, 'authenticate'], 'login.authenticate')
					->after($renderers->get('login'));
				$panel->post('/login/locale', [Panel\Preferences::class, 'guestLocale'], 'login.locale');
				$panel->get('/handoff/{token:[a-f0-9]{64}}', [Panel\Login::class, 'handoff'], 'handoff');
				$panel
					->get('/expired', [Panel\Login::class, 'expired'], 'expired')
					->after($renderers->get('expired'));
				$panel
					->get('/password', [Panel\PasswordReset::class, 'form'], 'password')
					->after($renderers->get('password'));
				$panel
					->post('/password', [Panel\PasswordReset::class, 'send'], 'password.send')
					->after($renderers->get('password'));
				$panel
					->get('/password/{token:[a-f0-9]{64}}', [Panel\PasswordReset::class, 'choose'], 'password.choose')
					->after($renderers->get('password'));
				$panel
					->post('/password/{token:[a-f0-9]{64}}', [Panel\PasswordReset::class, 'change'], 'password.change')
					->after($renderers->get('password'));
				$panel
					->post('/logout', [Panel\Login::class, 'logout'], 'logout')
					->middleware($panelAuth);
				$panel
					->post('/locale', [Panel\Preferences::class, 'locale'], 'locale')
					->middleware($panelAuth);
				$panel
					->get(
						'',
						[Panel\Index::class, 'index'],
						'index',
					)
					->middleware($panelAuth)
					->after($renderers->get('index'));

				if ($this->config->debug()) {
					$panel
						->get(
							'/styleguide',
							[Panel\Styleguide::class, 'index'],
							'styleguide',
						)
						->middleware($panelAuth)
						->after($renderers->get('styleguide'));
				}

				$panel
					->get(
						'/media',
						[Panel\Media::class, 'index'],
						'media',
					)
					->middleware($panelAuth)
					->after($renderers->get('media'));
				$uid = '{uid:[A-Za-z0-9-_.]{1,64}}';
				$type = '{type:[a-z][a-z0-9-]{0,63}}';
				$panel
					->post('/media/delete-many', [Panel\Media::class, 'deleteMany'], 'media.delete-many')
					->middleware($panelAuth);
				$panel
					->post("/media/{$uid}/replace", [Panel\Media::class, 'replace'], 'media.replace')
					->middleware($panelAuth);
				$panel
					->post("/media/{$uid}", [Panel\Media::class, 'save'], 'media.save')
					->middleware($panelAuth)
					->after($renderers->get('media'));
				$panel
					->post("/media/{$uid}/delete", [Panel\Media::class, 'delete'], 'media.delete')
					->middleware($panelAuth)
					->after($renderers->get('media'));
				$panel
					->get('/users', [Panel\Users::class, 'index'], 'users')
					->middleware($panelAuth)
					->after($renderers->get('users'));
				// Before the {uid} routes: the literal segment wins over a uid.
				$panel
					->get("/users/create/{$type}", [Panel\Users::class, 'create'], 'users.create')
					->middleware($panelAuth)
					->after($renderers->get('user'));
				$panel
					->post("/users/create/{$type}", [Panel\Users::class, 'store'], 'users.store')
					->middleware($panelAuth)
					->after($renderers->get('editor-save'));
				$panel
					->get("/users/{$uid}", [Panel\Users::class, 'edit'], 'users.edit')
					->middleware($panelAuth)
					->after($renderers->get('user'));
				$panel
					->post("/users/{$uid}", [Panel\Users::class, 'update'], 'users.update')
					->middleware($panelAuth)
					->after($renderers->get('editor-save'));
				$panel
					->get('/system-info', [Panel\SystemInfo::class, 'index'], 'system-info')
					->middleware($panelAuth)
					->after($renderers->get('system-info'));
				$panel
					->get('/profile', [Panel\Users::class, 'profile'], 'profile')
					->middleware($panelAuth)
					->after($renderers->get('user'));
				$panel
					->post('/profile', [Panel\Users::class, 'saveProfile'], 'profile.save')
					->middleware($panelAuth)
					->after($renderers->get('editor-save'));
				$panel
					->get('/profile/tokens', [Panel\Tokens::class, 'index'], 'profile.tokens')
					->middleware($panelAuth)
					->after($renderers->get('tokens'));
				$panel
					->post('/profile/tokens', [Panel\Tokens::class, 'store'], 'profile.tokens.store')
					->middleware($panelAuth)
					->after($renderers->get('tokens'));
				$panel
					->post("/profile/tokens/{$uid}/delete", [Panel\Tokens::class, 'revoke'], 'profile.tokens.revoke')
					->middleware($panelAuth);
				$panel
					->post("/users/{$uid}/delete", [Panel\Users::class, 'delete'], 'users.delete')
					->middleware($panelAuth)
					->after($renderers->get('editor-save'));
				$panel
					->get(
						'/menus',
						[Panel\Menus::class, 'index'],
						'menus',
					)
					->middleware($panelAuth)
					->after($renderers->get('menus'));
				// Before the {menu} routes: the literal segment wins over a
				// menu handle of the same name, and the handle validation
				// reserves it.
				$panel
					->get(
						'/menus/create',
						[Panel\Menus::class, 'create'],
						'menus.create',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu-form'));
				$panel
					->post(
						'/menus/create',
						[Panel\Menus::class, 'store'],
						'menus.store',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu-form'));
				// The menu's own fields live on its tree screen, so this only
				// takes the write and answers with that screen.
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/edit',
						[Panel\Menus::class, 'update'],
						'menu.update',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu'));
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/delete',
						[Panel\Menus::class, 'delete'],
						'menu.delete',
					)
					->middleware($panelAuth);
				$panel
					->get(
						'/menus/{menu:[a-z0-9-]{1,32}}',
						[Panel\Menus::class, 'menu'],
						'menu',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu'));
				// Before the {item} route: the literal segment wins, and item
				// ids are generated uids that never collide with it.
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/item/create',
						[Panel\Menus::class, 'storeItem'],
						'menu.item.store',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu'));
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/item/{item:[A-Za-z0-9_-]{1,64}}/move',
						[Panel\Menus::class, 'moveItem'],
						'menu.item.move',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/item/{item:[A-Za-z0-9_-]{1,64}}/delete',
						[Panel\Menus::class, 'deleteItem'],
						'menu.item.delete',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/menus/{menu:[a-z0-9-]{1,32}}/item/{item:[A-Za-z0-9_-]{1,64}}',
						[Panel\Menus::class, 'updateItem'],
						'menu.item.update',
					)
					->middleware($panelAuth)
					->after($renderers->get('menu'));
				$panel
					->get(
						'/collection/{collection}',
						[Panel\Collection::class, 'collection'],
						'collection',
					)
					->middleware($panelAuth)
					->after($renderers->get('collection'));
				// Before the editor's other node routes: `create` is no uid there.
				$this->editorRoutes($panel, $renderers, $panelAuth);
				$panel
					->get(
						'/node/create/{type:[A-Za-z0-9-_.]{1,64}}/dialog',
						[Panel\Editor::class, 'createDialog'],
						'editor.create.dialog',
					)
					->middleware($panelAuth)
					->after($renderers->get('editor-create'));
				$panel
					->post(
						'/collection/{collection}/position',
						[Panel\Collection::class, 'position'],
						'collection.position',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/collection/{collection}/bulk/publish',
						[Panel\Bulk::class, 'publish'],
						'collection.bulk.publish',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/collection/{collection}/bulk/delete',
						[Panel\Bulk::class, 'delete'],
						'collection.bulk.delete',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/collection/{collection}/bulk/duplicate',
						[Panel\Bulk::class, 'duplicate'],
						'collection.bulk.duplicate',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/delete',
						[Panel\Editor::class, 'delete'],
						'editor.delete',
					)
					->middleware($panelAuth)
					->after($renderers->get('toast'));
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/discard',
						[Panel\Editor::class, 'discard'],
						'editor.discard',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/preview',
						[Panel\Editor::class, 'preview'],
						'editor.preview',
					)
					->middleware($panelAuth)
					->after($renderers->get('editor-preview'));
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/duplicate',
						[Panel\Editor::class, 'duplicate'],
						'editor.duplicate',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/visibility',
						[Panel\Editor::class, 'visibility'],
						'editor.visibility',
					)
					->middleware($panelAuth)
					->after($renderers->get('editor-visibility'));
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/autosave',
						[Panel\Editor::class, 'autosave'],
						'editor.autosave',
					)
					->middleware($panelAuth);
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/autosave/discard',
						[Panel\Editor::class, 'discardAutosave'],
						'editor.autosave.discard',
					)
					->middleware($panelAuth);
				$panel
					->get(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/autosave/diff',
						[Panel\Editor::class, 'editsDiff'],
						'editor.autosave.diff',
					)
					->middleware($panelAuth)
					->after($renderers->get('node-edits-diff'));
				$panel
					->get(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/history',
						[Panel\Editor::class, 'history'],
						'editor.history',
					)
					->middleware($panelAuth)
					->after($renderers->get('node-history'));
				$panel
					->get(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/history/{revision:[0-9]{1,18}}/diff',
						[Panel\Editor::class, 'versionDiff'],
						'editor.history.diff',
					)
					->middleware($panelAuth)
					->after($renderers->get('node-history-diff'));
				$panel
					->post(
						'/node/{node:[A-Za-z0-9-_.]{1,64}}/history/{revision:[0-9]{1,18}}/load',
						[Panel\Editor::class, 'loadVersion'],
						'editor.history.load',
					)
					->middleware($panelAuth);

				foreach ($this->pluginPanels as $plugin) {
					$panel->group(
						'/' . $plugin['id'],
						static function (Group $group) use ($plugin, $panelAuth, $renderers): void {
							$group->middleware(new PanelPlugin($plugin['id']), $panelAuth);
							$plugin['routes'](new PanelRoutes($group, $renderers));
						},
						$plugin['id'] . '.',
					);
				}
			},
			'cms.panel.',
		);
		$this->addEmbed($app);
	}

	/**
	 * The embedded editor's routes below `{panel}/~{key}`, whose key names
	 * its session in place of a cookie, and the page that says it ended.
	 */
	protected function addEmbed(App $app): void
	{
		$app->group(
			$this->panelPath,
			function (Group $panel) use ($app): void {
				$panel->middleware(
					new NoIndex($this->factory),
					new PanelFraming($this->config->panel->embed),
					new PanelLocale($this->config),
				);
				$panel
					->get('/~expired', [Panel\Embed::class, 'expired'], 'expired')
					->after(new PanelRenderers($app)->get('embed-expired'));
			},
			'cms.panel.embed.',
		);
		$app->group(
			$this->panelPath . '/~{embed:' . EmbedSessions::KEY_PATTERN . '}',
			function (Group $embed) use ($app): void {
				$embed->middleware(
					new NoIndex($this->factory),
					new PanelFraming($this->config->panel->embed),
					new EmbedSession(
						$this->config,
						$this->users,
						$this->policy,
						$this->factory,
						new EmbedSessions($this->config),
					),
					new PanelLocale($this->config),
					$this->verifyCsrf(),
				);
				$embed->get('/alive', [Panel\Embed::class, 'alive'], 'alive');
				$embed->get('/unavailable', [Panel\Embed::class, 'unavailable'], 'unavailable');
				$this->editorRoutes($embed, new PanelRenderers($app), null);
				// Last, so an address the embed does not know shows its own
				// page instead of reaching the page catchall.
				$embed->get('/...slug', [Panel\Embed::class, 'unavailable'], 'missing');
			},
			'cms.panel.embed.',
		);
	}

	/**
	 * The node editor's routes and those its fields call, which the panel
	 * and the embedded editor share. The embed's session middleware stands
	 * in for PanelAuth there.
	 */
	protected function editorRoutes(Group $group, PanelRenderers $renderers, ?PanelAuth $auth): void
	{
		$guard = static fn(Route $route): Route => $auth === null ? $route : $route->middleware($auth);
		$type = '{type:[A-Za-z0-9-_.]{1,64}}';
		$node = '{node:[A-Za-z0-9-_.]{1,64}}';
		$field = '{field:[A-Za-z0-9_]{1,64}}';

		// Media::upload() checks the permission itself and answers JSON.
		$group->post('/upload/{mediatype:(image|file|video)}', [Media::class, 'upload'], 'upload');
		$guard($group->get('/media/picker', [Panel\Media::class, 'picker'], 'media.picker'))
			->after(
				$renderers->get('media'),
			);
		$guard($group->get('/media/search', [Panel\Media::class, 'search'], 'media.search'));
		$guard($group->get('/reference/search', [Panel\Reference::class, 'search'], 'reference.search'));
		$guard($group->get('/reference/nodes', [Panel\Reference::class, 'nodes'], 'reference.nodes'));
		$guard($group->get('/reference/labels', [Panel\Reference::class, 'labels'], 'reference.labels'));
		$guard($group->get("/node/create/{$type}", [Panel\Editor::class, 'create'], 'editor.create'))
			->after(
				$renderers->get('editor'),
			);
		$guard($group->post("/node/create/{$type}", [Panel\Editor::class, 'store'], 'editor.store'))
			->after(
				$renderers->get('editor-save'),
			);
		$guard(
			$group->post("/node/create/{$type}/paths", [Panel\Editor::class, 'createPaths'], 'editor.create.paths'),
		)
			->after($renderers->get('editor-paths'));
		$guard($group->post(
			"/node/create/{$type}/blocks/{$field}",
			[Panel\Editor::class, 'createBlocks'],
			'editor.create.blocks',
		))->after($renderers->get('blocks-preview'));
		$guard($group->post("/node/{$node}/paths", [Panel\Editor::class, 'paths'], 'editor.paths'))
			->after(
				$renderers->get('editor-paths'),
			);
		$guard($group->post("/node/{$node}/blocks/{$field}", [Panel\Editor::class, 'blocks'], 'editor.blocks'))
			->after(
				$renderers->get('blocks-preview'),
			);
		$guard($group->get("/node/{$node}", [Panel\Editor::class, 'edit'], 'editor'))->after($renderers->get('editor'));
		$guard($group->post("/node/{$node}", [Panel\Editor::class, 'save'], 'editor.save'))
			->after(
				$renderers->get('editor-save'),
			);
	}
}
