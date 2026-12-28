<?php

declare(strict_types=1);

/*
 * Runs PHPUnit with the arguments given. A loaded Xdebug slows every test,
 * so it stays off unless it has to measure coverage: PCOV does when loaded.
 *
 * PostgreSQL's JIT stays off as well. Tests roll their rows back, so the
 * planner has no useful statistics, overestimates the node queries and
 * compiles them for longer than they run. libpq reads the variable for every
 * connection; the last option wins, so one set by the caller has precedence.
 */

$root = dirname(__DIR__);
$args = array_slice($argv, 1);
$coverage = !in_array('--no-coverage', $args, true);
$pcov = extension_loaded('pcov');
// The variable outranks the ini setting, also one CI sets.
putenv('XDEBUG_MODE=' . ($coverage && !$pcov ? 'coverage' : 'off'));
putenv('PGOPTIONS=' . rtrim('-c jit=off ' . getenv('PGOPTIONS')));
$ini = $coverage && $pcov ? ['-d', 'pcov.enabled=1'] : [];
$process = proc_open(
	[PHP_BINARY, ...$ini, $root . '/vendor/bin/phpunit', ...$args],
	[STDIN, STDOUT, STDERR],
	$pipes,
	$root,
);

exit($process === false ? 1 : proc_close($process));
