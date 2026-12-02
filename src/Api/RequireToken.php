<?php

declare(strict_types=1);

namespace Cosray\Api;

use Celema\Core\Exception\HttpUnauthorized;
use Cosray\User;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/** Refuses a client without a token, unless `api.anonymous` opens the API. */
final class RequireToken implements Middleware
{
	/** @param bool $preview whether the endpoint checks a preview token itself */
	public function __construct(
		private readonly bool $preview = false,
	) {}

	#[Override]
	public function process(Request $request, Handler $handler): Response
	{
		$preview = $this->preview && isset($request->getQueryParams()['preview']);

		if (!$preview && !$request->getAttribute('user') instanceof User) {
			throw new HttpUnauthorized($request, payload: [
				'message' => 'Send a token as `Authorization: Bearer <token>`.',
			]);
		}

		return $handler->handle($request);
	}
}
