<?php

use function Cosray\escape;

$this->layout('layer/main');

$rows = (array) u($rows);
$types = (array) u($types);
$search = (string) $search;
$type = u($type ?? null);
$total = (int) $total;
$previousUrl = u($previousUrl ?? null);
$nextUrl = u($nextUrl ?? null);
$notice = u($notice ?? null);
$listUrl = (string) $listUrl;
?>

<div class="cms-page cms-collection cms-users">
	<header class="cms-page-head">
		<div class="cms-page-titles">
			<div class="cms-page-line">
				<h1><?= escape(__('user:users')) ?></h1>
				<span class="cms-count"><?= escape(__n('user:count', 'user:count-plural', $total)) ?></span>
			</div>
		</div>

		<div class="cms-page-actions">
			<?php if (count($types) > 1): ?>
				<nav class="cms-collection-view-toggle" aria-label="<?= escape(__('user:type')) ?>">
					<a class="cms-collection-view-toggle-link<?= $type === null ? ' is-active' : '' ?>" href="<?= escape($listUrl) ?>">
						<?= escape(__('user:all-types')) ?>
					</a>
					<?php foreach ($types as $link): ?>
						<a
							class="cms-collection-view-toggle-link<?= $link['active'] ? ' is-active' : '' ?>"
							href="<?= escape((string) $link['filterUrl']) ?>">
							<?= escape((string) $link['label']) ?>
						</a>
					<?php endforeach ?>
				</nav>
			<?php endif ?>
			<?php if (count($types) === 1): ?>
				<a class="cms-button cms-button-primary" href="<?= escape((string) $types[0]['createUrl']) ?>">
					<?= escape(__('user:add')) ?>
				</a>
			<?php else: ?>
				<button type="button" class="cms-button cms-button-primary" popovertarget="users-create" aria-haspopup="menu">
					<?= escape(__('user:add')) ?>
					<?= \Cosray\Panel\Icon::render('chevron-down') ?>
				</button>
				<div id="users-create" class="cms-action-menu" popover="auto" data-action-menu data-align="end">
					<?php foreach ($types as $link): ?>
						<a href="<?= escape((string) $link['createUrl']) ?>"><?= escape((string) $link['label']) ?></a>
					<?php endforeach ?>
				</div>
			<?php endif ?>
		</div>
	</header>

	<div class="cms-collection-body">
		<?php if (is_string($notice)): ?>
			<?php $this->include('component/toast', ['kind' => 'success', 'message' => $notice]) ?>
		<?php endif ?>

		<div class="cms-page-toolbar">
			<form class="cms-page-search" method="get" action="<?= escape($listUrl) ?>">
				<label class="cms-sr-only" for="users-search"><?= escape(__('user:search')) ?></label>
				<?= \Cosray\Panel\Icon::render('search', 'cms-page-search-icon') ?>
				<input
					id="users-search"
					class="cms-input"
					name="q"
					type="search"
					value="<?= escape($search) ?>"
					placeholder="<?= escape(__('user:search')) ?>" />
				<?php if (is_string($type)): ?>
					<input type="hidden" name="type" value="<?= escape($type) ?>" />
				<?php endif ?>
			</form>
		</div>

		<div class="cms-collection-listing">
			<?php if ($rows === []): ?>
				<div class="cms-collection-empty">
					<strong><?= escape(__('user:empty')) ?></strong>
				</div>
			<?php else: ?>
				<div class="cms-collection-scroll">
					<?php // Laid out as a grid, so the table roles have to be spelled out. ?>
					<table
						class="cms-list"
						role="table"
						style="--columns: max-content minmax(12rem, 2fr) minmax(12rem, 2fr) minmax(6rem, 1fr) minmax(8rem, 1fr) max-content">
						<thead role="rowgroup">
							<tr role="row">
								<th role="columnheader"></th>
								<th role="columnheader"><span class="cms-list-heading"><?= escape(__('user:name')) ?></span></th>
								<th role="columnheader"><span class="cms-list-heading"><?= escape(__('user:email')) ?></span></th>
								<th role="columnheader"><span class="cms-list-heading"><?= escape(__('user:type')) ?></span></th>
								<th role="columnheader"><span class="cms-list-heading"><?= escape(__('user:roles')) ?></span></th>
								<th class="cms-list-col-status" role="columnheader"><?= escape(__('collection:status')) ?></th>
							</tr>
						</thead>
						<tbody role="rowgroup">
							<?php foreach ($rows as $row): ?>
								<tr class="cms-list-row" role="row">
									<td class="cms-list-cell" role="cell">
										<?php // The name in the next cell names the user. ?>
										<?php $this->include('component/avatar', ['avatar' => $row['avatar'], 'size' => 'sm']) ?>
									</td>
									<td class="cms-list-cell" role="cell" data-label="<?= escape(__('user:name')) ?>">
										<?php if (is_string($row['url'])): ?>
											<a class="cms-list-value" href="<?= escape($row['url']) ?>"><?= escape((string) $row['title']) ?></a>
										<?php else: ?>
											<span class="cms-list-value"><?= escape((string) $row['title']) ?></span>
										<?php endif ?>
									</td>
									<td class="cms-list-cell" role="cell" data-label="<?= escape(__('user:email')) ?>"><span class="cms-list-value"><?= escape((string) $row['email']) ?></span></td>
									<td class="cms-list-cell" role="cell" data-label="<?= escape(__('user:type')) ?>"><span class="cms-list-value"><?= escape((string) $row['type']) ?></span></td>
									<td class="cms-list-cell" role="cell" data-label="<?= escape(__('user:roles')) ?>"><span class="cms-list-value"><?= escape(implode(', ', $row['roles'])) ?></span></td>
									<td class="cms-list-cell cms-list-col-status" role="cell" data-label="<?= escape(__('collection:status')) ?>">
										<span class="cms-status <?= $row['active'] ? 'is-published' : 'is-unpublished' ?>">
											<?= escape($row['active'] ? __('user:active') : __('user:inactive')) ?>
										</span>
									</td>
								</tr>
							<?php endforeach ?>
						</tbody>
					</table>
				</div>
			<?php endif ?>

			<footer class="cms-collection-foot">
				<span class="cms-collection-range"><?= escape(__('collection:showing', [
					'start' => (int) $rangeStart,
					'end' => (int) $rangeEnd,
					'total' => $total,
				])) ?></span>
				<nav class="cms-collection-pagination" aria-label="<?= escape(__('collection:pagination')) ?>">
					<?php if (is_string($previousUrl)): ?>
						<a class="cms-collection-page-link" href="<?= escape($previousUrl) ?>"><?= escape(__('collection:previous')) ?></a>
					<?php else: ?>
						<span class="cms-collection-page-link is-disabled"><?= escape(__('collection:previous')) ?></span>
					<?php endif ?>
					<?php if (is_string($nextUrl)): ?>
						<a class="cms-collection-page-link" href="<?= escape($nextUrl) ?>"><?= escape(__('collection:next')) ?></a>
					<?php else: ?>
						<span class="cms-collection-page-link is-disabled"><?= escape(__('collection:next')) ?></span>
					<?php endif ?>
				</nav>
			</footer>
		</div>
	</div>
</div>
