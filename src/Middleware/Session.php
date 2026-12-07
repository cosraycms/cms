<?php

declare(strict_types=1);

namespace Cosray\Middleware;

use Cosray\Config;
use Cosray\Panel\EmbedSessions;
use Cosray\Users;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

class Session implements Middleware
{
	public function __construct(
		protected Config $config,
		protected Users $users,
	) {}

	#[Override]
	public function process(Request $request, Handler $handler): Response
	{
		$config = $this->config->session;
		$session = new \Cosray\Session(
			$config->options,
			$this->config->app->name,
			$config->handler,
			$request->getCookieParams(),
		);

		$session->start();
		$expires = $config->options['gc_maxlifetime'];
		$lastActivity = $session->lastActivity();

		// An embedded editor's session answers to the key in its path alone.
		// As a cookie session it would be a panel session without the embed's
		// scope and limits, so a cookie that names one ends it.
		if (EmbedSessions::owns($session) || $lastActivity && (time() - $lastActivity) > $expires) {
			$session->destroy();
			$session->start();
			// Without strict mode, start() resumes the id whose cookie destroy() deletes.
			$session->regenerate();
		}

		$session->signalActivity();
		$userId = $session->authenticatedUserId();

		if ($userId) {
			$user = $this->users->byId($userId);

			if ($user !== null && $session->holds($user)) {
				$request = $request->withAttribute('user', $user);
			}
		}

		$request = $request->withAttribute('session', $session);

		try {
			return $handler->handle($request);
		} finally {
			// Writes the session and releases its lock before the response
			// goes out. The next request a worker handles must not find this
			// one's session still open. A logout may have destroyed it.
			if ($session->active()) {
				$session->close();
			}
		}
	}
}
