<?php

declare(strict_types=1);

namespace Cosray\Tests\End2End;

use Celema\Core\Plugin as CorePlugin;
use Cosray\Bootstrap;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Console\Runtime;
use Cosray\Locales;
use Cosray\Node\Writer;
use Cosray\Tests\End2EndTestCase;
use Cosray\Tests\Fixtures\Node\TestPage;
use Cosray\Tests\Fixtures\Node\TestPrivatePage;
use Cosray\Tests\Fixtures\Node\TestUnlistedPage;
use Override;
use SimpleXMLElement;

/**
 * @internal
 *
 * @coversNothing
 */
final class SitemapTest extends End2EndTestCase
{
	/** @var array<string, list<string>> */
	private array $domains = [];

	protected function setUp(): void
	{
		parent::setUp();

		$this->app = $this->createApp(['app.url' => 'https://example.org/']);
		$writer = new Runtime($this->app->container())->get(Writer::class);
		$page = static fn(string $class, string $uid, array $locales = ['en']) => $writer
			->prepare($class, [
				'title' => $class === TestPage::class ? array_fill_keys($locales, $uid) : $uid,
			])
			->uid($uid);

		$writer->create(
			$page(TestPage::class, 'listed', ['en', 'de'])->published()->path('en', '/listed')->path('de', '/gelistet'),
		);
		$writer->create(
			$page(TestPage::class, 'english')->published()->path('en', '/english')->path('de', '/englisch'),
		);
		$writer->create($page(TestPage::class, 'one-path', ['en', 'de'])->published()->path('en', '/one-path'));
		$writer->create($page(TestPage::class, 'same-path')->published()->path('en', '/same')->path('de', '/same'));
		$writer->create($page(TestPage::class, 'offline')->path('en', '/offline'));
		$writer->create($page(TestPage::class, 'hidden')->published()->hidden()->path('en', '/hidden'));
		$writer->create($page(TestPrivatePage::class, 'private')->published()->path('en', '/private'));
		$writer->create($page(TestUnlistedPage::class, 'unlisted')->published()->path('en', '/unlisted'));
	}

	public function testListsThePublicPathsOfPublishedVisibleNodes(): void
	{
		$response = $this->makeRequest('GET', '/sitemap.xml');

		$this->assertResponseOk($response);
		$this->assertStringStartsWith('application/xml', $response->getHeaderLine('Content-Type'));

		$urls = new SimpleXMLElement((string) $response->getBody())->url;
		$locations = [];

		foreach ($urls as $url) {
			$locations[] = (string) $url->loc;
			$this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DATE_W3C, (string) $url->lastmod));
		}

		$this->assertContains('https://example.org/listed', $locations);
		$this->assertContains('https://example.org/gelistet', $locations);
		$this->assertSame(1, array_count_values($locations)['https://example.org/same']);
		$this->assertSame(1, array_count_values($locations)['https://example.org/one-path']);

		$this->assertContains('https://example.org/english', $locations);

		foreach (['/offline', '/hidden', '/private', '/unlisted', '/englisch'] as $path) {
			$this->assertNotContains('https://example.org' . $path, $locations);
		}

		$this->assertNotNull(new Runtime($this->app->container())->get(Cms::class)->node->byPath('/unlisted'));
	}

	public function testALocaleWithDomainsOfItsOwnIsListedOnItsFirstDomain(): void
	{
		$this->domains = ['en' => ['example.org'], 'de' => ['example.de', 'www.example.de']];
		$this->app = $this->createApp(['app.url' => 'https://example.org']);

		$locations = [];

		foreach (new SimpleXMLElement((string) $this->makeRequest('GET', '/sitemap.xml')->getBody())->url as $url) {
			$locations[] = (string) $url->loc;
		}

		$this->assertContains('https://example.org/listed', $locations);
		$this->assertContains('https://example.de/gelistet', $locations);
		$this->assertNotContains('https://example.org/gelistet', $locations);

		// The German domain answers the English path in German, unless there is no German text.
		$this->assertContains('https://example.org/one-path', $locations);
		$this->assertContains('https://example.de/one-path', $locations);
		$this->assertNotContains('https://example.de/english', $locations);
	}

	public function testEachEntryNamesTheTranslatedAddressesAsAlternates(): void
	{
		$this->domains = ['en' => ['example.org'], 'de' => ['example.de']];
		$this->app = $this->createApp(['app.url' => 'https://example.org']);

		$alternates = [];
		$xml = new SimpleXMLElement((string) $this->makeRequest('GET', '/sitemap.xml')->getBody());

		foreach ($xml->url as $url) {
			foreach ($url->children('http://www.w3.org/1999/xhtml')->link as $link) {
				$attributes = $link->attributes();
				$alternates[(string) $url->loc][(string) $attributes['hreflang']] = (string) $attributes['href'];
			}
		}

		$expected = [
			'en' => 'https://example.org/listed',
			'de' => 'https://example.de/gelistet',
			'x-default' => 'https://example.org/listed',
		];

		$this->assertSame($expected, $alternates['https://example.org/listed']);
		$this->assertSame($expected, $alternates['https://example.de/gelistet']);
		$this->assertArrayNotHasKey('https://example.org/english', $alternates);
	}

	public function testRobotsTxtNamesTheSitemap(): void
	{
		$response = $this->makeRequest('GET', '/robots.txt');

		$this->assertResponseOk($response);
		$this->assertStringStartsWith('text/plain', $response->getHeaderLine('Content-Type'));
		$this->assertSame(
			"User-agent: *\nDisallow:\n\nSitemap: https://example.org/sitemap.xml\n",
			(string) $response->getBody(),
		);
	}

	public function testWithoutAppUrlThereIsNoSitemap(): void
	{
		$this->app = $this->createApp();

		$this->assertSame(404, $this->makeRequest('GET', '/sitemap.xml')->getStatusCode());
		$this->assertSame("User-agent: *\nDisallow:\n", (string) $this->makeRequest('GET', '/robots.txt')->getBody());
	}

	public function testASiteThatDisallowsRobotsOffersNoSitemap(): void
	{
		$this->app = $this->createApp(['app.url' => 'https://example.org', 'app.disallow_robots' => true]);

		$this->assertSame(404, $this->makeRequest('GET', '/sitemap.xml')->getStatusCode());
		$this->assertSame("User-agent: *\nDisallow: /\n", (string) $this->makeRequest('GET', '/robots.txt')->getBody());
	}

	public function testAPublicSitemapReplacesTheGeneratedOneUnlessRobotsAreDisallowed(): void
	{
		$publicDir = sys_get_temp_dir() . '/cosray-sitemap-' . bin2hex(random_bytes(4));
		mkdir($publicDir, 0o755, true);
		file_put_contents("{$publicDir}/sitemap.xml", '<urlset/>');

		try {
			$this->app = $this->createApp(['app.url' => 'https://example.org', 'path.public' => $publicDir]);
			$this->assertSame('<urlset/>', (string) $this->makeRequest('GET', '/sitemap.xml')->getBody());

			$this->app = $this->createApp([
				'app.url' => 'https://example.org',
				'app.disallow_robots' => true,
				'path.public' => $publicDir,
			]);
			$this->assertSame(404, $this->makeRequest('GET', '/sitemap.xml')->getStatusCode());
		} finally {
			unlink("{$publicDir}/sitemap.xml");
			rmdir($publicDir);
		}
	}

	#[Override]
	protected function createLocales(): CorePlugin
	{
		$locales = new Locales();
		$locales->add('en', title: 'English', pgDict: 'english', domains: $this->domains['en'] ?? null);
		$locales->add(
			'de',
			title: 'Deutsch',
			fallback: 'en',
			pgDict: 'german',
			domains: $this->domains['de'] ?? null,
		);

		return $locales;
	}

	protected function createBootstrap(Config $config): Bootstrap
	{
		$bootstrap = parent::createBootstrap($config);
		$bootstrap->node(TestPrivatePage::class);
		$bootstrap->node(TestUnlistedPage::class);

		return $bootstrap;
	}
}
