<?php

declare(strict_types=1);

namespace Cosray\Collection;

use Cosray\Cms;
use Cosray\CollectionListMeta;
use Cosray\Column;
use Cosray\Context;
use Cosray\Contract\Columns;
use Cosray\Contract\Entries;
use Cosray\Exception\RuntimeException;
use Cosray\Finder\Nodes;
use Cosray\Finder\Order;
use Cosray\Finder\SortField;
use Cosray\Fulltext\Marker;
use Cosray\Fulltext\Query;
use Cosray\Fulltext\Term;
use Cosray\Node\Positions;
use Cosray\Node\Types;
use Cosray\Node\Wrapper;
use Cosray\StatusColumn;
use Cosray\TypeColumn;
use Stringable;

/**
 * A registered collection as the panel lists it: its entries, columns,
 * sorts, list options and blueprints, plus the row and hierarchy logic
 * of collection pages.
 *
 * Collections are plain classes configured through schema attributes.
 * The instance is only needed when it implements Entries or Columns.
 */
final class Listing
{
	/** About how many characters of context a snippet keeps before its first match. */
	private const int SNIPPET_LEAD = 40;

	/** @var list<Column> */
	public readonly array $columns;
	/** @var list<string> the finder fields the search matches: uid, title and what the columns show */
	public readonly array $search;
	/** @var array<string, Sort> */
	public readonly array $sorts;
	public readonly CollectionListMeta $meta;
	/** @var list<class-string> */
	public readonly array $blueprints;
	public readonly string $defaultSort;

	public function __construct(
		private readonly Schema $schema,
		private readonly Cms $cms,
		private readonly Types $types,
		private readonly ?object $collection = null,
	) {
		$this->meta = $schema->listing;
		$this->blueprints = $schema->blueprints;
		$this->columns = self::withStatus(self::withoutLoneType(
			array_values($collection instanceof Columns ? $collection->columns() : Column::defaults()),
			$schema->types,
		));
		$sorts = [];
		foreach ($this->columns as $column) {
			$sort = $column->sort;
			if ($sort === null) {
				continue;
			}
			if (isset($sorts[$sort->key])) {
				throw new RuntimeException("Duplicate collection sort key '{$sort->key}'");
			}
			$sorts[$sort->key] = $sort;
		}
		$this->sorts = $sorts;
		$this->defaultSort = self::defaultSort($sorts);
		$this->search = array_values(array_unique([
			'uid',
			'title',
			...array_merge(...array_map(static fn(Column $column): array => $column->searched(), $this->columns)),
		]));
	}

	/**
	 * The listing of a collection class, which is only instantiated when it
	 * implements Entries or Columns; it then shares the listing's CMS instance.
	 *
	 * @param class-string $class
	 */
	public static function of(string $class, Context $context, Cms $cms, Schemas $schemas, Types $types): self
	{
		$collection = is_a($class, Entries::class, true) || is_a($class, Columns::class, true)
			? $context->create($class, [Cms::class => $cms])
			: null;

		return new self($schemas->of($class), $cms, $types, $collection);
	}

	/**
	 * Without the type column where `#[Types]` names a single type: every row
	 * would show the same. A collection narrowed in code keeps it.
	 *
	 * @param list<mixed> $columns
	 * @param list<string> $types
	 * @return list<mixed>
	 */
	private static function withoutLoneType(array $columns, array $types): array
	{
		if (count($types) !== 1) {
			return $columns;
		}

		return array_values(array_filter(
			$columns,
			static fn(mixed $column): bool => !$column instanceof TypeColumn,
		));
	}

	/**
	 * The columns with the stages after the first one, unless the
	 * collection placed them itself.
	 *
	 * @param list<mixed> $columns
	 * @return list<Column>
	 */
	private static function withStatus(array $columns): array
	{
		$checked = [];
		$placed = false;

		foreach ($columns as $column) {
			if (!$column instanceof Column) {
				throw new RuntimeException('Collection columns must be Column objects');
			}

			$checked[] = $column;
			$placed = $placed || $column instanceof StatusColumn;
		}

		if (!$placed) {
			array_splice($checked, min(1, count($checked)), 0, [Column::status()]);
		}

		return $checked;
	}

	/** A fresh finder over the collection's entries per call; callers narrow it. */
	public function entries(): Nodes
	{
		$nodes = $this->cms->nodes()->published(null)->hidden(null);

		if ($this->schema->types !== []) {
			$nodes->types(...$this->schema->types);
		}

		return $this->collection instanceof Entries ? $this->collection->entries($nodes) : $nodes;
	}

	/** The node a hierarchy listing is scoped to, in any state, with the user's autosave facts. */
	public function parent(string $uid, ?int $user = null): ?Wrapper
	{
		$nodes = $this->cms
			->nodes()
			->published(null)
			->hidden(null)
			->only($uid)
			->limit(1);

		if ($user !== null) {
			$nodes->mine($user);
		}

		return iterator_to_array($nodes, false)[0] ?? null;
	}

	/**
	 * @return array{
	 *     total: int,
	 *     offset: int,
	 *     limit: int,
	 *     q: string,
	 *     sort: string,
	 *     dir: string,
	 *     arranged: bool,
	 *     nodes: list<array<string, mixed>>,
	 * }
	 */
	public function list(
		int $offset = 0,
		int $limit = 50,
		string $q = '',
		string $sort = '',
		string $dir = '',
		?string $parent = null,
		string $stage = '',
		?int $user = null,
		string $type = '',
	): array {
		// A search ranks its hits by relevance until a column is chosen.
		$relevance = trim($q) !== '' && trim($sort) === '';
		[$sort, $dir, $order] = $this->resolveOrder($sort, $dir);
		$parent = $this->meta->showChildren ? trim((string) $parent) : '';
		$q = trim($q);
		// A search or a filter shows a subset: the hits of every level,
		// in the column order, where moving next to one would silently jump
		// the rows in between.
		$filtered = $q !== '' || $stage !== '' && $user !== null || $type !== '';
		$nodes = $this->typed($this->scoped($parent, $q, $filtered), $type);

		// The user's own autosaves belong to each row's status.
		if ($user !== null) {
			$nodes->mine($user);

			if ($stage !== '') {
				$nodes->stage($stage, $user);
			}
		}

		// A manually ordered level ignores the column sort: the tree shares
		// one header row between several levels, and a column click must
		// not re-sort some of them.
		$scope = $filtered ? null : $this->scope($parent);

		if ($scope !== null) {
			$order = [$this->positionOrder($scope)];
		}

		if ($relevance) {
			$sort = '';
			$dir = '';
		} else {
			$nodes->order(...$order);
		}

		$total = $nodes->count();
		$nodes->offset($offset)->limit($limit);
		$pageNodes = iterator_to_array($nodes);

		return [
			'total' => $total,
			'offset' => $offset,
			'limit' => $limit,
			'q' => $q,
			'sort' => $sort,
			'dir' => $dir,
			'arranged' => $scope !== null,
			'nodes' => $this->rows(
				$pageNodes,
				$scope,
				$offset,
				$total,
				$filtered && $this->meta->showChildren && $parent === '' ? $this->paths($pageNodes) : [],
				$q,
			),
		];
	}

	/**
	 * How many entries of the listing's scope each status stage holds, for
	 * the filters above the list, `all` included. Drafts count only where
	 * types keep them, unpublished entries only where entries have
	 * publication; everyone's own edits count everywhere.
	 *
	 * @return array<string, int>
	 */
	public function stageCounts(int $user, string $q = '', ?string $parent = null, string $type = ''): array
	{
		$parent = $this->meta->showChildren ? trim((string) $parent) : '';
		$q = trim($q);
		$scoped = fn(bool $flat): Nodes => $this->typed($this->scoped($parent, $q, $flat), $type);
		$counts = ['all' => $scoped($q !== '' || $type !== '')->count()];
		$stages = [
			...($scoped(true)->withDrafts()->count() > 0 ? ['draft'] : []),
			'mine',
			...($scoped(true)->withPublication()->count() > 0 ? ['unpublished'] : []),
		];

		foreach ($stages as $stage) {
			$counts[$stage] = $scoped(true)->stage($stage, $user)->count();
		}

		return $counts;
	}

	/**
	 * How many entries of each type the listing's scope holds across its
	 * levels, as the type filter lists them, narrowed by the search and the
	 * status filter but not by a chosen type.
	 *
	 * @return array<string, int> by type handle
	 */
	public function typeCounts(int $user, string $q = '', ?string $parent = null, string $stage = ''): array
	{
		$parent = $this->meta->showChildren ? trim((string) $parent) : '';
		$nodes = $this->scoped($parent, trim($q), true);

		if ($stage !== '') {
			$nodes->stage($stage, $user);
		}

		return $nodes->countByType();
	}

	/** Whether the listing holds entries with publication, which a record has not. */
	public function publication(): bool
	{
		return $this->entries()->withPublication()->count() > 0;
	}

	/** Whether the listing holds entries of types that keep working copies. */
	public function drafts(): bool
	{
		return $this->entries()->withDrafts()->count() > 0;
	}

	/** Narrowed to one type on top of the collection's own conditions, never widened past them. */
	private function typed(Nodes $nodes, string $type): Nodes
	{
		return $type === '' ? $nodes : $nodes->match(['type' => $type], ['type']);
	}

	/**
	 * The entries a listing page draws from, matching a search: one level of
	 * a hierarchy, or every level when `$flat` and no parent is focused.
	 */
	private function scoped(string $parent, string $q, bool $flat = false): Nodes
	{
		$nodes = $this->entries();

		if ($this->meta->showChildren) {
			if ($parent === '') {
				if (!$flat) {
					$nodes->roots();
				}
			} else {
				$nodes->childrenOf($parent);
			}
		}

		if ($q !== '') {
			$nodes->search($q, $this->search, fulltext: true);
		}

		return $nodes;
	}

	/**
	 * Moves an entry directly before or after a neighbour in the manual
	 * order it belongs to: its parent's children in a hierarchy listing,
	 * otherwise the collection's own top level. The whole group is
	 * renumbered, members this listing doesn't show included.
	 */
	public function place(Positions $positions, string $uid, string $neighbour, bool $after): void
	{
		$scope = $this->scopeOf($uid);
		$order = Positions::move($this->uids($this->group($scope)), $uid, $neighbour, $after);

		if ($scope === '') {
			$positions->orderEntries($this->handle(), $order);

			return;
		}

		$positions->orderChildren($scope, $order);
	}

	/**
	 * The row above or below an entry as this listing shows its group, so
	 * a move always changes what the editor sees, even with sibling types
	 * the collection doesn't list in between. Null at either end.
	 */
	public function neighbour(string $uid, bool $below): ?string
	{
		$scope = $this->scopeOf($uid);
		$group = $scope === ''
			? $this->group($scope)
			: $this->entries()->childrenOf($scope)->order($this->positionOrder($scope));
		$uids = $this->uids($group);
		$index = array_search($uid, $uids, true);

		if ($index === false) {
			return null;
		}

		return $uids[$below ? $index + 1 : $index - 1] ?? null;
	}

	/**
	 * The child types the node's `#[Children]` allows and `#[Types]` lists,
	 * so what an editor creates below a row shows up there.
	 *
	 * @return list<array{slug: string, name: string}>
	 */
	public function childBlueprints(Wrapper $node): array
	{
		$children = $node->meta->type->children;

		if (!is_array($children) || $children === []) {
			return [];
		}

		$result = [];

		foreach ($children as $class) {
			if (!is_string($class) || $class === '') {
				throw new RuntimeException('The children schema must contain non-empty class names');
			}

			if (!$this->types->isNode($class)) {
				throw new RuntimeException("Unknown child node class '{$class}' in #[Children(...)]");
			}

			$handle = (string) $this->types->get($class, 'handle');

			if ($this->schema->types !== [] && array_intersect([$class, $handle], $this->schema->types) === []) {
				continue;
			}

			$result[] = [
				'slug' => $handle,
				'name' => (string) $this->types->get($class, 'label'),
			];
		}

		return $result;
	}

	/**
	 * @param array<Wrapper> $nodes
	 * @param ?string $group the manual order the rows can be moved in, null when they can't
	 * @param array<string, list<string>> $paths ancestor titles by uid, outermost first
	 * @return list<array<string, mixed>>
	 */
	private function rows(
		array $nodes,
		?string $group,
		int $offset,
		int $total,
		array $paths = [],
		string $q = '',
	): array {
		$result = [];
		$hasChildren = $this->meta->showChildren
			? $this->hasChildrenMap($nodes)
			: [];
		$query = $q === '' ? null : Query::parse($q);

		foreach (array_values($nodes) as $index => $node) {
			$position = $offset + $index;
			$row = $this->row($node, $hasChildren[$node->meta->uid] ?? false);
			$result[] = [
				...$row,
				'path' => $paths[$node->meta->uid] ?? [],
				'snippet' => $query === null
					? []
					: $this->snippet($node, $query, $this->searchedTexts($row['columns'])),
				'group' => $group,
				'moveUp' => $group !== null && $position > 0,
				'moveDown' => $group !== null && $position < ($total - 1),
			];
		}

		return $result;
	}

	/**
	 * The titles of each node's ancestors, outermost first, read a level at a
	 * time, so a page costs one query per level of its deepest hit.
	 *
	 * @param array<Wrapper> $nodes
	 * @return array<string, list<string>>
	 */
	private function paths(array $nodes): array
	{
		$paths = [];
		$pending = [];

		foreach ($nodes as $node) {
			$paths[$node->meta->uid] = [];
			$parent = $node->meta->get('parent');

			if (is_string($parent) && $parent !== '') {
				$pending[$node->meta->uid] = $parent;
			}
		}

		// Bounded, so a parent cycle in broken data cannot loop forever.
		for ($level = 0; $pending !== [] && $level < 32; $level++) {
			$parents = [];

			foreach ($this->cms->nodes()->published(null)->hidden(null)->only(...array_unique($pending)) as $parent) {
				$parents[$parent->meta->uid] = $parent;
			}

			$next = [];

			foreach ($pending as $uid => $parentUid) {
				$parent = $parents[$parentUid] ?? null;

				if ($parent === null) {
					continue;
				}

				$title = trim((string) $parent->title());
				array_unshift($paths[$uid], $title === '' ? $parentUid : $title);
				$above = $parent->meta->get('parent');

				if (is_string($above) && $above !== '') {
					$next[$uid] = $above;
				}
			}

			$pending = $next;
		}

		return $paths;
	}

	/**
	 * Where a search hit matched in its content, when the columns the search
	 * matches do not already show every required word.
	 *
	 * @param list<string> $shown
	 * @return list<array{text: string, match: bool}>
	 */
	private function snippet(Wrapper $node, Query $query, array $shown): array
	{
		if (!isset($node->meta->search)) {
			return [];
		}

		$marker = new Marker($query);
		$required = $query->required();
		$explained =
			$required !== []
			&& array_all($required, static fn(array $group): bool => array_any(
				$group,
				static fn(Term $term): bool => (
					!$term->negated
					&& array_any($shown, static fn(string $text): bool => $marker->contains($text, $term))
				),
			));
		$segments = $node->meta->search->snippet->segments;

		if ($explained || !array_any($segments, static fn(array $segment): bool => $segment['match'])) {
			return [];
		}

		// The line is cut at the column's edge, so it starts shortly before the first match.
		$first = (int) array_find_key($segments, static fn(array $segment): bool => $segment['match']);
		$before =
			preg_replace('/\s+/u', ' ', implode('', array_column(array_slice($segments, 0, $first), 'text'))) ?? '';

		if (mb_strlen($before) > self::SNIPPET_LEAD) {
			$before = '… ' . ltrim((string) preg_replace('/^\S*\s/u', '', mb_substr($before, -self::SNIPPET_LEAD)));
		}

		$snippet = $before === '' ? [] : [['text' => $before, 'match' => false]];

		foreach (array_slice($segments, $first) as $segment) {
			$snippet[] = ['text' => (string) $segment['text'], 'match' => (bool) $segment['match']];
		}

		return $snippet;
	}

	/**
	 * The texts a row shows in the columns the search matches.
	 *
	 * @param list<array<string, mixed>> $cells
	 * @return list<string>
	 */
	private function searchedTexts(array $cells): array
	{
		$texts = [];

		foreach ($this->columns as $index => $column) {
			$value = $cells[$index]['value'] ?? null;

			if ($column->searched() !== [] && (is_string($value) || $value instanceof Stringable)) {
				$texts[] = (string) $value;
			}
		}

		return $texts;
	}

	/** @return array{columns: list<array<string, mixed>>, ...} */
	private function row(Wrapper $node, bool $hasChildren): array
	{
		$columns = [];
		$parent = $node->meta->get('parent');

		if (!is_string($parent) || trim($parent) === '') {
			$parent = null;
		}

		$childBlueprints = $this->meta->showChildren
			? $this->childBlueprints($node)
			: [];

		foreach ($this->columns as $column) {
			$columns[] = $column->get($node);
		}

		return [
			'uid' => $node->meta->uid,
			'published' => $node->meta->published,
			'hasDraft' => $node->meta->get('draft') !== null,
			'stages' => $this->stages($node),
			'locked' => $node->meta->locked,
			'hidden' => $node->meta->hidden,
			'parent' => $parent,
			'hasChildren' => $hasChildren,
			'childBlueprints' => $childBlueprints,
			'columns' => $columns,
		];
	}

	/**
	 * The facts Panel\NodeStatus derives a node's stages from.
	 *
	 * @return array<string, mixed>
	 */
	public function stages(Wrapper $node): array
	{
		$draft = $node->meta->get('draft');
		$mine = $node->meta->get('mine');

		return [
			'drafts' => (bool) $this->types->get(Wrapper::unwrap($node)::class, 'drafts', true),
			'publication' => !(bool) $this->types->get(Wrapper::unwrap($node)::class, 'record', false),
			'routable' => (bool) $this->types->get(Wrapper::unwrap($node)::class, 'routable', false),
			'edited' => (string) $node->meta->get('edited'),
			'revision' => is_int($revision = $node->meta->get('revision')) ? $revision : null,
			'editor' => is_string($applier = $node->meta->get('applier_name')) ? $applier : null,
			'draft' => is_array($draft)
				? [
					'changed' => (string) ($draft['changed'] ?? ''),
					'editorName' => is_string($draft['editorName'] ?? null) ? $draft['editorName'] : null,
					'revision' => is_int($draft['revision'] ?? null) ? $draft['revision'] : null,
				]
				: null,
			'mine' => is_array($mine) ? $mine : null,
		];
	}

	/**
	 * @param array<Wrapper> $nodes
	 * @return array<string, bool>
	 */
	private function hasChildrenMap(array $nodes): array
	{
		if ($nodes === []) {
			return [];
		}

		$uids = [];

		foreach ($nodes as $node) {
			$uids[] = $node->meta->uid;
		}

		$uids = array_values(array_unique($uids));
		$list = implode(',', array_map(
			static fn(string $uid): string => "'" . str_replace("'", "\\\\'", $uid) . "'",
			$uids,
		));

		if ($list === '') {
			return [];
		}

		// Only the children an expanded row lists count, not those of other types.
		$children = $this->entries()->filter("parent @ [{$list}]");
		$result = [];

		foreach ($children as $child) {
			$parentUid = $child->meta->get('parent');

			if (is_string($parentUid) && $parentUid !== '') {
				$result[$parentUid] = true;
			}
		}

		return $result;
	}

	/**
	 * The manual order a level follows: the parent's uid when its type
	 * declares sortable children, an empty string for the top level of a
	 * sortable listing, null when the columns decide.
	 */
	private function scope(string $parent): ?string
	{
		if ($parent === '') {
			return $this->meta->sortable ? '' : null;
		}

		$node = $this->parent($parent);

		return $node?->meta->type->get('sortableChildren', false) === true ? $parent : null;
	}

	/** The scope an entry of this listing is moved in. */
	private function scopeOf(string $uid): string
	{
		$node = iterator_to_array($this->entries()->only($uid))[0] ?? null;

		if (!$node instanceof Wrapper) {
			throw new RuntimeException("'{$uid}' is not an entry of this collection");
		}

		$parent = $node->meta->get('parent');
		$level = $this->meta->showChildren && is_string($parent) ? $parent : '';

		return $this->scope($level) ?? throw new RuntimeException("'{$uid}' is not in a manual order");
	}

	/**
	 * Every member of a manual order in its current order: all children of
	 * the parent, whatever this collection lists, because templates read
	 * the whole group through children(); or the collection's top level.
	 */
	private function group(string $scope): Nodes
	{
		if ($scope !== '') {
			return $this->cms
				->nodes()
				->published(null)
				->hidden(null)
				->childrenOf($scope)
				->order($this->positionOrder($scope));
		}

		$nodes = $this->entries();

		if ($this->meta->showChildren) {
			$nodes->roots();
		}

		return $nodes->order($this->positionOrder($scope));
	}

	private function positionOrder(string $scope): Order
	{
		return new Order($scope === '' ? SortField::position($this->handle()) : SortField::position());
	}

	private function handle(): string
	{
		return (string) $this->schema->handle;
	}

	/** @return list<string> */
	private function uids(Nodes $nodes): array
	{
		$uids = [];

		foreach ($nodes as $node) {
			$uids[] = $node->meta->uid;
		}

		return $uids;
	}

	/**
	 * The flagged sort, or the first sortable column when none is flagged.
	 *
	 * @param array<string, Sort> $sorts
	 */
	private static function defaultSort(array $sorts): string
	{
		$defaults = array_keys(array_filter($sorts, static fn(Sort $sort): bool => $sort->default));

		if (count($defaults) > 1) {
			throw new RuntimeException(
				"Only one collection sort can be the default, found '" . implode("', '", $defaults) . "'",
			);
		}

		$default = $defaults[0] ?? array_key_first($sorts);

		if ($default === null) {
			throw new RuntimeException('Collection listings need at least one sortable column');
		}

		return $default;
	}

	/** @return array{string, string, non-empty-list<Order>} */
	private function resolveOrder(string $sort, string $dir): array
	{
		$sort = trim($sort);
		$sort = $sort === '' ? $this->defaultSort : $sort;
		$definition = $this->sorts[$sort] ?? throw new RuntimeException("Unknown collection sort '{$sort}'");
		$dir = strtolower(trim($dir));
		$dir = $dir === '' ? $definition->direction : $dir;

		return [$sort, $dir, $definition->order($dir)];
	}
}
