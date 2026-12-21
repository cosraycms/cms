<?php

declare(strict_types=1);

namespace Cosray\Tests;

use Celema\Container\Container;
use Celema\Core\Factory\Factory;
use Celema\Core\Factory\Nyholm;
use Celema\Core\Request;
use Celema\Quma\Delimiters;
use Celema\Verba\Translator;
use Celema\Verba\Verba;
use Cosray\Config;
use Cosray\Field\Services;
use Cosray\Locales;
use Cosray\Node\Classes;
use Cosray\Tests\Fixtures\Block\TextBlock;
use DOMDocument;
use DOMXPath;
use PDO;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Http\Message\ServerRequestInterface as PsrServerRequest;
use ValueError;

/**
 * Base test case for unit tests.
 *
 * @internal
 *
 * @coversNothing
 */
class TestCase extends BaseTestCase
{
	private ?Translator $previousTranslator = null;

	/** Rendition URLs without what only says which definition of a size made them. */
	protected static function withoutFingerprints(string $html): string
	{
		return (string) preg_replace('/~[0-9a-f]{8}(?=[~.])/', '', $html);
	}

	protected function setUp(): void
	{
		parent::setUp();

		$this->previousTranslator = Verba::translator();

		$_SERVER['HTTP_ACCEPT'] = 'text/html,application/xhtml+xml,text/plain';
		$_SERVER['HTTP_ACCEPT_ENCODING'] = 'gzip, deflate, br';
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en-US,de;q=0.7,en;q=0.3';
		$_SERVER['HTTP_HOST'] = 'www.example.com';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:108.0) Gecko/20100101 Firefox/108.0';
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$_SERVER['REQUEST_URI'] = '/';
		$_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
	}

	/**
	 * Default services whose block registry also holds the plain text
	 * fixture, for fields that allow every registered type.
	 */
	protected static function blockServices(): Services
	{
		$services = Services::withDefaults();
		$services->blocks->register(TextBlock::class);

		return $services;
	}

	protected static function root(): string
	{
		return dirname(__DIR__);
	}

	public static function databaseDsn(): string
	{
		$host = self::testDbSetting('COSRAY_DB_HOST', 'localhost');
		$database = self::testDbSetting('COSRAY_DB_NAME', 'cosray');
		$username = self::testDbSetting('COSRAY_DB_USER', 'cosray');
		$password = self::testDbSetting('COSRAY_DB_PASSWORD', 'cosray');

		return "pgsql:host={$host};dbname={$database};user={$username};password={$password}";
	}

	private static function testDbSetting(string $key, string $default): string
	{
		$value = $_SERVER[$key] ?? $_ENV[$key] ?? getenv($key);

		return is_string($value) && $value !== '' ? $value : $default;
	}

	public function throws(string $exception, ?string $message = null): void
	{
		$this->expectException($exception);

		if ($message) {
			$this->expectExceptionMessage($message);
		}
	}

	protected function tearDown(): void
	{
		// The translator is global; one a test leaves active, such as a
		// console command's, would translate for the tests after it.
		if ($this->previousTranslator !== null) {
			Verba::activate($this->previousTranslator);
		} else {
			Verba::deactivate();
		}

		unset(
			$_SERVER['CONTENT_TYPE'],
			$_SERVER['HTTPS'],
			$_SERVER['HTTP_ACCEPT'],
			$_SERVER['HTTP_ACCEPT_ENCODING'],
			$_SERVER['HTTP_ACCEPT_LANGUAGE'],
			$_SERVER['HTTP_HOST'],
			$_SERVER['HTTP_USER_AGENT'],
			$_SERVER['HTTP_X_FORWARDED_PROTO'],
			$_SERVER['QUERY_STRING'],
			$_SERVER['REQUEST_METHOD'],
			$_SERVER['REQUEST_SCHEME'],
			$_SERVER['REQUEST_URI'],
			$_SERVER['SERVER_PROTOCOL'],
			$_SERVER['argv'],
		);

		global $_GET;
		$_GET = [];
		global $_POST;
		$_POST = [];
		global $_FILES;
		$_FILES = [];
		global $_COOKIE;
		$_COOKIE = [];
	}

	public function setMethod(string $method): void
	{
		$_SERVER['REQUEST_METHOD'] = strtoupper($method);
	}

	public function setContentType(string $contentType): void
	{
		$_SERVER['HTTP_CONTENT_TYPE'] = $contentType;
	}

	public function setRequestUri(string $url): void
	{
		if (substr($url, 0, 1) === '/') {
			$_SERVER['REQUEST_URI'] = $url;
		} else {
			$_SERVER['REQUEST_URI'] = "/{$url}";
		}
	}

	public function setQueryString(string $qs): void
	{
		$_SERVER['QUERY_STRING'] = $qs;
	}

	/**
	 * Returns what $log wrote to PHP's error log. Redirects inside the test
	 * because PHPUnit points the error log at its own capture file only
	 * after setUp().
	 */
	protected function errorLog(callable $log): string
	{
		$file = (string) tempnam(sys_get_temp_dir(), 'cosray-error-log-');
		// @mago-expect lint:no-ini-set
		$previous = ini_set('error_log', $file);

		try {
			$log();

			return (string) file_get_contents($file);
		} finally {
			// @mago-expect lint:no-ini-set
			ini_set('error_log', (string) $previous);
			unlink($file);
		}
	}

	public function config(array $settings = [], bool $debug = false): Config
	{
		return new Config(self::root(), array_merge([
			'app.name' => 'cosray',
			'app.debug' => $debug,
			'log.file' => '',
		], $settings));
	}

	public function request(
		?string $method = null,
		?string $url = null,
	): Request {
		if ($method) {
			$this->setMethod($method);
		}

		if ($url) {
			$this->setRequestUri($url);
		}

		return new Request($this->psrRequest());
	}

	/** A container that holds a register for the node classes of a test, as an application's does. */
	public function container(): Container
	{
		$container = new Container();
		$container->add(Classes::class, new Classes());

		return $container;
	}

	/**
	 * Stub db() method for unit tests that need to create Context objects.
	 * This method creates a database instance but is not meant for actual database operations.
	 * For real database operations, use IntegrationTestCase instead.
	 */
	public function db(): \Celema\Quma\Database
	{
		$config = new Config(self::root());

		return new \Celema\Quma\Database(
			new \Celema\Quma\Connection(
				self::databaseDsn(),
				self::root() . '/db/sql',
			)
				->placeholders(Delimiters::comments(), $config->db->placeholders)
				->migrations(self::root() . '/db/migrations')
				->fetch(PDO::FETCH_ASSOC),
		);
	}

	public function set(string $method, array $values): void
	{
		global $_GET;
		global $_POST;
		global $_COOKIE;

		foreach ($values as $key => $value) {
			if (strtoupper($method) === 'GET') {
				$_GET[$key] = $value;

				continue;
			}

			if (strtoupper($method) === 'POST') {
				$_POST[$key] = $value;

				continue;
			}

			if (strtoupper($method) === 'COOKIE') {
				$_COOKIE[$key] = $value;
			} else {
				throw new ValueError("Invalid method '{$method}'");
			}
		}
	}

	public function psrRequest(string $localeId = 'en'): PsrServerRequest
	{
		$request = $this->factory()->serverRequest();
		$locales = new Locales();
		$locales->add(
			'en',
			title: 'English',
			domains: ['www.example.com'],
		);
		$locales->add(
			'de',
			title: 'Deutsch',
			domains: ['www.example.de'],
			fallback: 'en',
		);
		$locales->add(
			'it',
			domains: ['www.example.it'],
			title: 'Italiano',
			fallback: 'en',
		);

		return $request
			->withAttribute('locales', $locales)
			->withAttribute('locale', $locales->get($localeId));
	}

	public function factory(): Factory
	{
		return new Nyholm();
	}

	public function fullTrim(string $text): string
	{
		return trim(
			preg_replace(
				'/> </',
				'><',
				preg_replace(
					'/\s+/',
					' ',
					preg_replace('/\n/', '', $text),
				),
			),
		);
	}

	protected function assertHtmlNodeExists(string $expression, string $html): void
	{
		$this->assertGreaterThan(
			0,
			$this->htmlNodeCount($expression, $html),
			"No HTML node matches XPath: {$expression}",
		);
	}

	protected function assertHtmlNodeMissing(string $expression, string $html): void
	{
		$this->assertHtmlNodeCount(0, $expression, $html);
	}

	protected function assertHtmlNodeCount(int $expected, string $expression, string $html): void
	{
		$this->assertSame(
			$expected,
			$this->htmlNodeCount($expression, $html),
			"Unexpected number of HTML nodes matching XPath: {$expression}",
		);
	}

	private function htmlNodeCount(string $expression, string $html): int
	{
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors(true);

		try {
			$loaded = $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}

		if (!$loaded) {
			$this->fail('Could not parse HTML response.');
		}

		$nodes = new DOMXPath($document)->query($expression);

		if ($nodes === false) {
			$this->fail("Invalid XPath expression: {$expression}");
		}

		return $nodes->length;
	}
}
