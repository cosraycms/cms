<?php

declare(strict_types=1);

namespace Cosray\Controller\Panel;

use Celema\Container\Container;
use Celema\Core\Exception\HttpConflict;
use Celema\Core\Exception\HttpNotFound;
use Celema\Core\Factory\Factory;
use Celema\Core\Request;
use Celema\Core\Response;
use Celema\Quma\Database;
use Cosray\Cms;
use Cosray\Config;
use Cosray\Context;
use Cosray\Exception\RuntimeException;
use Cosray\Field\Field;
use Cosray\Finder\Menu as FinderMenu;
use Cosray\Finder\MenuItem;
use Cosray\Locale;
use Cosray\Locales;
use Cosray\Menus as MenuWriter;
use Cosray\Middleware\Permission;
use Cosray\Title\Sort;
use Override;

/**
 * The menus area: the rail lists the menus, and per menu the item tree
 * with its editing side pane. Every pane interaction is a URL —
 * selection is `?item=`, creation `?add=` — so the whole screen
 * re-renders as one `main` swap and stays deep-linkable.
 */
final class Menus extends Panel
{
	protected const string AREA = 'menus';

	private const string HANDLE_PATTERN = '/^[a-z0-9-]{1,32}$/';

	private const string TYPE_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/';

	/** Handles that would shadow a literal route segment. */
	private const array RESERVED_HANDLES = ['create'];

	/** Mirrors the `ck_menus_max_depth` database constraint. */
	private const int MAX_DEPTH_LIMIT = 10;

	/** @var ?list<array{menu: string, description: array<string, string>, label: string, maxDepth: ?int, items: int, url: string}> */
	private ?array $menuRows = null;

	public function __construct(
		Config $config,
		Container $container,
		Request $request,
		private readonly Database $db,
		private readonly MenuWriter $menus,
	) {
		parent::__construct($config, $container, $request);
	}

	/**
	 * Every screen in the area renders the rail, so its menus ride the
	 * shared context. The rail replaces a listing screen: `rail` is what
	 * the base class leaves off outside the content area.
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	#[Override]
	protected function context(array $data = []): array
	{
		$menus = $this->menuRows();

		$locales = $this->container->instance(Locales::class);

		return parent::context(array_merge([
			'menuNav' => $menus,
			'menuLocales' => $this->locales($locales),
			'menuDefaultLocale' => $locales->getDefault()->id,
			'menuCreateUrl' => $this->base() . '/create',
			'manages' => $this->manages(),
			'rail' => $menus !== [],
		], $data));
	}

	/**
	 * Whether the user may add, rename, or remove menus. A menu's handle is
	 * what templates fetch it by, so changing the set of menus edits the
	 * site's markup contract, not its content.
	 */
	private function manages(): bool
	{
		return $this->permits('manage-menus');
	}

	/**
	 * The area's entry point. With menus around, the rail is the listing
	 * and this opens the first one; only an empty project stops here.
	 *
	 * @return array<string, mixed>|Response
	 */
	#[Permission('edit-menus')]
	public function index(Factory $factory): array|Response
	{
		$menus = $this->menuRows();

		if ($menus !== []) {
			$notice = $this->request->param('notice', '');

			return $this->redirectToMenu(
				$factory,
				$menus[0]['menu'],
				is_string($notice) && $notice !== '' ? ['notice' => $notice] : [],
			);
		}

		return $this->context(['notice' => $this->notice()]);
	}

	/** @return array<string, mixed> */
	#[Permission('manage-menus')]
	public function create(Context $context): array
	{
		return $this->form($context, '', [], null, []);
	}

	/** @return array<string, mixed>|Response */
	#[Permission('manage-menus')]
	public function store(Context $context, Factory $factory): array|Response
	{
		[$handle, $description, $maxDepth] = $this->submitted($context);
		$errors = $this->validate($handle, $description, $maxDepth, null);

		if ($errors !== []) {
			return $this->form($context, $handle, $description, $maxDepth, $errors);
		}

		$this->menus->create($handle, $description, $maxDepth, $this->actor());

		return $this->redirectToMenu($factory, $handle, ['notice' => 'created']);
	}

	/** @return array<string, mixed>|Response */
	#[Permission('edit-menus')]
	public function update(
		Cms $cms,
		Context $context,
		Factory $factory,
		string $menu,
	): array|Response {
		$this->row($menu);
		[$handle, $description, $maxDepth] = $this->submitted($context);

		// The field is disabled without the permission, so nothing legitimate
		// posts a handle here; ignore whatever does.
		if (!$this->manages()) {
			$handle = $menu;
		}

		$errors = $this->validate($handle, $description, $maxDepth, $menu);

		if ($errors === []) {
			try {
				$this->menus->update($menu, $description, $maxDepth, $this->actor());
			} catch (RuntimeException) {
				// The tree is already deeper than the limit being set.
				$errors['maxDepth'] = __('menu:error-max-depth-shallow');
			}
		}

		if ($errors !== []) {
			return $this->treeContext($cms, $context, $menu, null, [
				'handle' => $handle,
				'description' => $description,
				'maxDepth' => $maxDepth,
				'errors' => $errors,
			]);
		}

		if ($handle !== $menu) {
			$this->menus->rename($menu, $handle);
		}

		return $this->redirectToMenu($factory, $handle, ['notice' => 'updated']);
	}

	#[Permission('manage-menus')]
	public function delete(Factory $factory, string $menu): Response
	{
		$this->row($menu);
		$this->menus->delete($menu);

		return $this->redirect($factory, 'deleted');
	}

	/** @return array<string, mixed> */
	#[Permission('edit-menus')]
	public function menu(Cms $cms, Context $context, string $menu): array
	{
		return $this->treeContext($cms, $context, $menu, $this->pane($cms, $context, $menu));
	}

	/** @return array<string, mixed>|Response */
	#[Permission('edit-menus')]
	public function storeItem(
		Cms $cms,
		Context $context,
		Factory $factory,
		string $menu,
	): array|Response {
		$this->row($menu);
		$body = $this->formData();
		$parent = trim((string) ($body['parent'] ?? ''));
		$parent = $parent === '' ? null : $parent;
		$anchor = $this->submittedAnchor($menu, $body);

		if ($parent !== null) {
			$this->itemRowFor($menu, $parent);
		}

		$values = $this->valuesFromBody($context, $body);
		[$data, $errors] = $this->itemPayload($cms, $context, $values);

		if ($errors !== []) {
			return $this->treeContext($cms, $context, $menu, $this->paneContext(
				$cms,
				$context,
				$menu,
				'create',
				null,
				$parent,
				$values,
				$errors,
				$anchor,
			));
		}

		$item = $this->db->transaction(function () use ($menu, $parent, $anchor, $data, $values): string {
			// The anchor may have changed groups since the form was opened.
			// Lock its siblings through placement so the checked index stays valid.
			if ($anchor !== null) {
				$index = $this->siblingIndex($anchor['item'], $this->siblingIds($menu, $parent));
			}

			$item = $this->menus->add(
				$menu,
				$data,
				$parent,
				hidden: $values['hidden'],
				actor: $this->actor(),
			);

			if ($anchor !== null) {
				$this->menus->place($item, $parent, $anchor['side'] === 'after' ? $index + 1 : $index);
			}

			return $item;
		});

		return $this->redirectToMenu($factory, $menu, [
			'item' => $item,
			'notice' => 'item-created',
		]);
	}

	/** @return array<string, mixed>|Response */
	#[Permission('edit-menus')]
	public function updateItem(
		Cms $cms,
		Context $context,
		Factory $factory,
		string $menu,
		string $item,
	): array|Response {
		$this->itemRowFor($menu, $item);
		$values = $this->valuesFromBody($context, $this->formData());
		[$data, $errors] = $this->itemPayload($cms, $context, $values);

		if ($errors !== []) {
			return $this->treeContext($cms, $context, $menu, $this->paneContext(
				$cms,
				$context,
				$menu,
				'edit',
				$item,
				null,
				$values,
				$errors,
			));
		}

		$this->menus->updateItem($item, $data, $values['hidden'], $this->actor());

		return $this->redirectToMenu($factory, $menu, [
			'item' => $item,
			'notice' => 'item-saved',
		]);
	}

	#[Permission('edit-menus')]
	public function moveItem(Factory $factory, string $menu, string $item): Response
	{
		$row = $this->itemRowFor($menu, $item);
		$from = $row['parent'] === null ? null : (string) $row['parent'];
		$siblings = $this->siblingIds($menu, $from);
		$fromIndex = $this->siblingIndex($item, $siblings);

		try {
			[$parent, $index] = $this->moveTarget($menu, $from, $siblings, $fromIndex);
			$this->menus->place($item, $parent, $index);
		} catch (RuntimeException) {
			return $this->redirectToMenu($factory, $menu, [
				'item' => $item,
				'notice' => 'move-rejected',
			]);
		}

		// Where it came from, so the notice can offer to put it back. The item
		// has left that group, so splicing it in at the same index restores
		// exactly the previous order.
		return $this->redirectToMenu($factory, $menu, [
			'item' => $item,
			'notice' => 'item-moved',
			'undoParent' => (string) $from,
			'undoIndex' => (string) $fromIndex,
		]);
	}

	/**
	 * The sibling group and index a move asks for: the drag contract states
	 * both outright, a direction derives them from where the item sits now.
	 *
	 * @param list<string> $siblings
	 * @return array{0: ?string, 1: int}
	 */
	private function moveTarget(string $menu, ?string $parent, array $siblings, int $index): array
	{
		$body = $this->formData();

		if (isset($body['index'])) {
			$parent = trim((string) ($body['parent'] ?? ''));

			return [$parent === '' ? null : $parent, max(0, (int) $body['index'])];
		}

		return match ($body['direction'] ?? '') {
			'in' => $this->indentTarget($menu, $siblings, $index),
			'out' => $this->outdentTarget($menu, $parent),
			'up' => [$parent, max(0, $index - 1)],
			default => [$parent, $index + 1],
		};
	}

	/**
	 * Indenting appends the item to the sibling directly above it, which is
	 * the only reading that keeps the operation reversible by outdenting.
	 *
	 * @param list<string> $siblings
	 * @return array{0: ?string, 1: int}
	 */
	private function indentTarget(string $menu, array $siblings, int $index): array
	{
		if ($index === 0) {
			throw new RuntimeException('The first item of a group has nothing to indent into');
		}

		$parent = $siblings[$index - 1] ?? throw new RuntimeException('The item has no sibling to indent into');

		return [$parent, count($this->siblingIds($menu, $parent))];
	}

	/**
	 * Outdenting lands the item right after its former parent, so the branch
	 * it came from stays above it.
	 *
	 * @return array{0: ?string, 1: int}
	 */
	private function outdentTarget(string $menu, ?string $parent): array
	{
		if ($parent === null) {
			throw new RuntimeException('A root item cannot be outdented');
		}

		$grandparent = $this->itemRowFor($menu, $parent)['parent'];
		$grandparent = $grandparent === null ? null : (string) $grandparent;
		$siblings = $this->siblingIds($menu, $grandparent);

		return [$grandparent, $this->siblingIndex($parent, $siblings) + 1];
	}

	/**
	 * The anchor a create form was opened against, once its item is known to
	 * belong to this menu.
	 *
	 * @param array<string, mixed> $body
	 * @return ?array{side: string, item: string}
	 */
	private function submittedAnchor(string $menu, array $body): ?array
	{
		foreach (['before', 'after'] as $side) {
			$item = trim((string) ($body[$side] ?? ''));

			if ($item !== '') {
				$this->itemRowFor($menu, $item);

				return ['side' => $side, 'item' => $item];
			}
		}

		return null;
	}

	/** @param list<string> $siblings */
	private function siblingIndex(string $item, array $siblings): int
	{
		$index = array_search($item, $siblings, true);

		if ($index === false) {
			throw new HttpConflict($this->request);
		}

		return $index;
	}

	/** @return list<string> */
	private function siblingIds(string $menu, ?string $parent): array
	{
		return array_column(
			$this->db->menus->siblings(['menu' => $menu, 'parent' => $parent])->all(),
			'item',
		);
	}

	#[Permission('edit-menus')]
	public function deleteItem(Factory $factory, string $menu, string $item): Response
	{
		$this->itemRowFor($menu, $item);
		$this->menus->remove($item);

		return $this->redirectToMenu($factory, $menu, ['notice' => 'item-deleted']);
	}

	/**
	 * @param ?array{handle: string, description: array<string, string>, maxDepth: ?int, errors: array<string, string>} $props
	 *   the submitted menu fields when a save came back with errors, the
	 *   stored ones otherwise
	 *
	 * @param ?array<string, mixed> $pane
	 * @return array<string, mixed>
	 */
	private function treeContext(
		Cms $cms,
		Context $context,
		string $menu,
		?array $pane,
		?array $props = null,
	): array {
		$row = $this->row($menu);

		return $this->context([
			'menu' => $menu,
			'description' => $row['label'],
			'itemCount' => (int) $row['items'],
			'props' => [
				...(
					$props ?? [
						'handle' => $menu,
						'description' => $row['description'],
						'maxDepth' => $row['maxDepth'],
						'errors' => [],
					]
				),
				'confirm' => $this->deleteConfirm($menu),
				'locales' => $this->localeList($context),
				'defaultLocale' => $context->locales()->getDefault()->id,
			],
			// Unexpanded: the editor shows `children` items as stored,
			// not what they resolve into. The preview beneath renders the
			// expanded menu as the frontend would emit it.
			'tree' => $this->branch(
				new FinderMenu($context, $menu, expand: false, hidden: true),
				$cms,
				$this->localeList($context),
			),
			'preview' => $cms->menu($menu)->html(),
			'pane' => $pane,
			'notice' => $this->notice($menu),
			'noticeKind' => $this->request->param('notice', '') === 'move-rejected' ? 'warning' : 'success',
			'undo' => $this->undoMove($menu),
			'urls' => [
				'tree' => $this->menuUrl($menu),
				'edit' => $this->menuUrl($menu, '/edit'),
				'delete' => $this->menuUrl($menu, '/delete'),
				'add' => $this->menuUrl($menu) . '?add=',
			],
		]);
	}

	/**
	 * The pane state the URL asks for: `?item=` edits, `?add=` creates
	 * (empty at the root, a uid below that item), otherwise no pane form.
	 *
	 * @return ?array<string, mixed>
	 */
	private function pane(Cms $cms, Context $context, string $menu): ?array
	{
		$item = $this->request->param('item', null);

		if (is_string($item) && $item !== '') {
			$row = $this->itemRowFor($menu, $item);
			$data = json_decode((string) $row['data'], true);
			$values = $this->valuesFromData(is_array($data) ? $data : []);
			// `hidden` is a column, not part of the `data` payload.
			$values['hidden'] = (bool) $row['hidden'];

			return $this->paneContext($cms, $context, $menu, 'edit', $item, null, $values, []);
		}

		foreach (['before', 'after'] as $side) {
			$anchor = $this->request->param($side, null);

			if (!is_string($anchor) || $anchor === '') {
				continue;
			}

			// A sibling of the anchor: its group, on the named side of it.
			$row = $this->itemRowFor($menu, $anchor);

			return $this->paneContext(
				$cms,
				$context,
				$menu,
				'create',
				null,
				$row['parent'] === null ? null : (string) $row['parent'],
				$this->valuesFromData([]),
				[],
				['side' => $side, 'item' => $anchor],
			);
		}

		$add = $this->request->param('add', null);

		if (is_string($add)) {
			$parent = trim($add);

			if ($parent !== '') {
				$this->itemRowFor($menu, $parent);
			}

			return $this->paneContext(
				$cms,
				$context,
				$menu,
				'create',
				null,
				$parent === '' ? null : $parent,
				$this->valuesFromData([]),
				[],
			);
		}

		return null;
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, string> $errors
	 * @param ?array{side: string, item: string} $anchor
	 * @return array<string, mixed>
	 */
	private function paneContext(
		Cms $cms,
		Context $context,
		string $menu,
		string $mode,
		?string $item,
		?string $parent,
		array $values,
		array $errors,
		?array $anchor = null,
	): array {
		$values['nodeLabel'] = $values['node'] === ''
			? ''
			: $cms->node->byUid($values['node'], published: null)?->label() ?? $values['node'];
		$values['assetLabel'] = $this->assetLabel($context, $values['asset']);
		$values['imageLabel'] = $this->assetLabel($context, $values['image']);

		return [
			'mode' => $mode,
			'item' => $item,
			'action' => $mode === 'create'
				? $this->menuUrl($menu, '/item/create')
				: $this->menuUrl($menu, '/item/' . rawurlencode((string) $item)),
			'parent' => $parent,
			'anchor' => $anchor,
			'parentTitle' => $parent === null ? null : $this->itemTitle($menu, $parent),
			'values' => $values,
			'errors' => $errors,
			'cancelUrl' => $this->menuUrl($menu),
			'locales' => $this->localeList($context),
			'defaultLocale' => $context->locales()->getDefault()->id,
			'searchUrls' => [
				'node' => $this->panelPath() . '/reference/nodes?limit=8',
				'asset' => $this->panelPath() . '/media/search?kind=',
				'image' => $this->panelPath() . '/media/search?kind=image',
			],
		];
	}

	/**
	 * Flattens one sibling group of the menu iterator into view rows,
	 * recursing into children.
	 *
	 * @param iterable<MenuItem> $items
	 * @param list<array{id: string, title: string}> $locales
	 *
	 * @return list<array<string, mixed>>
	 */
	private function branch(iterable $items, Cms $cms, array $locales): array
	{
		$rows = [];

		foreach ($items as $entry) {
			$children = $this->branch($entry->children(), $cms, $locales);
			$title = $entry->title();
			$titles = $this->titleVariants($entry->titles(), $title, $locales);

			if ($entry->type() === 'children') {
				$node = $entry->node();
				$title = __('menu:children-of', [
					'title' => $node === null
						? ''
						: $cms->node->byUid($node, published: null)?->label() ?? $node,
				]);
				// Interface text, not content: it reads the same whichever
				// content language the tree is showing.
				$titles = [];
			}

			$rows[] = [
				'id' => $entry->id(),
				'type' => $entry->type(),
				'title' => $title,
				'titles' => $titles,
				'hidden' => $entry->hidden(),
				'href' => $entry->href(),
				'level' => $entry->level(),
				'children' => $children,
				'descendants' =>
					count($children)
						+ (int) array_sum(array_column($children, 'descendants')),
				// Whether a move in each direction is defined at all; the tree
				// renders the impossible ones as disabled buttons.
				'first' => false,
				'last' => false,
				'nested' => $entry->level() > 1,
			];
		}

		if ($rows !== []) {
			$rows[0]['first'] = true;
			$rows[array_key_last($rows)]['last'] = true;
		}

		return $rows;
	}

	/**
	 * Builds the jsonb payload from normalized form values; validation
	 * errors keep the offending key out of the payload.
	 *
	 * @param array<string, mixed> $values
	 * @return array{0: array<string, mixed>, 1: array<string, string>}
	 */
	private function itemPayload(Cms $cms, Context $context, array $values): array
	{
		$errors = [];
		$type = $values['type'];

		if (preg_match(self::TYPE_PATTERN, $type) !== 1) {
			return [[], ['type' => __('menu:error-item-type')]];
		}

		$data = ['type' => $type];

		// A `children` item is pure configuration: the linked node, the
		// depth, and the order — no label of its own.
		if ($type === 'children') {
			if (
				$values['node'] === ''
				|| $cms->node->byUid($values['node'], published: null) === null
			) {
				$errors['node'] = __('menu:error-item-node');
			} else {
				$data['node'] = $values['node'];
			}

			$data['levels'] = min(5, max(1, (int) $values['levels']));
			$data['order'] = in_array($values['order'], FinderMenu::CHILD_ORDERS, true)
				? $values['order']
				: 'title';

			return [$data, $errors];
		}

		if ($values['title'] !== []) {
			$data['title'] = $values['title'];
		} elseif ($type !== 'node') {
			$errors['title'] = __('menu:error-item-title');
		}

		if ($type === 'node') {
			if (
				$values['node'] === ''
				|| $cms->node->byUid($values['node'], published: null) === null
			) {
				$errors['node'] = __('menu:error-item-node');
			} else {
				$data['node'] = $values['node'];
			}
		}

		if ($type === 'url') {
			if ($values['path'] === []) {
				$errors['path'] = __('menu:error-item-path');
			} else {
				foreach ($values['path'] as $path) {
					if (preg_match('#^(/|https?://|mailto:|tel:)#', $path) !== 1) {
						$errors['path'] = __('menu:error-item-path-shape');

						break;
					}
				}

				if (!isset($errors['path'])) {
					$data['path'] = $values['path'];
				}
			}
		}

		if ($type === 'asset') {
			if ($values['asset'] === '' || $context->assets()->get($values['asset']) === null) {
				$errors['asset'] = __('menu:error-item-asset');
			} else {
				$data['asset'] = $values['asset'];
			}
		}

		if ($values['target'] && in_array($type, ['node', 'url', 'asset'], true)) {
			$data['target'] = '_blank';
		}

		if ($values['class'] !== '') {
			if (mb_strlen($values['class']) > 64) {
				$errors['class'] = __('menu:error-item-class');
			} else {
				$data['class'] = $values['class'];
			}
		}

		if ($values['image'] !== '') {
			if ($context->assets()->get($values['image']) === null) {
				$errors['image'] = __('menu:error-item-image');
			} else {
				$data['image'] = $values['image'];
			}
		}

		return [$data, $errors];
	}

	/**
	 * @param array<array-key, mixed> $body
	 * @return array<string, mixed>
	 */
	private function valuesFromBody(Context $context, array $body): array
	{
		$type = trim((string) ($body['type'] ?? ''));

		return [
			'type' => $type === '' ? 'label' : $type,
			'title' => $this->localeMap($context, $body['title'] ?? null),
			'node' => trim((string) ($body['node'] ?? '')),
			'path' => $this->localeMap($context, $body['path'] ?? null),
			'asset' => trim((string) ($body['asset'] ?? '')),
			'target' => ($body['target'] ?? '') === '_blank',
			'class' => trim((string) ($body['class'] ?? '')),
			'image' => trim((string) ($body['image'] ?? '')),
			'levels' => (int) ($body['levels'] ?? 1),
			'order' => trim((string) ($body['order'] ?? '')),
			'hidden' => ($body['hidden'] ?? '') === '1',
		];
	}

	/**
	 * @param array<array-key, mixed> $data
	 * @return array<string, mixed>
	 */
	private function valuesFromData(array $data): array
	{
		$map = static fn(mixed $value): array => (
			is_array($value)
				? array_filter($value, static fn($entry) => is_string($entry) && $entry !== '')
				: []
		);
		$type = $data['type'] ?? null;

		return [
			'type' => is_string($type) && $type !== '' ? $type : 'node',
			'title' => $map($data['title'] ?? null),
			'node' => is_string($data['node'] ?? null) ? $data['node'] : '',
			'path' => $map($data['path'] ?? null),
			'asset' => is_string($data['asset'] ?? null) ? $data['asset'] : '',
			'target' => ($data['target'] ?? '') === '_blank',
			'class' => is_string($data['class'] ?? null) ? $data['class'] : '',
			'image' => is_string($data['image'] ?? null) ? $data['image'] : '',
			'levels' => max(1, (int) ($data['levels'] ?? 1)),
			'order' => is_string($data['order'] ?? null) ? $data['order'] : '',
			'hidden' => false,
		];
	}

	/**
	 * Submitted per-locale values reduced to the configured locales,
	 * empties dropped.
	 *
	 * @return array<string, string>
	 */
	private function localeMap(Context $context, mixed $values): array
	{
		if (!is_array($values)) {
			return [];
		}

		$map = [];

		foreach ($context->locales() as $locale) {
			$value = $values[$locale->id] ?? null;

			if (is_string($value) && trim($value) !== '') {
				$map[$locale->id] = trim($value);
			}
		}

		return $map;
	}

	/**
	 * One entry per locale for a tree row's title: the stored one where there
	 * is one, otherwise the row's resolved title marked as standing in, which
	 * is what makes a missing translation visible while the row stays
	 * recognizable.
	 *
	 * @param array<string, string> $stored
	 * @param list<array{id: string, title: string}> $locales
	 *
	 * @return list<array{locale: string, title: string, fallback: bool}>
	 */
	private function titleVariants(array $stored, string $resolved, array $locales): array
	{
		if (count($locales) < 2) {
			return [];
		}

		$variants = [];
		$standIn = $resolved !== '' ? $resolved : __('menu:untitled');

		foreach ($locales as $locale) {
			$own = $stored[$locale['id']] ?? '';
			$variants[] = [
				'locale' => $locale['id'],
				'title' => $own !== '' ? $own : $standIn,
				'fallback' => $own === '',
			];
		}

		return $variants;
	}

	/** @return list<array{id: string, title: string}> */
	private function localeList(Context $context): array
	{
		return $this->locales($context->locales());
	}

	/** @return list<array{id: string, title: string}> */
	private function locales(Locales $locales): array
	{
		return array_map(
			static fn($locale) => ['id' => $locale->id, 'title' => $locale->title],
			iterator_to_array($locales, false),
		);
	}

	private function assetLabel(Context $context, string $uid): string
	{
		if ($uid === '') {
			return '';
		}

		return $context->assets()->get($uid)->filename ?? $uid;
	}

	/** Any stored title of the item, for display hints; the id as fallback. */
	private function itemTitle(string $menu, string $item): string
	{
		$data = json_decode((string) $this->itemRowFor($menu, $item)['data'], true);
		$titles = is_array($data['title'] ?? null)
			? array_filter($data['title'], 'is_string')
			: [];

		return $titles === [] ? $item : (string) reset($titles);
	}

	/**
	 * The create screen. Editing a menu happens inline on its tree screen,
	 * so this is the only standalone menu form left.
	 *
	 * @param array<string, string> $description
	 * @param array<string, string> $errors
	 * @return array<string, mixed>
	 */
	private function form(
		Context $context,
		string $handle,
		array $description,
		?int $maxDepth,
		array $errors,
	): array {
		return $this->context([
			'action' => $this->base() . '/create',
			'backUrl' => $this->base(),
			'handle' => $handle,
			'description' => $description,
			'maxDepth' => $maxDepth,
			'errors' => $errors,
			'locales' => $this->localeList($context),
			'defaultLocale' => $context->locales()->getDefault()->id,
		]);
	}

	private function deleteConfirm(string $menu): string
	{
		$items = (int) $this->row($menu)['items'];

		if ($items === 0) {
			return __('menu:confirm-delete-empty', ['menu' => $menu]);
		}

		return __n('menu:confirm-delete', 'menu:confirm-delete-plural', $items, ['menu' => $menu]);
	}

	/**
	 * @param array<string, string> $description
	 * @return array<string, string>
	 */
	private function validate(
		string $handle,
		array $description,
		?int $maxDepth,
		?string $current,
	): array {
		$errors = [];

		if (preg_match(self::HANDLE_PATTERN, $handle) !== 1) {
			$errors['menu'] = __('menu:error-handle');
		} elseif (in_array($handle, self::RESERVED_HANDLES, true)) {
			$errors['menu'] = __('menu:error-handle-reserved');
		} elseif ($handle !== $current && $this->db->menus->exists(['menu' => $handle])->first()) {
			$errors['menu'] = __('menu:error-handle-taken');
		}

		// `localeMap()` has already dropped blanks, so an empty map means
		// the menu carries no name in any configured locale.
		$tooLong = array_filter($description, static fn(string $text): bool => mb_strlen($text) > 128);

		if ($description === [] || $tooLong !== []) {
			$errors['description'] = __('menu:error-description');
		}

		if ($maxDepth !== null && ($maxDepth < 1 || $maxDepth > self::MAX_DEPTH_LIMIT)) {
			$errors['maxDepth'] = __('menu:error-max-depth');
		}

		return $errors;
	}

	/** @return array{0: string, 1: array<string, string>, 2: ?int} */
	private function submitted(Context $context): array
	{
		$data = $this->formData();
		$handle = $data['menu'] ?? null;
		$depth = is_string($data['maxDepth'] ?? null) ? trim($data['maxDepth']) : '';

		return [
			is_string($handle) ? trim($handle) : '',
			$this->localeMap($context, $data['description'] ?? null),
			// An empty field means unlimited; anything unparsable falls to 0,
			// which `validate()` then rejects rather than silently dropping.
			$depth === '' ? null : (int) $depth,
		];
	}

	private function notice(?string $menu = null): ?string
	{
		$notice = $this->request->param('notice', '');
		$item = $this->request->param('item', '');

		// The only notice that names its subject; the tree screen has already
		// validated the item, so the lookup is safe here.
		if ($notice === 'item-moved' && $menu !== null && is_string($item) && $item !== '') {
			return __('menu:notice-item-moved', ['title' => $this->itemTitle($menu, $item)]);
		}

		// Literal ids so the i18n scanner sees every key.
		return match ($notice) {
			'created' => __('menu:notice-created'),
			'updated' => __('menu:notice-updated'),
			'deleted' => __('menu:notice-deleted'),
			'item-created' => __('menu:notice-item-created'),
			'item-saved' => __('menu:notice-item-saved'),
			'item-deleted' => __('menu:notice-item-deleted'),
			'move-rejected' => __('menu:notice-move-rejected'),
			default => null,
		};
	}

	/**
	 * The move that puts the last one back, when the redirect carried one.
	 * Both halves must be present: the root group posts an empty parent, so
	 * the index alone cannot say whether an undo was offered.
	 *
	 * @return ?array{action: string, parent: string, index: int}
	 */
	private function undoMove(string $menu): ?array
	{
		$item = $this->request->param('item', '');
		$index = $this->request->param('undoIndex', '');

		if (
			$this->request->param('notice', '') !== 'item-moved'
			|| !is_string($item)
			|| $item === ''
			|| !is_string($index)
			|| $index === ''
		) {
			return null;
		}

		return [
			'action' => $this->menuUrl($menu, '/item/' . rawurlencode($item) . '/move'),
			'parent' => (string) $this->request->param('undoParent', ''),
			'index' => (int) $index,
		];
	}

	private function redirect(Factory $factory, string $notice): Response
	{
		return Response::create($factory)->redirect(
			$this->base() . '?notice=' . $notice,
			303,
		);
	}

	/** @param array<string, string> $params */
	private function redirectToMenu(Factory $factory, string $menu, array $params = []): Response
	{
		$query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);

		return Response::create($factory)->redirect(
			$this->menuUrl($menu) . ($query === '' ? '' : '?' . $query),
			303,
		);
	}

	/**
	 * The menus as the rail renders them. Cached because the rail rides
	 * every context in the area and the entry point reads it too. Rows
	 * carry the description both as the stored map, for the edit form,
	 * and resolved to `label` for display.
	 *
	 * @return list<array{menu: string, description: array<string, string>, label: string, maxDepth: ?int, items: int, url: string}>
	 */
	private function menuRows(): array
	{
		if ($this->menuRows !== null) {
			return $this->menuRows;
		}

		$rows = [];

		foreach ($this->db->menus->list(['order' => $this->descriptionSort()])->all() as $row) {
			$menu = (string) $row['menu'];
			$description = $this->storedMap($row['description']);

			$rows[] = [
				'menu' => $menu,
				'description' => $description,
				'label' => $this->label($description),
				'maxDepth' => $row['maxDepth'] === null ? null : (int) $row['maxDepth'],
				'items' => (int) $row['items'],
				'url' => $this->menuUrl($menu),
			];
		}

		return $this->menuRows = $rows;
	}

	/** The content locale of the request, `zxx` when there is none. */
	private function contentLocale(): string
	{
		$locale = $this->request->get('locale', null);
		$id = $locale instanceof Locale ? $locale->id : Field::NEUTRAL_LOCALE;

		return Sort::valid($id) ? $id : Field::NEUTRAL_LOCALE;
	}

	/** Orders the menu list by its description in the request locale. */
	private function descriptionSort(): string
	{
		return Sort::expression($this->contentLocale(), 'm.description');
	}

	/**
	 * A stored jsonb locale map as a string map.
	 *
	 * @return array<string, string>
	 */
	private function storedMap(mixed $value): array
	{
		$decoded = is_string($value) ? json_decode($value, true) : $value;
		$map = [];

		foreach (is_array($decoded) ? $decoded : [] as $locale => $text) {
			if (is_string($locale) && is_string($text)) {
				$map[$locale] = $text;
			}
		}

		return $map;
	}

	/**
	 * The description for display: the request locale, then the neutral
	 * key, then any stored variant — a menu named in one language only
	 * must still be identifiable in the rail.
	 *
	 * @param array<string, string> $description
	 */
	private function label(array $description): string
	{
		foreach ([$this->contentLocale(), Field::NEUTRAL_LOCALE] as $locale) {
			if (($description[$locale] ?? '') !== '') {
				return $description[$locale];
			}
		}

		foreach ($description as $text) {
			if ($text !== '') {
				return $text;
			}
		}

		return '';
	}

	/** @return array{menu: string, description: array<string, string>, label: string, maxDepth: ?int, items: int, url: string} */
	private function row(string $menu): array
	{
		foreach ($this->menuRows() as $row) {
			if ($row['menu'] === $menu) {
				return $row;
			}
		}

		throw new HttpNotFound($this->request);
	}

	/**
	 * The item's row, 404 unless it belongs to this menu.
	 *
	 * @return array<string, mixed>
	 */
	private function itemRowFor(string $menu, string $item): array
	{
		$row = $this->db->menus->itemRow(['item' => $item])->first();

		if (!$row || $row['menu'] !== $menu) {
			throw new HttpNotFound($this->request);
		}

		return $row;
	}

	private function base(): string
	{
		return $this->panelPath() . '/menus';
	}

	private function menuUrl(string $menu, string $suffix = ''): string
	{
		return $this->base() . '/' . rawurlencode($menu) . $suffix;
	}
}
