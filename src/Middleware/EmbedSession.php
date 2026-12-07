<?php

declare(strict_types=1);

namespace Cosray\Middleware;

use Celema\Core\Factory\Factory;
use Cosray\Config;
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
 * session and the embed's scope. A missing or expired session, or a user
 * who lost panel access, leads to the page that tells the frame.
 */
final class EmbedSession implements Middleware
{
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

			$response = $handler->handle(
				$request
					->withAttribute('session', $session)
					->withAttribute('user', $user)
					->withAttribute('embed', $this->sessions->embed($session, $key)),
			);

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

		if ($user === null || !$session->holds($user) || !$this->policy->permits($user, 'panel')) {
			return null;
		}

		return $user;
	}

	private function expired(Request $request): Response
	{
		$url = $this->config->panel->url . '/~expired';

		if ($request->hasHeader('HX-Request')) {
			return $this->factory->response(401)->withHeader('HX-Redirect', $url);
		}

		return $this->factory->response(303)->withHeader('Location', $url);
	}

	private static function key(string $path): ?string
	{
		return preg_match('#/~(' . EmbedSessions::KEY_PATTERN . ')(?:/|$)#', $path, $match) === 1 ? $match[1] : null;
	}
}
