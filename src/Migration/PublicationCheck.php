<?php

declare(strict_types=1);

namespace Cosray\Migration;

use Celema\Container\Container;
use Celema\Quma\Environment;
use Cosray\Exception\RuntimeException;
use Cosray\Node\Classes;
use Cosray\Node\Publications;
use Cosray\Node\Types;

/**
 * Fails a migration run that leaves publication rows the node types do not
 * allow. The run rolls back, so a deploy that stops on it keeps the database
 * the previous release works with.
 *
 * Working copies left on types without drafts only print a warning: what
 * becomes of them is an editor's decision, and once such a type is live, no
 * rollback brings back an editor that shows them.
 *
 * It checks every run, whichever migrations it applied: what changed is the
 * code that came with them.
 *
 * @internal
 */
final readonly class PublicationCheck
{
	private const int LISTED = 5;

	public function __construct(
		private Container $container,
	) {}

	public function run(Environment $env): void
	{
		$check = new Publications(
			$env->db,
			$this->container->instance(Types::class),
			$this->container->instance(Classes::class)->all(),
		)->check();
		$mismatches = [
			...self::describe($check['stale'], 'records with a publication row'),
			...self::describe($check['missing'], 'nodes without a publication row'),
		];
		$drafts = self::describe($check['drafts'], 'nodes with a working copy their type no longer shows');

		if ($drafts !== []) {
			echo
				"Warning: the next save of these nodes drops their working copy:\n  "
					. implode("\n  ", $drafts)
					. "\n";
		}

		if ($mismatches === []) {
			return;
		}

		throw new RuntimeException(
			"The stored nodes do not match the node types:\n  "
				. implode("\n  ", $mismatches)
				. "\nCreate or delete the publication rows in a site migration.",
		);
	}

	/**
	 * One line per type, as a type can have any number of nodes.
	 *
	 * @param list<array{uid: string, type: string}> $nodes
	 * @return list<string>
	 */
	private static function describe(array $nodes, string $problem): array
	{
		$types = [];

		foreach ($nodes as $node) {
			$types[$node['type']][] = $node['uid'];
		}

		$lines = [];

		foreach ($types as $type => $uids) {
			$more = count($uids) - self::LISTED;
			$lines[] = sprintf(
				'%s, %s: %s%s',
				$type,
				$problem,
				implode(', ', array_slice($uids, 0, self::LISTED)),
				$more > 0 ? " and {$more} more" : '',
			);
		}

		return $lines;
	}
}
