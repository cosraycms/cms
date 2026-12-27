<?php

declare(strict_types=1);

use Celema\Container\Container;
use Celema\Core\Exception\HttpBadRequest;
use Celema\Core\Factory\Nyholm;
use Celema\Core\Request;
use Celema\Quma\Connection;
use Celema\Quma\Database;
use Celema\Quma\Delimiters;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Context;
use Cosray\Field\Services;
use Cosray\Locales;
use Cosray\Node\Classes;
use Cosray\Node\Factory;
use Cosray\Node\Store;
use Cosray\Node\Wrapper;
use Cosray\Tests\Fixtures\Node\TestDraftPage;

// Usage: move-node.php <session name> <uid> <uid of the new parent>
[, $name, $uid, $parent] = $argv;
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$config = new Config($root);
$db = new Database(new Connection(getenv('COSRAY_MOVE_DSN'), $root . '/db/sql')->placeholders(
	Delimiters::comments(),
	$config->db->placeholders,
));
$db->execute("SELECT set_config('application_name', :name, false)", ['name' => $name])->run();

$locales = new Locales();
$locales->add('en', title: 'English');
$classes = new Classes();
$classes->add('test-draft-page', TestDraftPage::class);
$container = new Container();
$container->add(Classes::class, $classes);
$http = new Nyholm();
$request = $http
	->serverRequest()
	->withAttribute('locales', $locales)
	->withAttribute('locale', $locales->get('en'));
$context = new Context($db, new Request($request), $config, $container, $http);
$services = Services::withDefaults();
$cms = new Cms($context, $services);
$node = Wrapper::unwrap($cms->node->byUid($uid, published: null));

try {
	Store::of($context, $cms, $services->types)->save(
		$node,
		['uid' => $uid, 'parent' => $parent, 'published' => true, 'hidden' => false, 'locked' => false]
			+ ['content' => Factory::dataFor($node)['content']],
		$locales,
		Actor::system(),
	);
	echo 'moved';
} catch (HttpBadRequest $e) {
	echo json_encode($e->payload()['errors'][0]);
}
