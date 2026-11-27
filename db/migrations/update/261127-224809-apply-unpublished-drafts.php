<?php

declare(strict_types=1);

namespace Quma\Migrations\M261127_224809_ApplyUnpublishedDrafts;

use Celema\Quma\Contract;
use Celema\Quma\Environment;
use Cosray\Actor;
use Cosray\Cms;
use Cosray\Context;
use Cosray\Node\Store;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Throwable;

/**
 * Makes the working copy of every unpublished node its main version, as
 * only a published node holds one from now on. The node stays unpublished.
 * A node of a type no registered class has, and one whose working copy
 * cannot be applied, such as a locked node, keeps it and is listed.
 */
final class Migration implements Contract\Migration
{
	public function __construct(
		private readonly Context $context,
		private readonly Cms $cms,
		private readonly Types $types,
	) {}

	public function run(Environment $env): void
	{
		$rows = $this->context->db->drafts->unpublished()->all();
		$store = Store::of($this->context, $this->cms, $this->types);
		$kept = [];

		foreach ($rows as $row) {
			$uid = (string) $row['uid'];

			try {
				$node = $this->cms->node->byUid($uid, published: null);

				if ($node === null) {
					$kept[] = "{$uid}: no registered class";

					continue;
				}

				$store->applyDraft(
					Wrapper::unwrap($node),
					$this->context->locales(),
					Actor::system(),
					cause: ['source' => 'migration'],
				);
			} catch (Throwable $e) {
				$kept[] = "{$uid}: {$e->getMessage()}";
			}
		}

		if ($kept !== []) {
			echo 'Kept the draft of ' . count($kept) . " unpublished nodes:\n  " . implode("\n  ", $kept) . "\n";
		}
	}

}

return Migration::class;
