<?php

declare(strict_types=1);

namespace Cosray\Tests\Unit;

use ArrayObject;
use Celema\Container\Container;
use Celema\Core\App;
use Celema\Quma\Connection;
use Celema\Router\Router;
use Cosray\Bootstrap;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Index as FieldIndex;
use Cosray\Field\Schema\Registry as FieldSchemas;
use Cosray\Icons\Provider as IconProvider;
use Cosray\Locales;
use Cosray\Navigation;
use Cosray\Node\Classes;
use Cosray\Panel\Dashboard;
use Cosray\Plugin\Plugin;
use Cosray\Plugin\Registrar;
use Cosray\Tests\Fixtures\Collection\TestArticlesCollection;
use Cosray\Tests\Fixtures\Field\TestMoney;
use Cosray\Tests\Fixtures\Node\PlainPage;
use Cosray\Tests\Fixtures\Plugin\TestBadge;
use Cosray\Tests\Fixtures\Plugin\TestBadgeHandler;
use Cosray\Tests\Fixtures\Plugin\TestDashboardCard;
use Cosray\Tests\Fixtures\Plugin\TestParameterizedPlugin;
use Cosray\Tests\Fixtures\Plugin\TestPlugin;
use Cosray\Tests\TestCase;
use stdClass;

/**
 * @internal
 *
 * @coversNothing
 */
final class PluginRegistrationTest extends TestCase
{
	public function testExplicitPluginRegistration(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		});
		$container = $app->container();

		$index = $container->get(FieldIndex::class);
		$this->assertSame(TestMoney::class, $index->resolve('money'));

		$schemas = $container->get(FieldSchemas::class);
		$this->assertInstanceOf(TestBadgeHandler::class, $schemas->getHandler(new TestBadge('new')));

		$node = $container->instance(Classes::class)->get('plain-page');
		$this->assertSame(PlainPage::class, $node);

		$this->assertInstanceOf(stdClass::class, $container->get('test-plugin.service'));

		$this->assertSame('/test-plugin', $app->router()->url('test-plugin.route'));

		$assets = $container->get(\Cosray\Plugin\Assets::class);
		$this->assertNotNull($assets->dir('test-plugin'));
		$this->assertFileExists($assets->dir('test-plugin') . '/controls.js');
		$this->assertNull($assets->dir('unknown'));

		$blocks = $container->get(\Cosray\Block\Registry::class);
		$this->assertTrue($blocks->has(\Cosray\Tests\Fixtures\Plugin\TestNotice::class));

		$controls = $container->get(\Cosray\Field\Control\Registry::class);
		$this->assertTrue($controls->has('test-money-picker'));
		// Plugin-relative module paths are prefixed with the plugin id.
		$this->assertSame(
			['tag' => 'test-money-picker', 'module' => 'test-plugin/controls.js'],
			$controls->get('test-money-picker'),
		);

		$dashboard = $container->get(Dashboard::class);
		$this->assertContains(TestDashboardCard::class, $dashboard->cards());
	}

	public function testPluginRegistersCollection(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(new TestPlugin());
		});

		$navigation = $app->container()->get(Navigation::class);
		$this->assertSame(TestArticlesCollection::class, $navigation->ref('test-articles')->class);
	}

	public function testPluginMigrationAndSqlDirs(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		});

		$config = $app->container()->get(Connection::class)->config;
		$this->assertSame(
			[self::root() . '/tests/Fixtures/Plugin/db/migrations'],
			$config->migrations['test-plugin'],
		);
		$this->assertSame(['cms', 'test-plugin', 'default'], $config->migrationOrder);

		$sql = $config->sql;
		$sqlDirs = [];
		array_walk_recursive($sql, static function ($dir) use (&$sqlDirs): void {
			$sqlDirs[] = $dir;
		});
		$this->assertTrue(
			array_any($sqlDirs, static fn($dir) => str_contains((string) $dir, 'Fixtures/Plugin/db/sql')),
		);
	}

	public function testPluginCatalogsComeAfterTheAppsAndBeforeCosrays(): void
	{
		$locales = new Locales();
		$locales->catalog('site', self::root() . '/tests/Fixtures/lang');
		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		}, locales: $locales);

		$this->assertSame(['site', 'test-plugin', 'cosray', 'panel'], array_keys($locales->catalogs()));
		$this->assertSame(['panel', 'test-plugin'], $locales->scriptDomains());
	}

	public function testPluginIconsResolveUnderThePluginId(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		});
		$icons = $app->container()->get(IconProvider::class);

		$this->assertStringContainsString('M1 1h14v14H1z', $icons->icon('test-plugin:crate', ['class' => 'x']));
		$this->assertStringContainsString('class="x"', $icons->icon('test-plugin:crate', ['class' => 'x']));
	}

	public function testConfigPluginRegistration(): void
	{
		$app = $this->loadBootstrap(settings: ['plugins' => [TestPlugin::class]]);

		$index = $app->container()->get(FieldIndex::class);
		$this->assertSame(TestMoney::class, $index->resolve('money'));
	}

	public function testDuplicatePluginIdThrows(): void
	{
		$this->throws(RuntimeException::class, 'Duplicate plugin id');

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
			$bootstrap->plugin(new TestPlugin());
		});
	}

	public function testInvalidPluginClassThrows(): void
	{
		$this->throws(RuntimeException::class, 'must implement');

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(stdClass::class);
		});
	}

	public function testOptionReadsTheNamespacedConfigKey(): void
	{
		$seen = new ArrayObject();

		$this->loadBootstrap(
			static function (Bootstrap $bootstrap) use ($seen): void {
				$bootstrap->plugin(new class($seen) implements Plugin {
					public function __construct(
						private readonly ArrayObject $seen,
					) {}

					public function id(): string
					{
						return 'acme-shop';
					}

					public function register(Registrar $cms): void
					{
						$this->seen['configured'] = $cms->option('currency', 'EUR');
						$this->seen['defaulted'] = $cms->option('locale', 'de');
						$this->seen['absent'] = $cms->option('absent');
					}
				});
			},
			['acme-shop.currency' => 'USD'],
		);

		$this->assertSame('USD', $seen['configured']);
		$this->assertSame('de', $seen['defaulted']);
		$this->assertNull($seen['absent']);
	}

	public function testAPluginIdStartsWithALetter(): void
	{
		$this->throws(RuntimeException::class, "Invalid plugin id '3d-viewer'");

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(new class implements Plugin {
				public function id(): string
				{
					return '3d-viewer';
				}

				public function register(Registrar $cms): void {}
			});
		});
	}

	public function testDashlessPluginIdThrows(): void
	{
		$this->throws(RuntimeException::class, "Invalid plugin id 'shop'");

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(new class implements Plugin {
				public function id(): string
				{
					return 'shop';
				}

				public function register(Registrar $cms): void {}
			});
		});
	}

	public function testMalformedPluginIdThrows(): void
	{
		$this->throws(RuntimeException::class, "Invalid plugin id 'Acme-Shop'");

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(new class implements Plugin {
				public function id(): string
				{
					return 'Acme-Shop';
				}

				public function register(Registrar $cms): void {}
			});
		});
	}

	public function testConstructorParametersFailWithGuidance(): void
	{
		$this->throws(RuntimeException::class, 'must be constructible without arguments');

		$this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestParameterizedPlugin::class);
		});
	}

	public function testParameterizedPluginLoadsAsPrebuiltInstance(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(new TestParameterizedPlugin('CHF'));
		});

		$service = $app->container()->get('test-parameterized.currency');
		$this->assertSame('CHF', $service->currency);
	}

	public function testNodesJoinTheRegisterAContainerAlreadyHolds(): void
	{
		$container = $this->container();
		$container->instance(Classes::class)->add('alias-page', PlainPage::class);

		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		}, container: $container);
		$classes = $app->container()->instance(Classes::class);

		$this->assertSame(PlainPage::class, $classes->get('alias-page'));
		$this->assertSame(PlainPage::class, $classes->get('plain-page'));
	}

	public function testNodesAreRegisteredInAContainerWithoutARegister(): void
	{
		$app = $this->loadBootstrap(static function (Bootstrap $bootstrap): void {
			$bootstrap->plugin(TestPlugin::class);
		}, container: new Container());

		$this->assertSame(PlainPage::class, $app->container()->instance(Classes::class)->get('plain-page'));
	}

	private function loadBootstrap(
		?callable $configure = null,
		array $settings = [],
		?Locales $locales = null,
		?Container $container = null,
	): App {
		$config = $this->config(array_merge([
			'db.dsn' => 'pgsql:dbname=cosray',
			'path.root' => self::root() . '/tests/Fixtures/Boiler',
			'path.views' => '/templates',
		], $settings));
		$bootstrap = new Bootstrap($config);

		if ($configure) {
			$configure($bootstrap);
		}

		$app = new App($this->factory(), new Router(), $container ?? $this->container());

		if ($locales !== null) {
			$app->load($locales);
		}

		$app->load($bootstrap);

		return $app;
	}
}
