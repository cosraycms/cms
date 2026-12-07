<?php

declare(strict_types=1);

namespace Cosray\Api;

use Celema\Core\Exception\HttpBadRequest;
use Cosray\Context;
use Cosray\Locales;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;

/**
 * The page negotiation falls back to the default locale; an API client
 * asked for a specific one. With `locales` it names the ones the request
 * reads and writes, in the order values fall back along.
 */
final class CheckLocale implements Middleware
{
	#[Override]
	public function process(Request $request, Handler $handler): Response
	{
		$query = $request->getQueryParams();
		$locale = $query['locale'] ?? null;
		$selected = $query['locales'] ?? null;
		$locales = $request->getAttribute('locales');

		if (!$locales instanceof Locales) {
			return $handler->handle($request);
		}

		if ($locale !== null && (!is_string($locale) || !$locales->exists($locale))) {
			throw new HttpBadRequest($request, payload: ['message' => 'Unknown locale.']);
		}

		if ($selected === null) {
			return $handler->handle($request);
		}

		if ($locale !== null) {
			throw new HttpBadRequest($request, payload: ['message' => 'Send `locale` or `locales`, not both.']);
		}

		$ids = is_string($selected) ? array_map(trim(...), explode(',', $selected)) : [];
		$unknown = array_filter($ids, static fn(string $id): bool => !$locales->exists($id));

		if ($ids === [] || $unknown !== [] || count($ids) !== count(array_unique($ids))) {
			throw new HttpBadRequest($request, payload: [
				'message' => '`locales` is a list of locales separated by commas, each named once.',
			]);
		}

		return $handler->handle(Context::select($request, $locales, $ids));
	}
}
