<?php

declare(strict_types=1);

use Cosray\App;
use Cosray\Locales;
use Cosray\Tests\Browser\Collection\Articles;
use Cosray\Tests\Browser\Node\Article;
use Cosray\Tests\Browser\Node\MediaPage;
use Cosray\Tests\Browser\Node\Notice;
use Cosray\Tests\Browser\Node\Venue;
use Cosray\Tests\Browser\Plugin\Notes;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$setting = static fn(string $key, string $default): string => getenv($key) ?: $default;
$root = __DIR__;
$app = App::create($root, [
	'db.dsn' => sprintf(
		'pgsql:host=%s;dbname=%s;user=%s;password=%s',
		$setting('COSRAY_DB_HOST', 'localhost'),
		$setting('COSRAY_BROWSER_DB', 'cosray_browser'),
		$setting('COSRAY_DB_USER', 'cosray'),
		$setting('COSRAY_DB_PASSWORD', 'cosray'),
	),
	'app.secret' => 'browser-tests',
	'path.public' => "{$root}/.run/public",
	'log.file' => "{$root}/.run/var/log/app.log",
	'maintenance.file' => "{$root}/.run/maintenance.json",
	'path.views' => '/views',
	'media.sizes' => ['wide' => ['width' => 600]],
	'api.path' => '/api',
	// A host page on another site, which the embed spec fakes in the browser.
	'panel.embed' => ['http://localhost:2141'],
]);
$locales = new Locales();
$locales->add('en', title: 'English', pgDict: 'english');
$locales->add('de', title: 'Deutsch', fallback: 'en', pgDict: 'german');
$app->node(MediaPage::class);
$app->node(Article::class);
$app->node(Notice::class);
$app->node(Venue::class);
$app->section('Content')->collection(Articles::class);
$app->plugin(Notes::class);
$app->load($locales);
$app->boot();

return $app;
