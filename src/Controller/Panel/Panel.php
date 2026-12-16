<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Container\Container;
use Celema\Core\Exception\HttpForbidden;
use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Factory\Factory;
use Celema\Core\Request;
use Celema\Core\Response;
use Celema\Verba\Verba;
use Celema\Wire\Creator;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Collection\Listing;
use Cosray\Collection\Ref;
use Cosray\Collection\Schemas;
use Cosray\Config;
use Cosray\Context;
use Cosray\Contract\Columns;
use Cosray\Contract\Entries;
use Cosray\Exception\RuntimeException;
use Cosray\Icons\Provider as IconProvider;
use Cosray\Locale;
use Cosray\Locales;
use Cosray\Navigation;
use Cosray\NavigationItem;
use Cosray\NavLink;
use Cosray\Node\Types;
use Cosray\Panel\Client;
use Cosray\Panel\Cookie;
use Cosray\Panel\Embed as EmbedScope;
use Cosray\Panel\Extras;
use Cosray\Panel\NodeUrls;
use Cosray\Plugin\Assets as PluginAssets;
use Cosray\Renderer;
use Cosray\Security\Policy;
use Cosray\Session;
use Cosray\SystemNav;
use Cosray\User;
use Cosray\Util\Form;
use Cosray\Util\LiveReload;
use DateTimeZone;

/**
 * @phpstan-type SystemEntry array{
 *     label: string,
 *     url: string,
 *     icon: ?string,
 *     iconMeta: array{id: string, args: array<array-key, mixed>}|null,
 *     active: bool,
 * }
 */
abstract class Panel
{
	/**
	 * Which masthead area this screen belongs to. `content` and `system` render
	 * their rail here; `content` is the default because a project's own panel
	 * pages put their entry in that rail without knowing this constant exists.
	 */
	protected const string AREA = 'content';

	protected string $panelDir;
	private ?Client $client = null;

	public function __construct(
		protected Config $config,
		protected Container $container,
		protected readonly Request $request,
	) {
		$this->panelDir = __DIR__ . '/../../../panel';
	}

	/**
	 * Renders a panel page right away, for a status other than the 200 that
	 * the route's renderer gives a returned context.
	 *
	 * @param non-empty-string $template
	 * @param array<string, mixed> $context
	 */
	protected function render(Factory $factory, string $template, array $context, int $status): Response
	{
		$renderer = $this->container->tag(Renderer::class)->get('panel');

		return Response::create($factory)->html($renderer->render($template, $context), $status);
	}

	protected function tooManyAttempts(int $seconds): string
	{
		return __n('auth:too-many-attempts', 'auth:too-many-attempts-plural', (int) ceil($seconds / 60));
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	protected function context(array $data = []): array
	{
		$panelPath = $this->panelPath();
		$localeId = $this->localeId();
		$collections = $this->collections();
		$systemNav = $this->systemNav();
		$layer = $this->layer();

		return array_merge(
			[
				'debug' => $this->config->debug(),
				'env' => $this->config->env(),
				'layer' => $layer,
				'panelPath' => $panelPath,
				'panelBase' => $panelPath === '/' ? '/' : rtrim($panelPath, '/') . '/',
				'currentPath' => $this->request->uri()->getPath(),
				'area' => static::AREA,
				'dashboard' => $this->config->panel->dashboard,
				'homeUrl' => $this->homeUrl(),
				'contentUrl' => $this->firstUrl($collections),
				'menusUrl' => $this->menusUrl($panelPath),
				'systemUrl' => $systemNav[0]['url'] ?? null,
				'systemNav' => $systemNav,
				'logo' => $this->logo(),
				'localeId' => $localeId,
				'formatLocale' => $this->formatLocale(),
				'timezone' => $this->timezone()->getName(),
				'panelLocales' => $this->panelLocales(),
				'account' => $this->account(),
				'config' => $this->config,
				'renderIcon' => $this->renderIcon(...),
				'assetsBase' => $this->client()->url(),
				'importMap' => $this->client()->importMap(),
				'stylesheets' => $this->stylesheets(),
				'scripts' => $this->scripts(),
				'moduleScripts' => $this->moduleScripts(),
				'liveReload' => LiveReload::url($this->request),
				'csrfToken' => $this->csrfToken(),
				// Only a full document loads the entry; a swap reuses the modules.
				'modulePreloads' => $layer === 'document' ? $this->client()->preloads() : [],
				'collections' => $collections,
				'currentLink' => $this->currentLink($collections),
				'permits' => $this->permits(...),
				'rail' => match (static::AREA) {
					'content' => $collections !== [],
					'system' => $systemNav !== [],
					default => false,
				},
				'messages' => $this->messages(),
				'panelCookie' => $this->panelCookie(),
				'fitFrame' => $this->fitFrame(),
			],
			$data,
		);
	}

	private function panelCookie(): Cookie
	{
		$value = $this->request->cookie(Cookie::NAME, '');
		$cookie = Cookie::parse(is_string($value) ? $value : '');
		$embed = $this->request->get('embed', null);

		// An embedded editor takes the scheme of the application around it, which has no cookie to tell.
		return $embed instanceof EmbedScope && $embed->scheme !== null
			? $cookie->with('theme', $embed->scheme)
			: $cookie;
	}

	/** Whether the page is an editor in a frame its host sizes to the editor's content. */
	private function fitFrame(): bool
	{
		$embed = $this->request->get('embed', null);

		return $embed instanceof EmbedScope && $embed->fit;
	}

	/**
	 * How much of the panel a response renders. htmx names the element it is
	 * about to swap, and that boundary is where the layer templates stop: the
	 * content region for navigation inside an area, the frame for an area
	 * switch, the whole body for a history restore, the document otherwise.
	 */
	protected function layer(): string
	{
		// A restore swaps the body. It has to come first: htmx sends this header
		// alone, without the ones every other request carries.
		if ($this->request->hasHeader('HX-History-Restore-Request')) {
			return 'shell';
		}

		if (!$this->request->hasHeader('HX-Request')) {
			return 'document';
		}

		// Anything else aimed at the body, which htmx flags as a full render.
		if ($this->request->header('HX-Request-Type') === 'full') {
			return 'shell';
		}

		return $this->target() === 'frame' ? 'frame' : 'main';
	}

	/** The session's CSRF token, which unsafe panel requests must carry. */
	protected function csrfToken(): string
	{
		$session = $this->request->get('session', null);

		if (!$session instanceof Session) {
			return '';
		}

		// A sign-out earlier in this request ended the session, and the token needs a new
		// one. Without strict mode, start() alone would resume the id whose cookie is deleted.
		if (!$session->active()) {
			$session->start();
			$session->regenerate();
		}

		return $session->csrf->token();
	}

	/** The id of the element an htmx request swaps, if any. */
	protected function target(): string
	{
		// The header reads `<tag>#<id>`; only the id names a panel region.
		$target = $this->request->header('HX-Target');
		$hash = strrpos($target, '#');

		return $hash === false ? '' : substr($target, $hash + 1);
	}

	/**
	 * The `panel` catalog for the active locale as the payload the panel's
	 * verba runtime boots from, with the plugin domains registered for
	 * scripts. `panel` holds exactly the strings the panel scripts use
	 * (extracted by the JavascriptScanner), so the browser never receives
	 * backend-only messages. Empty when no translator is active (e.g.
	 * outside the request pipeline).
	 *
	 * @return array{
	 *     locale: string,
	 *     domains: list<array{
	 *         domain: string,
	 *         plural: string,
	 *         messages: array<array-key, string|list<string>>,
	 *         contexts?: array<array-key, array<array-key, string|list<string>>>,
	 *     }>,
	 * }
	 */
	protected function messages(): array
	{
		$locales = $this->container->has(Locales::class) ? $this->container->get(Locales::class) : null;
		$domains = $locales instanceof Locales ? $locales->scriptDomains() : ['panel'];

		return Verba::translator()?->exportMany($domains) ?? ['locale' => $this->localeId(), 'domains' => []];
	}

	/** The panel's base URL, which carries the session key in an embedded editor. */
	protected function panelPath(): string
	{
		$embed = $this->request->get('embed', null);

		return $embed instanceof EmbedScope ? $embed->base : $this->config->panel->url;
	}

	/**
	 * A URL below the pages of the plugin whose panel route handles the
	 * request, `{panel.path}/{id}{path}`, or below the panel elsewhere.
	 *
	 * @param array<string, mixed> $query
	 */
	protected function url(string $path = '', array $query = []): string
	{
		$plugin = $this->request->get('plugin', null);
		$url = rtrim($this->panelPath(), '/') . (is_string($plugin) ? '/' . $plugin : '') . $path;
		$url = $url === '' ? '/' : $url;

		return $query === [] ? $url : $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
	}

	/**
	 * A 303 back to a collection listing with the listing query the request
	 * URL carried, so the editor lands on the view they acted in.
	 *
	 * @param array<string, string> $extra
	 */
	protected function listingRedirect(Factory $factory, string $collection, array $extra = []): Response
	{
		$params = [];

		foreach (['q', 'sort', 'dir', 'offset', 'limit', 'parent', 'view', 'open'] as $key) {
			$value = $this->request->param($key, '');

			if (is_string($value) && trim($value) !== '') {
				$params[$key] = trim($value);
			}
		}

		$path = $this->panelPath() . '/collection/' . rawurlencode($collection);
		$query = http_build_query([...$params, ...$extra], '', '&', PHP_QUERY_RFC3986);

		return Response::create($factory)->redirect($query === '' ? $path : $path . '?' . $query, 303);
	}

	/**
	 * Opens the node's editor again once the response's own swaps, like a
	 * toast, are done: for an action that changes what the editor shows in
	 * several places, like that of a publish option. The editor's unsaved
	 * edits come back as the user's autosave.
	 */
	protected function reloadEditor(Response $response, string $uid): Response
	{
		return self::reloadTo($response, new NodeUrls($this->panelPath())->edit($uid));
	}

	/**
	 * Has htmx open a page in the main area, as after a form dropped what
	 * the editor showed: a followed redirect would land on the form's
	 * hx-swap="none" and render nothing. The source stands the
	 * unsaved-changes guard aside, and the form's confirmation, which the
	 * POST already asked, is not asked again.
	 */
	protected static function reloadTo(Response $response, string $path): Response
	{
		return $response->header('HX-Location', json_encode([
			'path' => $path,
			'target' => '#main',
			'swap' => 'innerHTML show:top',
			'source' => '#editor-leave',
			'confirm' => false,
			'replace' => 'true',
		], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}

	/**
	 * Where the logo and the panel root lead. Without the dashboard that is the
	 * first remaining masthead area: content, or media for a project without
	 * collections.
	 */
	protected function homeUrl(): string
	{
		$panelPath = $this->panelPath();

		if ($this->config->panel->dashboard) {
			return $panelPath;
		}

		return $this->firstUrl($this->collections()) ?? $panelPath . '/media';
	}

	/**
	 * Submitted form data with fallbacks for request pipelines that do
	 * not populate the parsed body (JSON and urlencoded raw bodies).
	 *
	 * @return array<array-key, mixed>
	 */
	protected function formData(): array
	{
		return Form::body($this->request);
	}

	/** The locale dates and numbers are formatted in, like `en_GB`; see Middleware\PanelLocale::format(). */
	protected function formatLocale(): string
	{
		$locale = $this->request->get('formatLocale', null);

		return is_string($locale) ? $locale : $this->localeId();
	}

	/** The time zone of the panel's timestamps; see Middleware\PanelLocale::timezone(). */
	protected function timezone(): DateTimeZone
	{
		$timezone = $this->request->get('panelTimezone', null);

		return $timezone instanceof DateTimeZone ? $timezone : $this->config->app->timezone;
	}

	protected function localeId(): string
	{
		$panelLocale = $this->request->get('panelLocale', null);

		if (is_string($panelLocale)) {
			return $panelLocale;
		}

		$locale = $this->request->get('locale', null);

		return $locale instanceof Locale ? $locale->id : 'en';
	}

	/**
	 * The selectable panel UI languages, mapped to their capitalized native
	 * names (e.g. `['de' => 'Deutsch', 'fr' => 'Français', 'pt_BR' =>
	 * 'Português (Brasil)']`).
	 *
	 * @return array<string, string>
	 */
	protected function panelLocales(): array
	{
		$ids = $this->request->get('panelLocales', []);
		$titles = [];

		/** @var string $id */
		foreach (is_array($ids) ? $ids : [] as $id) {
			$title = \Locale::getDisplayName($id, $id);
			$titles[$id] = $title === false ? $id : mb_ucfirst($title);
		}

		return $titles;
	}

	/** @return list<string> */
	private function stylesheets(): array
	{
		return [
			...$this->config->panel->theme,
			$this->client()->url('styles/panel.css'),
			...$this->extras()->css($this->client()),
		];
	}

	/**
	 * Classic scripts, htmx first: plugins rely on its global.
	 *
	 * @return list<string>
	 */
	private function scripts(): array
	{
		return [...$this->client()->scripts(), ...$this->extras()->scripts($this->client())];
	}

	/** @return list<string> */
	private function moduleScripts(): array
	{
		return [$this->client()->url('src/panel.js'), ...$this->extras()->moduleScripts($this->client())];
	}

	protected function client(): Client
	{
		return $this->client ??= new Client(
			$this->config,
			plugins: $this->container->instance(PluginAssets::class),
		);
	}

	private function extras(): Extras
	{
		return $this->container->instance(Extras::class);
	}

	private function logo(): ?string
	{
		$logo = $this->config->panel->logo;

		if ($logo === null) {
			return null;
		}

		$logo = trim((string) $logo);

		return $logo === '' ? null : $logo;
	}

	/**
	 * The content rail's entries the user may see. Cosmetic gating only, like
	 * menusUrl(): a collection's routes do not check its permission.
	 *
	 * @return list<NavigationItem>
	 */
	protected function collections(): array
	{
		return $this->navigation()->items($this->permits(...));
	}

	protected function navigation(): Navigation
	{
		return $this->container->instance(Navigation::class);
	}

	/** The registered collection a panel URL names; unknown handles are not found. */
	protected function ref(string $handle): Ref
	{
		try {
			return $this->navigation()->ref($handle);
		} catch (RuntimeException $e) {
			throw new HttpNotFound($this->request, previous: $e);
		}
	}

	/**
	 * The panel listing of a registered collection. A collection class is
	 * only instantiated when it implements Entries or Columns; it is then
	 * created for the request and shares the listing's CMS instance.
	 */
	protected function listing(Ref $ref): Listing
	{
		$creator = new Creator($this->container);
		$context = $creator->resolve(Context::class, predefinedTypes: [Request::class => $this->request]);
		assert($context instanceof Context, 'The request context must be available');
		$cms = $creator->resolve(Cms::class, predefinedTypes: [Context::class => $context]);
		assert($cms instanceof Cms, 'The CMS must be available');
		$collection = is_a($ref->class, Entries::class, true) || is_a($ref->class, Columns::class, true)
			? $context->create($ref->class, [Cms::class => $cms])
			: null;
		$schemas = $this->container->instance(Schemas::class);
		$types = $this->container->instance(Types::class);

		return new Listing($schemas->of($ref->class), $cms, $types, $collection);
	}

	/**
	 * Where the masthead's content entry goes: the first entry of the rail, in
	 * the rail's own order. Null when a project defines no collections.
	 *
	 * @param list<NavigationItem> $items
	 */
	private function firstUrl(array $items): ?string
	{
		foreach ($items as $item) {
			if ($item instanceof NavLink) {
				return $item->url;
			}

			$slug = $item->slug();

			if ($slug !== null) {
				return $this->panelPath() . '/collection/' . $slug;
			}

			$url = $this->firstUrl($item->children($this->permits(...)));

			if ($url !== null) {
				return $url;
			}
		}

		return null;
	}

	/**
	 * The system rail, whose first entry the masthead's gear opens. Every
	 * signed-in user has at least the profile. Cosmetic gating only, like
	 * menusUrl(): the routes enforce their permissions themselves.
	 *
	 * @return list<SystemEntry>
	 */
	private function systemNav(): array
	{
		if (!$this->request->get('user', null) instanceof User) {
			return [];
		}

		$panelPath = $this->panelPath();
		$path = $this->request->uri()->getPath();
		$entries = [];

		if ($this->permits('edit-users')) {
			$entries[] = $this->systemEntry(__('nav:users'), $panelPath . '/users', 'people');
		}

		if ($this->permits('view-system-info')) {
			$entries[] = $this->systemEntry(__('nav:system-info'), $panelPath . '/system-info', 'info-circle');
		}

		foreach ($this->container->instance(SystemNav::class)->links() as $link) {
			$permission = $link->meta->permission;

			if ($permission !== null && !$this->permits($permission)) {
				continue;
			}

			$entries[] = [
				'label' => __($link->meta->label),
				'url' => $link->url,
				'icon' => null,
				'iconMeta' => $link->meta->icon,
				'active' => $link->active($path),
			];
		}

		$entries[] = $this->systemEntry(__('nav:profile'), $panelPath . '/profile', 'person');
		$lengths = array_map(static fn(array $entry): int => $entry['active'] ? strlen($entry['url']) : -1, $entries);
		$longest = max($lengths);

		foreach ($entries as $index => $entry) {
			$entries[$index]['active'] = $longest >= 0 && $lengths[$index] === $longest;
		}

		return $entries;
	}

	/**
	 * The content rail's link that is current on the request path: the one
	 * with the longest match when several are.
	 *
	 * @param list<NavigationItem> $items
	 */
	private function currentLink(array $items): ?NavLink
	{
		$path = $this->request->uri()->getPath();
		$current = null;
		$longest = -1;
		$queue = $items;

		while ($queue !== []) {
			$item = array_shift($queue);

			if ($item instanceof NavLink) {
				$length = $item->match($path);

				if ($length !== null && $length > $longest) {
					$current = $item;
					$longest = $length;
				}

				continue;
			}

			array_push($queue, ...$item->children($this->permits(...)));
		}

		return $current;
	}

	/** @return SystemEntry */
	private function systemEntry(string $label, string $url, string $icon): array
	{
		$path = $this->request->uri()->getPath();

		return [
			'label' => $label,
			'url' => $url,
			'icon' => $icon,
			'iconMeta' => null,
			'active' => $path === $url || str_starts_with($path, $url . '/'),
		];
	}

	/**
	 * The masthead's menus entry, null for users without the permission.
	 * Cosmetic gating only — the menu routes enforce `edit-menus`
	 * themselves through the permission middleware.
	 */
	private function menusUrl(string $panelPath): ?string
	{
		return $this->permits('edit-menus') ? $panelPath . '/menus' : null;
	}

	/**
	 * The user PanelAuth attached to the request, signed in by session or by
	 * token alike. Routes without PanelAuth have none.
	 */
	protected function currentUser(): User
	{
		$user = $this->request->get('user', null);

		return $user instanceof User ? $user : throw new HttpForbidden($this->request);
	}

	/** The current user as the author of a change. */
	protected function actor(): Actor
	{
		return new Actor($this->currentUser()->id);
	}

	protected function permits(string $permission): bool
	{
		$user = $this->request->get('user', null);

		return $this->container
			->instance(Policy::class)
			->permits($user instanceof User ? $user : null, $permission);
	}

	/** @return array{name: ?string, avatar: array{label: string, initials: string, hue: int}, title: string, detail: string}|null */
	private function account(): ?array
	{
		$user = $this->request->get('user', null);

		if (!$user instanceof User) {
			return null;
		}

		$avatar = $user->avatar();

		return [
			'name' => $user->name,
			'avatar' => $avatar->array(),
			'title' => $avatar->label,
			'detail' => $user->email !== $avatar->label ? $user->email : '',
		];
	}

	/** @param array{id: string, args?: array<array-key, mixed>}|null $icon */
	private function renderIcon(?array $icon): string
	{
		if ($icon === null) {
			return '';
		}

		$id = $icon['id'] ?? null;

		if (!is_string($id) || trim($id) === '') {
			return '';
		}

		$service = $this->container->instance(IconProvider::class);
		$args = $icon['args'] ?? [];

		return $service->icon(trim($id), is_array($args) ? $args : []);
	}
}
