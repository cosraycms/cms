<?php

declare(strict_types=1);

namespace Cosray\Middleware;

use Celema\Core\Factory\Factory;
use Cosray\Api\Responses;
use Cosray\Config;
use Cosray\Exception\UnderMaintenance;
use Cosray\Maintenance;
use Cosray\Maintenance\Notice;
use Cosray\Maintenance\State;
use Override;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\MiddlewareInterface as Middleware;
use Psr\Http\Server\RequestHandlerInterface as Handler;
use SensitiveParameter;

/**
 * Refuses writes, or with `--full` every request, while maintenance mode is
 * on: with problem details below the API, otherwise through the site's error
 * page, and without a page to the panel's scripts, which keep what they
 * show. A browser that opened the bypass link `maintenance:on` printed
 * passes, as do the paths in `maintenance.allow`.
 */
final class MaintenanceMode implements Middleware
{
	public const string COOKIE = 'cosray_maintenance';
	/** The event a refusal raises in the panel. */
	public const string EVENT = 'cosray:maintenance';
	/** What htmx sends alone, without HX-Request, for a page of the browser's history. */
	private const string RESTORE = 'HX-History-Restore-Request';
	private const array SAFE = ['GET', 'HEAD', 'OPTIONS'];

	public function __construct(
		private readonly Config $config,
		private readonly Maintenance $maintenance,
		private readonly Factory $factory,
	) {}

	#[Override]
	public function process(Request $request, Handler $handler): Response
	{
		$state = $this->maintenance->state();

		if ($state === null) {
			return $handler->handle($request);
		}

		$path = $this->path($request);

		if ($path === Maintenance::bypassPath($this->config)) {
			$secret = $request->getQueryParams()['bypass'] ?? '';

			if (is_string($secret) && $state->admits($secret)) {
				return $this->admit($secret);
			}
		}

		$cookie = $request->getCookieParams()[self::COOKIE] ?? '';

		if (is_string($cookie) && $state->admits($cookie)) {
			return $handler->handle($this->announce($request, $state, passes: true));
		}

		foreach ($this->config->maintenance->allow as $allowed) {
			if (self::below($path, $allowed)) {
				return $handler->handle($request);
			}
		}

		$reads = in_array(strtoupper($request->getMethod()), self::SAFE, true);

		if (!$state->full && $reads) {
			return $handler->handle($this->announce($request, $state, passes: false));
		}

		if ($this->scripted($request, $path)) {
			return $this->refuseScript($request, $state, $reads);
		}

		return $this->refuse($request, $path, $state);
	}

	private function announce(Request $request, State $state, bool $passes): Request
	{
		return $request->withAttribute('maintenance', new Notice($state->message, $passes));
	}

	/** Whether one of the panel's scripts sent the request; a plain form gets the page. */
	private function scripted(Request $request, string $path): bool
	{
		return (
			self::below($path, $this->config->panel->path)
				&& (
					$request->hasHeader('HX-Request')
					|| $request->hasHeader(self::RESTORE)
					|| $request->hasHeader(VerifyCsrf::HEADER)
				)
		);
	}

	/**
	 * Swaps nothing and leaves the address, so what was typed stays;
	 * maintenance.js tells the user. Going back in the history has changed
	 * the address already: the browser loads that page itself, and gets the
	 * maintenance page, which reloads until the mode ends.
	 */
	private function refuseScript(Request $request, State $state, bool $reads): Response
	{
		$response = $this->factory
			->response(503)
			->withHeader('Retry-After', (string) $state->retry);

		if ($request->hasHeader(self::RESTORE)) {
			return $response->withHeader('HX-Refresh', 'true');
		}

		$response = $response
			->withHeader('HX-Reswap', 'none')
			->withHeader('HX-Push-Url', 'false')
			->withHeader(
				'HX-Trigger',
				$reads
					? json_encode([self::EVENT => ['reads' => true]], JSON_THROW_ON_ERROR)
					: self::EVENT,
			);

		if (!str_contains($request->getHeaderLine('Accept'), 'application/json')) {
			return $response;
		}

		return $response
			->withHeader('Content-Type', 'application/json')
			->withBody($this->factory->stream(json_encode(
				['ok' => false, 'message' => $state->message, 'retry' => $state->retry],
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
			)));
	}

	private function refuse(Request $request, string $path, State $state): Response
	{
		$api = $this->config->api->path;

		if ($api !== null && self::below($path, $api)) {
			return new Responses($this->factory)->problem(
				503,
				$state->message,
				headers: ['Retry-After' => (string) $state->retry],
			);
		}

		throw new UnderMaintenance($request, [
			'message' => $state->message,
			'retry' => $state->retry,
			'since' => $state->since,
			'full' => $state->full,
		]);
	}

	private function admit(#[SensitiveParameter] string $secret): Response
	{
		$options = $this->config->session->options;
		$cookie = implode('; ', array_filter([
			self::COOKIE . '=' . $secret,
			'Path=' . (string) ($options['cookie_path'] ?? '/'),
			'SameSite=Lax',
			'HttpOnly',
			$options['cookie_secure'] ?? true ? 'Secure' : '',
		]));

		return $this->factory
			->response(303)
			->withHeader('Location', $this->config->panel->url)
			->withHeader('Set-Cookie', $cookie);
	}

	private function path(Request $request): string
	{
		$path = $request->getUri()->getPath();
		$prefix = rtrim($this->config->app->urlPrefix, '/');

		if ($prefix !== '' && ($path === $prefix || str_starts_with($path, $prefix . '/'))) {
			$path = substr($path, strlen($prefix));
		}

		return $path === '' ? '/' : $path;
	}

	private static function below(string $path, string $base): bool
	{
		$base = rtrim($base, '/');

		return $path === $base || str_starts_with($path, $base . '/');
	}
}
