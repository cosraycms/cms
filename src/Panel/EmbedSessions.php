<?php

declare(strict_types=1);

namespace Cosray\Panel;

use Cosray\Config;
use Cosray\Security\Policy;
use Cosray\Session;
use Cosray\User;

/**
 * Sessions of embedded editors. Their key travels in the path of every
 * request, `{panel}/~{key}/…`, and no cookie is set: an application on
 * another site frames the editor, where browsers withhold third-party
 * cookies. The key is the id of a PHP session, so the user, the CSRF token
 * and the content locale work as in any panel session. The session
 * middleware refuses these sessions, so a key is no session cookie.
 */
final class EmbedSessions
{
	/** Seconds between opening a session and its first request. */
	public const int OPEN = 300;

	/** Seconds a session survives without a request; the editor keeps it alive while it is open. */
	public const int IDLE = 3600;

	/** Seconds a session lasts at most. */
	public const int MAX = 28800;

	public const string KEY_PATTERN = '[a-f0-9]{64}';

	private const string DATA = 'cosray_embed';

	public function __construct(
		private readonly Config $config,
	) {}

	/**
	 * Whether the user may edit embedded: with `embed`, which opens nothing
	 * else of the panel, or with `panel`, which covers it.
	 */
	public static function permits(Policy $policy, User $user): bool
	{
		return $policy->permits($user, 'embed') || $policy->permits($user, 'panel');
	}

	/**
	 * Opens a session for the user, limited to the scope, and returns its
	 * key. The scope holds `node` or `type`, and `fields`, `locales`,
	 * `content`, `library`, `pages`, `within`, `close`, `fit`, `scheme`,
	 * `publish` and `title` as Embed takes them.
	 *
	 * @param array{node: ?string, type: ?string, fields: ?list<string>, locales: ?list<string>, content: array<string, mixed>, library: bool, pages: bool, within: ?array<array-key, mixed>, close: bool, fit: bool, scheme: ?string, publish: bool, title: ?string} $scope
	 */
	public function open(User $user, array $scope): string
	{
		$key = bin2hex(random_bytes(32));
		$previous = (string) session_id();
		// Strict mode would refuse an id the store does not hold yet.
		$session = $this->session(strict: false);

		try {
			session_id($key);
			$session->start();
			$session->setUser($user);
			$session->set(self::DATA, [...$scope, 'opened' => time(), 'seen' => null]);
			$session->close();
		} finally {
			session_id($previous);
		}

		return $key;
	}

	/**
	 * The session with this key, active and marked as used now, or null when
	 * it does not exist or has expired. The caller closes it and restores the
	 * session id the process had before.
	 */
	public function resume(string $key): ?Session
	{
		$session = $this->session(strict: true);
		session_id($key);
		$session->start();
		$data = $session->get(self::DATA, null);
		$now = time();

		// Strict mode gives an unknown key a new, empty session.
		if (session_id() !== $key || !is_array($data) || !self::current($data, $now)) {
			$session->destroy();

			return null;
		}

		$session->set(self::DATA, [...$data, 'seen' => $now]);

		return $session;
	}

	/** Whether the active session is an embedded editor's, which only the key in a path may resume. */
	public static function owns(Session $session): bool
	{
		return $session->has(self::DATA);
	}

	/** The scope of a resumed session as the requests below its key carry it. */
	public function embed(Session $session, string $key): Embed
	{
		$data = (array) $session->get(self::DATA, []);
		$content = $data['content'] ?? [];

		return new Embed(
			base: $this->config->panel->url . '/~' . $key,
			node: self::stringOrNull($data['node'] ?? null),
			type: self::stringOrNull($data['type'] ?? null),
			fields: self::listOrNull($data['fields'] ?? null),
			locales: self::listOrNull($data['locales'] ?? null),
			content: is_array($content) ? array_filter($content, is_string(...), ARRAY_FILTER_USE_KEY) : [],
			origins: $this->config->panel->embed,
			library: ($data['library'] ?? true) !== false,
			within: is_array($data['within'] ?? null) ? $data['within'] : null,
			pages: ($data['pages'] ?? true) !== false,
			close: ($data['close'] ?? false) === true,
			fit: ($data['fit'] ?? false) === true,
			scheme: in_array($data['scheme'] ?? null, ['light', 'dark'], true) ? $data['scheme'] : null,
			publish: ($data['publish'] ?? true) !== false,
			title: self::stringOrNull($data['title'] ?? null),
		);
	}

	/** Moves a creating session on to the node it created. */
	public function created(Session $session, string $uid): void
	{
		$data = (array) $session->get(self::DATA, []);
		$session->set(self::DATA, [...$data, 'node' => $uid, 'content' => []]);
	}

	private function session(bool $strict): Session
	{
		$config = $this->config->session;

		return new Session(
			array_replace($config->options, [
				'use_cookies' => false,
				'use_only_cookies' => true,
				'use_strict_mode' => $strict,
				// The middleware sends its own Cache-Control.
				'cache_limiter' => '',
			]),
			$this->config->app->name,
			$config->handler,
		);
	}

	/** @param array<array-key, mixed> $data */
	private static function current(array $data, int $now): bool
	{
		$opened = $data['opened'] ?? null;
		$seen = $data['seen'] ?? null;

		if (!is_int($opened) || ($now - $opened) > self::MAX) {
			return false;
		}

		return is_int($seen) ? ($now - $seen) <= self::IDLE : ($now - $opened) <= self::OPEN;
	}

	private static function stringOrNull(mixed $value): ?string
	{
		return is_string($value) ? $value : null;
	}

	/** @return ?list<string> */
	private static function listOrNull(mixed $value): ?array
	{
		return is_array($value) ? array_values(array_filter($value, is_string(...))) : null;
	}
}
