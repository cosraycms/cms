<?php

declare(strict_types=1);

namespace Cosray\Commands;

use Celema\Console\Command;
use Celema\Console\Io;
use Cosray\SchemaCheck;

#[Command(
	'schema:check',
	'Builds every node, collection and user type to find mistakes in their classes; fails on one',
	group: 'System',
)]
final class CheckSchema
{
	public function __construct(
		private readonly SchemaCheck $check,
	) {}

	public function __invoke(Io $io): int
	{
		$report = $this->check->report();
		$failed = 0;

		foreach ($report['findings'] as $finding) {
			$where = $finding['class'] . ($finding['field'] === null ? '' : "::\${$finding['field']}");

			if ($finding['status'] === 'fail') {
				$failed++;
				$io->line('<red>problem</red>      %s: %s', $where, $finding['message']);
			} else {
				$io->line('<yellow>not checked</yellow>  %s: %s', $where, $finding['message']);
			}
		}

		if ($report['findings'] !== []) {
			$io->line();
		}

		$io->line(
			'Checked %s, %s and %s with %s: %s, %d not checked.',
			self::counted($report['nodes'], 'node type'),
			self::counted($report['collections'], 'collection'),
			self::counted($report['users'], 'user type'),
			self::counted($report['fields'], 'field'),
			self::counted($failed, 'problem'),
			count($report['findings']) - $failed,
		);

		return $report['status'] === 'fail' ? 1 : 0;
	}

	private static function counted(int $count, string $word): string
	{
		return $count === 1 ? "1 {$word}" : "{$count} {$word}s";
	}
}
