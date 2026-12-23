<?php

declare(strict_types=1);

use Celema\Quma\Connection;
use Celema\Quma\Database;
use Celema\Quma\Delimiters;
use Cosray\Config;
use Cosray\References\Rebuild;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$db = new Database(new Connection(getenv('COSRAY_REFERENCES_DSN'), $root . '/db/sql')->placeholders(
	Delimiters::comments(),
	new Config($root)->db->placeholders,
));
$db->execute("SELECT set_config('application_name', :name, false)", ['name' => $argv[1]])->run();
new Rebuild($db)->run();
