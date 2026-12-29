<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Cosray\Maintenance;
use Cosray\Middleware\MaintenanceMode;
use Cosray\Tests\End2EndTestCase;

/**
 * @internal
 *
 * @coversNothing
 */
final class MaintenanceModeTest extends End2EndTestCase
{
	private string $file;
	private Maintenance $maintenance;

	protected function setUp(): void
	{
		parent::setUp();

		$this->file = sys_get_temp_dir() . '/cosray-maintenance-' . bin2hex(random_bytes(6)) . '.json';
		$this->maintenance = new Maintenance($this->file);
		$this->app = $this->createApp(['api.path' => '/api', 'maintenance.file' => $this->file]);
		$this->loadFixtures('basic-types');
	}

	protected function tearDown(): void
	{
		$this->maintenance->off();

		parent::tearDown();
	}

	public function testEveryRouteRefusesWritesWhileReadsGoOn(): void
	{
		$this->maintenance->on(retry: 120);

		$page = $this->makeRequest('POST', '/');
		$this->assertSame(503, $page->getStatusCode());
		$this->assertSame('120', $page->getHeaderLine('Retry-After'));
		$this->assertStringContainsString("We'll be right back", (string) $page->getBody());

		$api = $this->makeRequest('POST', '/api/nodes', ['authToken' => 'any']);
		$this->assertSame(503, $api->getStatusCode());
		$this->assertSame('application/problem+json', $api->getHeaderLine('Content-Type'));

		$this->assertNotSame(503, $this->makeRequest('GET', '/panel/login')->getStatusCode());
		$this->assertSame(503, $this->makeRequest('POST', '/panel/login')->getStatusCode());
	}

	public function testThePanelSaysThatTheModeIsOnAndWhoCanSave(): void
	{
		$this->authenticateAs();
		$this->assertTrue($this->hides($this->notice('/panel')));

		$secret = $this->maintenance->on(message: 'Back at <10> pm');

		$notice = $this->notice('/panel');
		$this->assertFalse($this->hides($notice));
		$this->assertStringContainsString('Changes cannot be saved', $notice);
		$this->assertStringContainsString('Back at &lt;10&gt; pm', $notice);

		$passing = $this->notice('/panel', ['cookies' => [MaintenanceMode::COOKIE => $secret]]);
		$this->assertStringContainsString('data-passes', $passing);
		$this->assertStringContainsString('This browser can still save', $passing);
	}

	public function testNavigatingInsideThePanelBringsTheNoticeUpToDate(): void
	{
		$this->authenticateAs();

		foreach (['main#main', 'div#frame'] as $target) {
			$options = ['headers' => ['HX-Request' => 'true', 'HX-Target' => $target]];

			$this->maintenance->on();
			$notice = $this->notice('/panel', $options);
			$this->assertStringContainsString('hx-swap-oob', $notice);
			$this->assertFalse($this->hides($notice));

			$this->maintenance->off();
			$this->assertTrue($this->hides($this->notice('/panel', $options)));
		}
	}

	public function testTheFullModeRefusesReadsAndOffServesEverythingAgain(): void
	{
		$this->maintenance->on(full: true);
		$this->assertSame(503, $this->makeRequest('GET', '/panel/login')->getStatusCode());

		$this->maintenance->off();
		$this->assertNotSame(503, $this->makeRequest('GET', '/panel/login')->getStatusCode());
		$this->assertNotSame(503, $this->makeRequest('POST', '/')->getStatusCode());
	}

	/**
	 * The one maintenance notice of a panel page.
	 *
	 * @param array<string, mixed> $options
	 */
	private function notice(string $uri, array $options = []): string
	{
		$response = $this->makeRequest('GET', $uri, $options);
		$this->assertSame(200, $response->getStatusCode());
		$found = preg_match_all('~<div\s+id="cms-maintenance".*?</div>~s', (string) $response->getBody(), $matches);
		$this->assertSame(1, $found);

		return $matches[0][0];
	}

	private function hides(string $notice): bool
	{
		return preg_match('~^<div[^>]*\shidden[\s>]~', $notice) === 1;
	}
}
