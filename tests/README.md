# Testing Cosray

The PHP suite uses PHPUnit with unit, PostgreSQL integration, and in-process HTTP tests. Browser-side panel behavior has a separate [Vitest suite and Playwright tests](../panel/README.md). See [phpunit.xml.dist](../phpunit.xml.dist), [composer.json](../composer.json), and the [CI workflow](../.forgejo/workflows/ci.yml) for current configuration.

## Commands

Run from the repository root:

```bash
composer check
composer test
composer lint
composer types
composer coverage
composer docs:lint
```

`composer check` runs PHP linting, static analysis and the tests without coverage, the quick check before a commit. `composer types` runs PHPStan with [phpstan.neon.dist](../phpstan.neon.dist), which includes the [architecture rules](#architecture-rules). `composer ci` runs PHP linting, static analysis, coverage, and the license check; `composer ci:full` adds documentation linting. Coverage writes HTML to `.coverage/html/index.html`.

The scripts run PHPUnit through [phpunit.php](phpunit.php), which turns Xdebug off, as a loaded Xdebug slows every test, and measures coverage with PCOV when it is loaded, with Xdebug otherwise. PCOV takes about half the time.

It also turns off PostgreSQL's JIT for the connections of the run, through `PGOPTIONS`: tests roll their rows back, so the planner has no useful statistics, overestimates the node queries and compiles them for longer than they run. Options you set in `PGOPTIONS` yourself take precedence, such as `PGOPTIONS='-c jit=on'`.

For a narrower run:

```bash
php tests/phpunit.php --no-coverage --testsuite unit
php tests/phpunit.php --no-coverage --testsuite integration
php tests/phpunit.php --no-coverage --testsuite end2end
php tests/phpunit.php --no-coverage tests/Unit/RoutePathGeneratorTest.php
php tests/phpunit.php --no-coverage --filter Fulltext
```

All suites use the one test database, so do not run them in parallel: migration tests lock tables, and tests that count or order rows see the other run's.

Tests run in random order, so a test that depends on another's state fails sooner or later. PHPUnit prints the order's seed at the top of each run; repeat a failing order with `--order-by=random --random-order-seed=<seed>`, or run in file order with `--order-by=default`.

## Isolated database setup

Use an explicitly authorized test database, never an application database. Defaults are host `localhost`, database/user/password `cosray`; override them with `COSRAY_DB_HOST`, `COSRAY_DB_NAME`, `COSRAY_DB_USER`, and `COSRAY_DB_PASSWORD`. Keep credentials local and use the same connection settings for migrations and tests. PostgreSQL CLI tools can use `.pgpass`; that does not replace the PHP test connection settings.

With a suitable role and permission to create the required extensions, initialize an empty isolated database:

```bash
export COSRAY_DB_HOST=localhost
export COSRAY_DB_NAME=cosray_test
export COSRAY_DB_USER=cosray

createdb --host "$COSRAY_DB_HOST" --username "$COSRAY_DB_USER" "$COSRAY_DB_NAME"
php run db:migrations --namespace=install --apply
php run db:migrations --apply
```

The install namespace creates the current schema and records included updates. An already initialized test database normally needs only the update command. Schema checks report when setup is missing or outdated.

`php run recreate-db` is destructive: it terminates connections and drops/recreates the selected database. Use it only for an explicitly approved isolated reset, never as an automatic response to a failing test.

## Test isolation

[IntegrationTestCase](IntegrationTestCase.php) checks the schema and wraps ordinary database tests in a transaction that is rolled back at the end. It opens it with Quma's `isolate()`, so the code under test does not see it: its own transactions are savepoints, and work it defers with `afterCommit()` runs once they commit, as in production. [End2EndTestCase](End2EndTestCase.php) shares the in-process application's database instance with the harness so HTTP writes join the same transaction. These HTTP tests do not exercise a real browser.

[FulltextConcurrencyTest](Integration/FulltextConcurrencyTest.php) is an exception: a second PHP process needs committed, uniquely named fixtures, removed in `finally`. It uses `proc_open` and observes PostgreSQL lock waits. The full-text suite also requires `unaccent` and the schema from migration `000000-000036` or a current install. See [search maintenance](../docs/fulltext.md#synchronization-and-maintenance).

All database-backed tests run on one connection per process ([SharedDatabase](Fixtures/SharedDatabase.php)), because opening a connection costs more than most tests. Leave no session state behind, such as `SET` without `LOCAL` or temporary tables; a test that needs a second session opens a plain `Database` on `conn()`. Store user passwords as `passwordHash()`, a cheap Argon2id hash: the default cost takes about 170 ms per hash and per login.

## Writing tests

Use the existing test nearest the behavior as an example rather than copying a generic template:

- [Unit tests](Unit/) cover isolated schema, parsing, values, and rendering behavior.
- [Integration tests](Integration/) exercise real database queries, writes, and migrations.
- [Panel save tests](End2End/PanelEditorSaveTest.php) show authentication, complete editor payloads, validation, and persisted results. Saves need `_complete: "1"` just like the real form.
- [Fixtures](Fixtures/) and the base test classes provide schemas, SQL data, and creation helpers.
- [Contract fixtures](../contract/README.md) keep shared PHP/TypeScript semantics aligned.

Test observable behavior and meaningful failure modes. Avoid locking in incidental markup or removed implementation details merely to prove a particular diff. For intentional UI changes, retain checks for submission, focus, accessible names, and data preservation while reassessing presentation assertions.

If a run fails before tests start, check the selected database, schema state, PHP extensions, and configured runtime versions before changing tests or resetting anything.

## Architecture rules

`composer types` also checks which namespaces of `src` may depend on which. The rules are the `test` methods of [Layers](Architecture/Layers.php). PHPStan runs them through [phpat](https://www.phpat.dev/); PHPUnit does not load them. A violation names the class, the dependency, the rule as `phpat.<method>`, and the rule's reason.

phpat only sees the classes a class names. [ContainerThroughContext](Architecture/ContainerThroughContext.php) is a PHPStan rule of its own for what that misses: a class of the shared namespaces that reads the container off the context, reported as `cosray.containerThroughContext`.

Each rule records a design decision, and there is no baseline. Fix a violation instead of ignoring it, or change the rule when the design changes. Where `src` does not follow a rule everywhere yet, the rule names the classes left to change, and that list may only get shorter.
