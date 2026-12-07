<?php

declare(strict_types=1);

namespace Cosray;

use Celema\Core\App;
use Celema\Core\Plugin as CorePlugin;
use Closure;
use Cosray\Exception\RuntimeException;
use Cosray\Middleware\AddLocale;
use Countable;
use Iterator;
use Override;
use Psr\Http\Message\ServerRequestInterface as Request;

/** @implements Iterator<string, Locale> */
class Locales implements Iterator, Countable, CorePlugin
{
	/** @var array<string, Locale> */
	protected array $locales = [];

	/** @var array<string, string> App translation domains, mapped to their catalog dir. */
	protected array $catalogs = [];

	/** @var array<string, string> Plugin translation domains, mapped to their catalog dir. */
	protected array $pluginCatalogs = [];

	/** @var list<string> */
	protected array $scriptDomains = ['panel'];

	protected ?string $default = null;
	protected ?Closure $negotiator = null;

	#[Override]
	public function load(App $app): void
	{
		$app->middleware(new AddLocale($this));
		$app->register(self::class, $this);
	}

	/**
	 * Register a translation domain and the directory holding its
	 * `<domain>.<locale>.php` catalog files. Domains registered here are
	 * searched before Cosray's own catalogs, so an app can shadow any id.
	 */
	public function catalog(string $domain, string $dir): void
	{
		$this->catalogs = [$domain => $dir] + $this->catalogs;
	}

	/**
	 * Register a plugin's translation domain, searched after the app's
	 * domains and before Cosray's own. With `$scripts`, the panel also
	 * sends the domain's catalog to its scripts.
	 */
	public function pluginCatalog(string $domain, string $dir, bool $scripts = false): void
	{
		$this->pluginCatalogs[$domain] = $dir;

		if ($scripts && !in_array($domain, $this->scriptDomains, true)) {
			$this->scriptDomains[] = $domain;
		}
	}

	/**
	 * The domain cascade for the runtime translator: registered app domains
	 * first, then the plugins' domains, Cosray's bundled catalogs last.
	 *
	 * @return array<string, string>
	 */
	public function catalogs(): array
	{
		$dir = dirname(__DIR__) . '/lang';

		return $this->catalogs + $this->pluginCatalogs + ['cosray' => $dir, 'panel' => $dir];
	}

	/**
	 * The domains whose catalogs the panel sends to its scripts: `panel`,
	 * which holds just the strings core's scripts use, and the plugin
	 * domains registered for scripts.
	 *
	 * @return list<string>
	 */
	public function scriptDomains(): array
	{
		return $this->scriptDomains;
	}

	/**
	 * The locale ids selectable as panel UI language: those whose `cosray`
	 * and `panel` domains both ship a catalog file, in alphabetical order.
	 * Independent of the content locales registered with {@see self::add()}.
	 *
	 * @return list<string>
	 */
	public function panelLocales(): array
	{
		$catalogs = $this->catalogs();

		return array_values(array_intersect(
			self::catalogLocales('cosray', $catalogs['cosray']),
			self::catalogLocales('panel', $catalogs['panel']),
		));
	}

	/** @return list<string> */
	protected static function catalogLocales(string $domain, string $dir): array
	{
		$ids = [];

		foreach (glob($dir . '/' . $domain . '.*.php') ?: [] as $file) {
			$id = substr(basename($file, '.php'), strlen($domain) + 1);

			if (preg_match('/^[A-Za-z0-9_-]+$/', $id) === 1) {
				$ids[] = $id;
			}
		}

		return $ids;
	}

	/**
	 * @param array<string>|null $domains
	 * @return void
	 */
	public function add(
		string $id,
		string $title,
		?string $fallback = null,
		?string $pgDict = null,
		?array $domains = null,
		?string $urlPrefix = null,
	) {
		// The first locale is always the default one
		if ($this->default === null) {
			$this->default = $id;
		}

		$this->locales[$id] = new Locale($this, $id, $title, $fallback, $pgDict, $domains, $urlPrefix);
	}

	public function get(string $id): Locale
	{
		return $this->locales[$id];
	}

	/**
	 * These locales alone, in the given order, for a request that names
	 * its own: the first is the default, and each falls back to the next
	 * in place of its configured fallback. Unknown ids are left out.
	 *
	 * @param list<string> $ids
	 */
	public function ordered(array $ids): static
	{
		$ids = array_values(array_unique(array_filter($ids, $this->exists(...))));
		$ordered = clone $this;
		$ordered->locales = [];
		$ordered->default = $ids[0] ?? null;

		foreach ($ids as $position => $id) {
			$ordered->locales[$id] = $this->locales[$id]->within($ordered, $ids[$position + 1] ?? null);
		}

		return $ordered;
	}

	/** @return list<string> */
	public function ids(): array
	{
		return array_keys($this->locales);
	}

	/**
	 * Counting must not move the cursor: callers ask how many locales there
	 * are from inside a `foreach` over the same object.
	 */
	#[Override]
	public function count(): int
	{
		return count($this->locales);
	}

	#[Override]
	public function rewind(): void
	{
		reset($this->locales);
	}

	#[Override]
	public function current(): Locale
	{
		return current($this->locales) ?: throw new RuntimeException('The locales iterator is past its end');
	}

	#[Override]
	public function key(): string
	{
		return key($this->locales) ?? throw new RuntimeException('The locales iterator is past its end');
	}

	#[Override]
	public function next(): void
	{
		next($this->locales);
	}

	#[Override]
	public function valid(): bool
	{
		return key($this->locales) !== null;
	}

	public function getDefault(): Locale
	{
		// default locale from config file
		if ($this->default === null) {
			throw new RuntimeException('Default locale not available');
		}

		return $this->locales[$this->default];
	}

	public function negotiate(Request $request): Locale
	{
		if ($this->negotiator) {
			return ($this->negotiator)($request, $this->locales, $this->getDefault());
		}

		return $this->fromRequest($request, $this->locales, $this->getDefault());
	}

	public function setNegotiator(Closure $func): void
	{
		$this->negotiator = $func;
	}

	/** @param array<string, Locale> $locales */
	protected function fromRequest(Request $request, array $locales, Locale $default): Locale
	{
		$uri = $request->getUri();

		// From query paramter
		$locale = $request->getQueryParams()['locale'] ?? null;

		if ($locale && $this->exists($locale)) {
			return $locales[$locale];
		}

		// By domain
		$host = strtolower(explode(':', $uri->getHost())[0]);

		foreach ($locales as $locale) {
			foreach ($locale->domains as $domain) {
				if ($host === $domain) {
					return $locale;
				}
			}
		}

		// From URL path prefix. e. g. http://example.com/en_EN/path/to/page
		$prefix = explode('/', trim($uri->getPath(), '/'))[0];

		foreach ($locales as $locale) {
			if ($prefix === $locale->urlPrefix) {
				return $locale;
			}
		}

		// From session
		$session = $request->getAttribute('session', null);

		if ($session) {
			$locale = $session->get('locale', false);

			if ($locale && $this->exists($locale)) {
				return $locales[$locale];
			}
		}

		// From the locales the browser says the user accepts
		// $locale = $this->fromBrowser($request);
		// if ($locale && $this->exists($locale)) {
		//    return $locales[$locale];
		// }

		return $default;
	}

	public function exists(string $id): bool
	{
		return array_key_exists($id, $this->locales);
	}

	protected function fromBrowser(Request $request): string|false
	{
		$accepted = $request->getHeaderLine('Accept-Language');

		if ($accepted !== '') {
			preg_match_all(
				'/([a-z]{1,8}(-[a-z]{1,8})?)\s*(;\s*q\s*=\s*(1|0\.[0-9]+))?/i',
				$accepted,
				$matches,
			);

			if (count($matches[1])) {
				$langs = array_combine($matches[1], $matches[4]);

				foreach ($langs as $lang => $val) {
					if ($val !== '') {
						continue;
					}

					$langs[$lang] = 1;
				}

				arsort($langs, SORT_NUMERIC);

				foreach ($langs as $lang => $val) {
					if ($this->exists($lang)) {
						return $lang;
					}

					$lang = str_replace('-', '_', $lang);

					if ($this->exists($lang)) {
						return $lang;
					}

					$lang = strtok($lang, '_');

					if ($this->exists($lang)) {
						return $lang;
					}
				}
			}
		}

		return false;
	}
}
