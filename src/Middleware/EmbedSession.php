<?php

declare(strict_types=1);

namespace Cosray\Middleware;

use Celema\Core\Exception\HttpForbidden;
use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Factory\Factory;
use Cosray\Config;
use Cosray\Context;
use Cosray\Locales;
use Cosray\Panel\EmbedSessions;
use Cosray\Security\Policy;
use Cosray\Session;
use Cosray\User;
use Cosray\Users;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * Resumes the embedded editor's session named in the path, `{panel}/~{key}`,
 * in place of the cookie session, and gives the request its user, the
 * session, the embed's scope and the locales it names. With a missing or
 * expired session, or a user who may no longer edit embedded, a page load
 * leads to the page that tells the frame, and a script's request is told
 * with the `cosray:embed-expired` event: the open editor then tells the
 * frame and keeps what was typed.
 * A page load the editor refuses leads to the embed's own page for that,
 * where the site's error page would otherwise show in the frame.
 */
final class EmbedSession implements Middleware
{
	public const string EVENT = 'cosray:embed-expired';

	public function __construct(
		private readonly Config $config,
		private readonly Users $users,
		private readonly Policy $policy,
		private readonly Factory $factory,
		private readonly EmbedSessions $sessions,
	) {}

	#[Override]
	public function process(Request $request, Handler $handler): Response
	{
		$key = self::key($request->getUri()->getPath());
		$previous = (string) session_id();
		$session = $key === null ? null : $this->sessions->resume($key);

		try {
			$user = $session === null ? null : $this->user($session);

			if ($key === null || $session === null || $user === null) {
				if ($session?->active()) {
					$session->destroy();
				}

				return $this->expired($request);
			}

			$embed = $this->sessions->embed($session, $key);
			$locales = $request->getAttribute('locales');

			if ($embed->locales !== null && $locales instanceof Locales) {
				$request = Context::select($request, $locales, $embed->locales);
			}

			try {
				$response = $handler->handle(
					$request
						->withAttribute('session', $session)
						->withAttribute('user', $user)
						->withAttribute('embed', $embed),
				);
			} catch (HttpForbidden|HttpNotFound $refusal) {
				// What is outside the embed's scope, or a node that is gone.
				// A script deals with the status itself.
				if (self::scripted($request)) {
					throw $refusal;
				}

				$response = $this->factory
					->response(303)
					->withHeader('Location', $embed->base . '/unavailable');
			}

			// The key is in the address: no cache keeps the pages.
			return $response->withHeader('Cache-Control', 'no-store');
		} finally {
			if ($session?->active()) {
				$session->close();
			}

			// The next session this process starts must not continue the embed's.
			session_id($previous);
		}
	}

	private function user(Session $session): ?User
	{
		$id = $session->authenticatedUserId();
		$user = $id === null ? null : $this->users->byId($id);

		if ($user === null || !$session->holds($user) || !EmbedSessions::permits($this->policy, $user)) {
			return null;
		}

		return $user;
	}

	private function expired(Request $request): Response
	{
		if (self::scripted($request)) {
			return $this->factory
				->response(401)
				->withHeader('HX-Reswap', 'none')
				->withHeader('HX-Trigger', self::EVENT);
		}

		return $this->factory
			->response(303)
			->withHeader('Location', $this->config->panel->url . '/~expired');
	}

	/** Whether a script of the panel sent the request, not the browser loading a page. */
	private static function scripted(Request $request): bool
	{
		return (
			$request->hasHeader('HX-Request')
				|| $request->hasHeader('X-Requested-With')
				|| $request->hasHeader(VerifyCsrf::HEADER)
				|| str_contains($request->getHeaderLine('Accept'), 'application/json')
		);
	}

	private static function key(string $path): ?string
	{
		return preg_match('#/~(' . EmbedSessions::KEY_PATTERN . ')(?:/|$)#', $path, $match) === 1 ? $match[1] : null;
	}
}
