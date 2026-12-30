<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use Cosray\Exception\UnderMaintenance;
use Cosray\Maintenance;
use Cosray\Maintenance\Notice;
use Cosray\Middleware\MaintenanceMode;
use Cosray\Tests\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * @internal
 *
 * @coversNothing
 */
final class MaintenanceModeMiddlewareTest extends TestCase
{
	private string $file;
	private mixed $notice = null;

	protected function setUp(): void
	{
		parent::setUp();

		$this->file = sys_get_temp_dir() . '/cosray-maintenance-' . bin2hex(random_bytes(6)) . '.json';
	}

	protected function tearDown(): void
	{
		if (is_file($this->file)) {
			unlink($this->file);
		}

		parent::tearDown();
	}

	public function testEverythingPassesWhileTheModeIsOff(): void
	{
		$this->assertSame(200, $this->process('POST', '/contact')->getStatusCode());
	}

	public function testWritesAreRefusedAndReadsServed(): void
	{
		$this->maintenance()->on(retry: 90, message: 'Moving servers');

		$this->assertSame(200, $this->process('GET', '/')->getStatusCode());
		$this->assertSame(200, $this->process('HEAD', '/')->getStatusCode());

		foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
			$refused = $this->refusal($method, '/contact');
			$this->assertSame(503, $refused->statusCode());
			$this->assertSame(90, $refused->retry());
			$this->assertSame('Moving servers', $refused->payload()['message'] ?? null);
			$this->assertFalse($refused->payload()['full'] ?? null);
		}
	}

	public function testTheFullModeRefusesReadsToo(): void
	{
		$this->maintenance()->on(full: true);

		$this->assertSame(60, $this->refusal('GET', '/')->retry());
	}

	public function testTheApiAnswersWithProblemDetails(): void
	{
		$this->maintenance()->on(retry: 45, message: 'Back soon');

		$response = $this->process('POST', '/api/nodes', ['api.path' => '/api']);

		$this->assertSame(503, $response->getStatusCode());
		$this->assertSame('45', $response->getHeaderLine('Retry-After'));
		$this->assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
		$this->assertSame(
			['type' => 'about:blank', 'title' => 'Service Unavailable', 'status' => 503, 'detail' => 'Back soon'],
			json_decode((string) $response->getBody(), true),
		);
		$this->assertSame(200, $this->process('GET', '/api/nodes', ['api.path' => '/api'])->getStatusCode());
	}

	public function testTheBypassLinkSetsTheCookieThatLetsABrowserPass(): void
	{
		$secret = $this->maintenance()->on(full: true);

		$response = $this->process('GET', '/panel/maintenance?bypass=' . $secret);

		$this->assertSame(303, $response->getStatusCode());
		$this->assertSame('/panel', $response->getHeaderLine('Location'));
		$this->assertStringStartsWith(
			MaintenanceMode::COOKIE . '=' . $secret . ';',
			$response->getHeaderLine('Set-Cookie'),
		);
		$this->assertStringContainsString('HttpOnly', $response->getHeaderLine('Set-Cookie'));

		$passed = $this->process('POST', '/panel/node/abc', cookies: [MaintenanceMode::COOKIE => $secret]);
		$this->assertSame(200, $passed->getStatusCode());
	}

	public function testThePanelsScriptsGetARefusalWithoutAPage(): void
	{
		$this->maintenance()->on(retry: 90, message: 'Back soon');

		$htmx = $this->process('POST', '/panel/node/abc', headers: ['HX-Request' => 'true']);
		$this->assertSame(503, $htmx->getStatusCode());
		$this->assertSame('90', $htmx->getHeaderLine('Retry-After'));
		$this->assertSame('none', $htmx->getHeaderLine('HX-Reswap'));
		$this->assertSame(MaintenanceMode::EVENT, $htmx->getHeaderLine('HX-Trigger'));
		$this->assertSame('', (string) $htmx->getBody());

		$json = $this->process('POST', '/panel/node/abc/autosave', headers: [
			'X-CSRF-Token' => 'token',
			'Accept' => 'application/json',
		]);
		$this->assertSame(503, $json->getStatusCode());
		$this->assertSame(MaintenanceMode::EVENT, $json->getHeaderLine('HX-Trigger'));
		$this->assertSame(
			['ok' => false, 'message' => 'Back soon', 'retry' => 90],
			json_decode((string) $json->getBody(), true),
		);
	}

	public function testTheFullModeRefusesThePagesAnOpenPanelLoads(): void
	{
		$this->maintenance()->on(full: true, retry: 90);

		$page = $this->process('GET', '/panel/media', headers: ['HX-Request' => 'true']);
		$this->assertSame(503, $page->getStatusCode());
		$this->assertSame('90', $page->getHeaderLine('Retry-After'));
		$this->assertSame('none', $page->getHeaderLine('HX-Reswap'));
		$this->assertSame('false', $page->getHeaderLine('HX-Push-Url'));
		$this->assertSame(
			[MaintenanceMode::EVENT => ['reads' => true]],
			json_decode($page->getHeaderLine('HX-Trigger'), true),
		);
		$this->assertSame('', (string) $page->getBody());

		$back = $this->process('GET', '/panel/media', headers: ['HX-History-Restore-Request' => 'true']);
		$this->assertSame(503, $back->getStatusCode());
		$this->assertSame('true', $back->getHeaderLine('HX-Refresh'));
		$this->assertFalse($back->hasHeader('HX-Trigger'));
	}

	public function testOtherRequestsKeepTheMaintenancePage(): void
	{
		$secret = $this->maintenance()->on(full: true);
		$scripted = ['HX-Request' => 'true'];

		$this->assertSame(503, $this->refusal('POST', '/panel/login')->statusCode());
		$this->assertSame(503, $this->refusal('POST', '/contact', headers: $scripted)->statusCode());
		$this->assertSame(503, $this->refusal('GET', '/panel')->statusCode());
		$this->assertSame(
			200,
			$this->process(
				'POST',
				'/panel/node/abc',
				cookies: [MaintenanceMode::COOKIE => $secret],
				headers: $scripted,
			)->getStatusCode(),
		);
	}

	public function testServedRequestsCarryTheNotice(): void
	{
		$this->process('GET', '/panel');
		$this->assertNull($this->notice);

		$secret = $this->maintenance()->on(message: 'Back soon');

		$this->process('GET', '/panel');
		$this->assertEquals(new Notice('Back soon', passes: false), $this->notice);

		$this->process('GET', '/panel', cookies: [MaintenanceMode::COOKIE => $secret]);
		$this->assertEquals(new Notice('Back soon', passes: true), $this->notice);
	}

	public function testAWrongSecretDoesNotPass(): void
	{
		$this->maintenance()->on(full: true);

		$this->assertSame(503, $this->refusal('GET', '/panel/maintenance?bypass=wrong')->statusCode());
		$this->assertSame(503, $this->refusal('GET', '/', cookies: [MaintenanceMode::COOKIE => 'wrong'])->statusCode());
	}

	public function testAllowedPathsAreServedInFullMode(): void
	{
		$this->maintenance()->on(full: true);
		$settings = ['maintenance.allow' => ['/health']];

		$this->assertSame(200, $this->process('GET', '/health', $settings)->getStatusCode());
		$this->assertSame(200, $this->process('POST', '/health/ping', $settings)->getStatusCode());
		$this->assertSame(503, $this->refusal('GET', '/healthy', $settings)->statusCode());
	}

	public function testPathsAreMatchedBelowTheUrlPrefix(): void
	{
		$secret = $this->maintenance()->on();
		$settings = ['app.url_prefix' => '/cms', 'api.path' => '/api'];

		$this->assertSame(503, $this->process('POST', '/cms/api/nodes', $settings)->getStatusCode());

		$bypass = $this->process('GET', '/cms/panel/maintenance?bypass=' . $secret, $settings);
		$this->assertSame(303, $bypass->getStatusCode());
		$this->assertSame('/cms/panel', $bypass->getHeaderLine('Location'));
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param array<string, string> $cookies
	 * @param array<string, string> $headers
	 */
	private function process(
		string $method,
		string $uri,
		array $settings = [],
		array $cookies = [],
		array $headers = [],
	): ResponseInterface {
		$config = $this->config(['maintenance.file' => $this->file, ...$settings]);
		$request = $this
			->factory()
			->serverRequestFactory()
			->createServerRequest($method, $uri)
			->withCookieParams($cookies);

		foreach ($headers as $name => $value) {
			$request = $request->withHeader($name, $value);
		}

		parse_str($request->getUri()->getQuery(), $query);
		$middleware = new MaintenanceMode($config, Maintenance::of($config), $this->factory());

		return $middleware->process($request->withQueryParams($query), $this->handler());
	}

	/**
	 * @param array<string, mixed> $settings
	 * @param array<string, string> $cookies
	 * @param array<string, string> $headers
	 */
	private function refusal(
		string $method,
		string $uri,
		array $settings = [],
		array $cookies = [],
		array $headers = [],
	): UnderMaintenance {
		try {
			$this->process($method, $uri, $settings, $cookies, $headers);
		} catch (UnderMaintenance $e) {
			return $e;
		}

		$this->fail("{$method} {$uri} was not refused.");
	}

	private function maintenance(): Maintenance
	{
		return new Maintenance($this->file);
	}

	private function handler(): RequestHandlerInterface
	{
		$factory = $this->factory();

		$serve = function (ServerRequestInterface $request): void {
			$this->notice = $request->getAttribute('maintenance');
		};

		return new class($factory, $serve) implements RequestHandlerInterface {
			public function __construct(
				private readonly \Celema\Core\Factory\Factory $factory,
				private readonly \Closure $serve,
			) {}

			public function handle(ServerRequestInterface $request): ResponseInterface
			{
				($this->serve)($request);

				return $this->factory->response(200);
			}
		};
	}
}
